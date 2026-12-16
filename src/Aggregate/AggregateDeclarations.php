<?php

namespace Mibtech\FoundryBundle\Aggregate;

use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Metadata\FilterInterface;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\GroupByExpanderInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\RowPreservingFilterInterface;
use Mibtech\FoundryBundle\Aggregate\Serializer\AggregateRowNormalizer;
use Psr\Container\ContainerInterface;

/** Refuses a wrong declaration while metadata is built, so it fails the cache warm-up, never a request. */
final readonly class AggregateDeclarations
{
    private const array DERIVED_SCALAR_TYPES = [Types::STRING, Types::BOOLEAN];

    /**
     * @param iterable<FieldPolicyInterface>     $policies
     * @param iterable<GroupByExpanderInterface> $expanders
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        private ServedFields $served,
        private iterable $policies,
        private iterable $expanders,
        private ContainerInterface $filters,
    ) {
    }

    /** @param class-string $class */
    public static function attributeOf(string $class): ?Aggregatable
    {
        $attributes = new \ReflectionClass($class)->getAttributes(Aggregatable::class);

        return [] === $attributes ? null : $attributes[0]->newInstance();
    }

    /** @param class-string $class */
    public function resolve(string $class, GetCollection $collection, Aggregatable $attribute): AggregateDeclaration
    {
        $metadata = $this->metadata($class);
        if ($metadata->isIdentifierComposite) {
            throw new \LogicException(\sprintf('%s cannot be aggregated: a composite identifier has no single column to count.', $class));
        }
        $served = $this->served->of($class, self::groupsOf($collection));
        $refused = $this->refusedFields($class);
        $this->refuseToManyJoins($class, $collection, $metadata);

        $groupBy = [];
        $targets = [];
        $shownByRef = [];
        $dateTimes = [];
        foreach ($this->expanded($metadata, $attribute->groupBy ?? $this->derivedGroupBy($metadata, $served, $refused)) as $path) {
            [$owner, $ownerServed, $ownerRefused, $field] = $this->pathEnd($class, $collection, $metadata, $served, $refused, $path);
            $refuse = static fn (string $why): \LogicException => new \LogicException(\sprintf('%s cannot group by "%s": %s.', $class, $path, $why));
            $groupBy[$path] = $this->groupKind($owner, $ownerServed, $ownerRefused, $field, $refuse);
            if (GroupKind::Date === $groupBy[$path] && !\in_array($owner->getFieldMapping($field)->type, ColumnTypes::DATE, true)) {
                $dateTimes[] = $path;
            }
            if (GroupKind::Relation !== $groupBy[$path]) {
                continue;
            }
            $targets[$path] = $owner->getAssociationTargetClass($field);
            if (str_contains($path, '.') && $this->refusesTarget($targets[$path])) {
                throw $refuse(\sprintf('a field policy refuses %s through a path', $targets[$path]));
            }
            if ($this->metadata($targets[$path])->isIdentifierComposite) {
                throw $refuse(\sprintf('%s has a composite identifier', $targets[$path]));
            }
            if ($this->declaresReference($collection, $targets[$path])) {
                $shownByRef[] = $path;
            }
        }

        $measures = [];
        foreach ($attribute->measures as $field) {
            $measures[$field] = $this->measure($class, $metadata, $refused, $field);
        }

        return new AggregateDeclaration($class, self::routeOf($collection), $groupBy, $targets, $measures, $attribute->dayWindow, $shownByRef, $dateTimes);
    }

    public static function routeOf(GetCollection $collection): string
    {
        return trim(str_replace('{._format}', '', (string) $collection->getUriTemplate()), '/');
    }

    /** @return list<string> */
    public static function groupsOf(GetCollection $collection): array
    {
        return array_values(array_map(strval(...), (array) ($collection->getNormalizationContext()['groups'] ?? [])));
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $groupBy
     *
     * @return list<string>
     */
    private function expanded(ClassMetadata $metadata, array $groupBy): array
    {
        foreach ($this->expanders as $expander) {
            $groupBy = $expander->expand($metadata, $groupBy);
        }

        return array_values(array_unique($groupBy));
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $served
     * @param list<string>          $refused
     *
     * @return list<string>
     */
    private function derivedGroupBy(ClassMetadata $metadata, array $served, array $refused): array
    {
        $class = $metadata->getName();
        $fields = [];
        foreach ($served as $field) {
            if (\in_array($field, $refused, true) || \in_array($field, $metadata->getIdentifierFieldNames(), true) || !$this->derives($class, $field)) {
                continue;
            }
            if ($metadata->hasField($field)) {
                $mapping = $metadata->getFieldMapping($field);
                $derivable = null !== $mapping->enumType || \in_array($mapping->type, self::DERIVED_SCALAR_TYPES, true) || \in_array($mapping->type, ColumnTypes::ANY_DATE, true);
                if ($derivable && !($mapping->unique ?? false) && !self::inUniqueConstraint($metadata, $field)) {
                    $fields[] = $field;
                }
                continue;
            }
            if ($metadata->hasAssociation($field) && $metadata->isSingleValuedAssociation($field) && $metadata->getAssociationMapping($field)->isOwningSide()) {
                $target = $metadata->getAssociationTargetClass($field);
                if (!$this->refusesTarget($target) && [] === $this->refusedFields($target)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * A hop's fields are those of its :ref group on the list: the fields the list itself shows of that record.
     *
     * @param class-string          $class
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $served
     * @param list<string>          $refused
     *
     * @return array{ClassMetadata<object>, list<string>, list<string>, string}
     */
    private function pathEnd(string $class, GetCollection $root, ClassMetadata $metadata, array $served, array $refused, string $path): array
    {
        $hops = explode('.', $path);
        $field = (string) array_pop($hops);
        foreach ($hops as $hop) {
            if (!\in_array($hop, $served, true) || \in_array($hop, $refused, true) || !$metadata->hasAssociation($hop) || !$metadata->isSingleValuedAssociation($hop)) {
                throw new \LogicException(\sprintf('%s cannot read "%s": "%s" is not a to-one relation served and not refused.', $class, $path, $hop));
            }
            $target = $metadata->getAssociationTargetClass($hop);
            $served = match (true) {
                $this->refusesTarget($target) => throw new \LogicException(\sprintf('%s cannot read "%s": a field policy refuses %s.', $class, $path, $target)),
                $this->declaresReference($root, $target) => $this->served->of($target, [AggregateRowNormalizer::referenceGroup($target)]),
                default => throw new \LogicException(\sprintf('%s cannot read "%s": the list does not declare the %s group.', $class, $path, AggregateRowNormalizer::referenceGroup($target))),
            };
            $metadata = $this->metadata($target);
            $refused = $this->refusedFields($target);
        }

        return [$metadata, $served, $refused, $field];
    }

    /** @param class-string $target */
    private function declaresReference(GetCollection $root, string $target): bool
    {
        return \in_array(AggregateRowNormalizer::referenceGroup($target), self::groupsOf($root), true);
    }

    /**
     * @param ClassMetadata<object>             $metadata
     * @param list<string>                      $served
     * @param list<string>                      $refused
     * @param \Closure(string): \LogicException $refuse
     */
    private function groupKind(ClassMetadata $metadata, array $served, array $refused, string $field, \Closure $refuse): GroupKind
    {
        if (!\in_array($field, $served, true)) {
            throw $refuse('the collection does not serve it');
        }
        if (\in_array($field, $refused, true)) {
            throw $refuse('a field policy refuses it');
        }
        if ($metadata->hasAssociation($field)) {
            if (!$metadata->isSingleValuedAssociation($field)) {
                throw $refuse('a to-many relation makes no group');
            }
            if (!$metadata->getAssociationMapping($field)->isOwningSide()) {
                throw $refuse('the inverse side of a relation holds no key to group on');
            }

            return GroupKind::Relation;
        }
        if (!$metadata->hasField($field)) {
            throw $refuse('no such field');
        }
        if (\in_array($field, $metadata->getIdentifierFieldNames(), true)) {
            throw $refuse('an identifier makes one group per row');
        }
        $mapping = $metadata->getFieldMapping($field);
        if (($mapping->unique ?? false) || self::inUniqueConstraint($metadata, $field)) {
            throw $refuse('a unique column makes one group per row');
        }
        if (Types::TEXT === $mapping->type) {
            throw $refuse('a text column is not a key');
        }

        return \in_array($mapping->type, ColumnTypes::ANY_DATE, true) ? GroupKind::Date : GroupKind::Scalar;
    }

    /**
     * @param class-string          $class
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $refused
     *
     * @return array{type: string, scale: int}
     */
    private function measure(string $class, ClassMetadata $metadata, array $refused, string $field): array
    {
        $refuse = static fn (string $why): \LogicException => new \LogicException(\sprintf('%s cannot aggregate "%s": %s.', $class, $field, $why));

        if (!$metadata->hasField($field)) {
            throw $refuse('no such column');
        }
        if (\in_array($field, $refused, true)) {
            throw $refuse('a field policy refuses it');
        }
        $mapping = $metadata->getFieldMapping($field);
        if (!\in_array($mapping->type, ColumnTypes::NUMERIC, true)) {
            throw $refuse('only a numeric column is a measure');
        }

        return ['type' => $mapping->type, 'scale' => (int) ($mapping->scale ?? 0)];
    }

    /**
     * A join on a to-many multiplies every count and sum; an ExistsFilter on its last segment joins nothing.
     *
     * @param class-string          $class
     * @param ClassMetadata<object> $metadata
     */
    private function refuseToManyJoins(string $class, GetCollection $collection, ClassMetadata $metadata): void
    {
        $filtered = [];
        foreach ($collection->getParameters() ?? [] as $key => $parameter) {
            $filtered[] = [(string) $key, $parameter->getFilter(), [...($parameter->getProperties() ?? []), ...(null === $parameter->getProperty() ? [] : [$parameter->getProperty()])]];
        }
        foreach ($collection->getFilters() ?? [] as $id) {
            $filter = $this->filters->has($id) ? $this->filters->get($id) : null;
            if ($filter instanceof FilterInterface) {
                $filtered[] = [$id, $filter, array_column($filter->getDescription($class), 'property')];
            }
        }

        foreach ($filtered as [$key, $filter, $paths]) {
            if (null === $filter || is_a($filter, RowPreservingFilterInterface::class, true)) {
                continue;
            }
            foreach ($paths as $path) {
                if (!\is_string($path)) {
                    continue;
                }
                $current = $metadata;
                $segments = explode('.', $path);
                foreach ($segments as $i => $segment) {
                    if (!$current->hasAssociation($segment)) {
                        break;
                    }
                    $testedForEmptiness = is_a($filter, ExistsFilter::class, true) && $i === \count($segments) - 1;
                    if ($current->isCollectionValuedAssociation($segment) && !$testedForEmptiness) {
                        throw new \LogicException(\sprintf('%s cannot be aggregated: filter "%s" crosses the to-many relation "%s", which would multiply every count and sum.', $class, $key, $segment));
                    }
                    $current = $this->metadata($current->getAssociationTargetClass($segment));
                }
            }
        }
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function refusedFields(string $class): array
    {
        $refused = [];
        foreach ($this->policies as $policy) {
            array_push($refused, ...$policy->refusedFields($class));
        }

        return $refused;
    }

    /** @param class-string $class */
    private function refusesTarget(string $class): bool
    {
        foreach ($this->policies as $policy) {
            if ($policy->refusesTarget($class)) {
                return true;
            }
        }

        return false;
    }

    /** @param class-string $class */
    private function derives(string $class, string $field): bool
    {
        foreach ($this->policies as $policy) {
            if (!$policy->derives($class, $field)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class): ClassMetadata
    {
        $manager = $this->doctrine->getManagerForClass($class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(\sprintf('%s is not a Doctrine ORM entity.', $class));
        }

        return $manager->getClassMetadata($class);
    }

    /**
     * The attribute driver stores a unique constraint by column name or by field name.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function inUniqueConstraint(ClassMetadata $metadata, string $field): bool
    {
        $column = $metadata->getColumnName($field);
        foreach ($metadata->table['uniqueConstraints'] ?? [] as $constraint) {
            $columns = $constraint['columns'] ?? array_map($metadata->getColumnName(...), $constraint['fields'] ?? []);
            if ([$column] === $columns) {
                return true;
            }
        }

        return false;
    }
}
