<?php

namespace Mibtech\AggregateBundle\State;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryResultCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\AggregateBundle\Aggregate\AggregateDeclaration;
use Mibtech\AggregateBundle\Aggregate\AggregateFunction;
use Mibtech\AggregateBundle\Aggregate\AggregatePage;
use Mibtech\AggregateBundle\Aggregate\AggregateQuery;
use Mibtech\AggregateBundle\Aggregate\AggregateQueryParser;
use Mibtech\AggregateBundle\Aggregate\AggregateRefusedException;
use Mibtech\AggregateBundle\Aggregate\AggregateRow;
use Mibtech\AggregateBundle\Aggregate\AggregateValueType;
use Mibtech\AggregateBundle\Aggregate\DecimalRounding;
use Mibtech\AggregateBundle\Aggregate\GroupKind;
use Mibtech\AggregateBundle\Metadata\AggregateOperationDecorator;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/** @implements ProviderInterface<AggregatePage> */
final readonly class AggregateProvider implements ProviderInterface
{
    private const string COUNT = 'cnt';
    private const string GROUPS = 'grp';
    private const string TOTAL = 't_';

    /**
     * @param iterable<QueryCollectionExtensionInterface> $collectionExtensions
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        private iterable $collectionExtensions,
        private AggregateQueryParser $parser,
        private Pagination $pagination,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadata,
        private IriConverterInterface $iriConverter,
        private PropertyMetadataFactoryInterface $propertyMetadata,
        private ?ResourceAccessCheckerInterface $access = null,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AggregatePage
    {
        $declaration = AggregateDeclaration::fromOperation($operation) ?? throw new \LogicException('Not an aggregate operation.');
        $query = $this->authorizedQuery($declaration, $operation);
        $base = $this->filteredQueryBuilder($declaration->entity, $operation, $context);

        $page = $this->pagination->getPage($context);
        $limit = $this->pagination->getLimit($operation, $context);
        $offset = $this->pagination->getOffset($operation, $context);

        if (!$query->isGrouped()) {
            return new AggregatePage([$this->ungrouped($base, $declaration, $query)], $page, $limit, 1, null);
        }

        $grouped = $this->scalars($base, $declaration, $query, true)->setFirstResult($offset)->setMaxResults($limit);
        /** @var list<array<string, mixed>> $rows */
        $rows = $grouped->getQuery()->getArrayResult();
        $first = $rows[0] ?? ($offset > 0 || 0 === $limit ? $this->firstGroup($grouped) : null);
        $totals = $query->asks(AggregateFunction::Distinct)
            ? $this->ungrouped($base, $declaration, $query)
            : $this->row($declaration, $query, self::totalsOverAllGroups($query, $first), [], false);
        $references = $this->references($declaration, $query, $rows);

        return new AggregatePage(
            array_map(fn (array $row): AggregateRow => $this->row($declaration, $query, $row, $references), $rows),
            $page,
            $limit,
            (int) ($first[self::GROUPS] ?? 0),
            $totals,
        );
    }

    /** Checks only the fields the call names; a refusal leaves the unreadable fields out of its accepted lists. */
    private function authorizedQuery(AggregateDeclaration $declaration, Operation $operation): AggregateQuery
    {
        try {
            $query = $this->parser->parse($declaration, $operation);
            if ([] === $this->deniedFields($declaration->entity, $query->fields())) {
                return $query;
            }
        } catch (AggregateRefusedException) {
        }

        return $this->parser->parse($declaration->without($this->deniedFields($declaration->entity, [...$declaration->groupByFields(), ...$declaration->measureFields()])), $operation);
    }

    /**
     * @param class-string $entity
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function deniedFields(string $entity, array $paths): array
    {
        if (null === $this->access) {
            return [];
        }

        return array_values(array_filter($paths, function (string $path) use ($entity): bool {
            $class = $entity;
            foreach (explode('.', $path) as $field) {
                if (!$this->mayRead($class, $field)) {
                    return true;
                }
                $metadata = $this->manager($class)->getClassMetadata($class);
                if ($metadata->hasAssociation($field)) {
                    $class = $metadata->getAssociationTargetClass($field);
                }
            }

            return false;
        }));
    }

    /** @param class-string $class */
    private function mayRead(string $class, string $field): bool
    {
        $security = $this->propertyMetadata->create($class, $field)->getSecurity();
        if (null === $security || null === $this->access) {
            return true;
        }
        try {
            return $this->access->isGranted($class, (string) $security, ['property' => $field, 'object' => null]);
        } catch (\RuntimeException|SyntaxError) {
            // An expression that needs the record (`object`) cannot be decided over a group of rows.
            return false;
        }
    }

    /**
     * @param class-string         $entity
     * @param array<string, mixed> $context
     */
    private function filteredQueryBuilder(string $entity, Operation $operation, array $context): QueryBuilder
    {
        $queryBuilder = $this->manager($entity)->getRepository($entity)->createQueryBuilder('o');
        $generator = new QueryNameGenerator();
        foreach ($this->collectionExtensions as $extension) {
            if (!$extension instanceof QueryResultCollectionExtensionInterface) {
                $extension->applyToCollection($queryBuilder, $generator, $entity, $operation, $context);
            }
        }

        return $queryBuilder;
    }

    private function scalars(QueryBuilder $base, AggregateDeclaration $declaration, AggregateQuery $query, bool $grouped): QueryBuilder
    {
        $identifier = $this->manager($declaration->entity)->getClassMetadata($declaration->entity)->getSingleIdentifierFieldName();
        $queryBuilder = (clone $base)->resetDQLPart('select')->resetDQLPart('orderBy');

        $aliases = [];
        $expressions = [];
        if ($grouped) {
            foreach ($query->groupBy as $i => $field) {
                $aliases[$field] = 'k'.$i;
                $expressions[$field] = $this->keyExpression($queryBuilder, $declaration, $query, $field);
                $queryBuilder->addSelect(\sprintf('%s AS %s', $expressions[$field], $aliases[$field]))->addGroupBy($aliases[$field]);
            }
        }
        $queryBuilder->addSelect(\sprintf('COUNT(o.%s) AS %s', $identifier, self::COUNT));
        foreach ($query->asked as $j => [$function, $field]) {
            $path = $field.'.'.$function->value;
            $aliases[$path] = 'f'.$j;
            $expressions[$path] = $function->dql(self::joined($queryBuilder, $field));
            $queryBuilder->addSelect(\sprintf('%s AS %s', $expressions[$path], $aliases[$path]));
        }
        if ($grouped) {
            $queryBuilder->addSelect(\sprintf('COUNT_OVER() AS %s', self::GROUPS));
            if (!$query->asks(AggregateFunction::Distinct)) {
                $queryBuilder->addSelect(\sprintf('%s AS %s', AggregateFunction::Count->overAllGroupsDql('o.'.$identifier), self::TOTAL.self::COUNT));
                foreach ($query->asked as $j => [$function, $field]) {
                    $queryBuilder->addSelect(\sprintf('%s AS %sf%d', $function->overAllGroupsDql(self::joined($queryBuilder, $field)), self::TOTAL, $j));
                }
            }
            $this->order($queryBuilder, $query, $aliases, $expressions);
        }

        return $queryBuilder;
    }

    /**
     * Ties sort on every group key so pages never overlap; the hidden CASE puts nulls last on DESC, as Postgres does on ASC.
     *
     * @param array<string, string> $aliases     key or field.function → select alias
     * @param array<string, string> $expressions key or field.function → the DQL behind the alias
     */
    private function order(QueryBuilder $queryBuilder, AggregateQuery $query, array $aliases, array $expressions): void
    {
        [$key, $direction] = null === $query->order
            ? [[] === $query->asked ? AggregateFunction::Count->value : $query->asked[0][1].'.'.$query->asked[0][0]->value, 'desc']
            : [$query->order['key'], $query->order['direction']];
        $alias = $aliases[$key] ?? self::COUNT;

        if ('desc' === $direction && isset($expressions[$key])) {
            $queryBuilder->addSelect(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END AS HIDDEN %s_null', $expressions[$key], $alias))
                ->addOrderBy($alias.'_null', 'ASC');
        }
        $queryBuilder->addOrderBy($alias, strtoupper($direction));
        foreach ($query->groupBy as $field) {
            if ($aliases[$field] !== $alias) {
                $queryBuilder->addOrderBy($aliases[$field], 'ASC');
            }
        }
    }

    private function keyExpression(QueryBuilder $queryBuilder, AggregateDeclaration $declaration, AggregateQuery $query, string $field): string
    {
        $expression = self::joined($queryBuilder, $field);

        return match ($declaration->kindOf($field)) {
            GroupKind::Relation => \sprintf('IDENTITY(%s)', $expression),
            GroupKind::Date => \sprintf("DATE_TRUNC('%s', %s)", $query->intervals[$field]->value, $expression),
            default => $expression,
        };
    }

    private static function joined(QueryBuilder $queryBuilder, string $path): string
    {
        $hops = explode('.', $path);
        $field = array_pop($hops);
        $alias = 'o';
        foreach ($hops as $i => $hop) {
            $alias = self::existingJoin($queryBuilder, $alias.'.'.$hop) ?? self::leftJoin($queryBuilder, $alias.'.'.$hop, 'aggregate_'.implode('_', \array_slice($hops, 0, $i + 1)));
        }

        return $alias.'.'.$field;
    }

    private static function existingJoin(QueryBuilder $queryBuilder, string $association): ?string
    {
        foreach ($queryBuilder->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                if ($join instanceof Join && $association === $join->getJoin() && null === $join->getCondition()) {
                    return (string) $join->getAlias();
                }
            }
        }

        return null;
    }

    private static function leftJoin(QueryBuilder $queryBuilder, string $association, string $alias): string
    {
        $queryBuilder->leftJoin($association, $alias);

        return $alias;
    }

    private function ungrouped(QueryBuilder $base, AggregateDeclaration $declaration, AggregateQuery $query): AggregateRow
    {
        $row = $this->scalars($base, $declaration, $query, false)->getQuery()->getSingleResult(AbstractQuery::HYDRATE_ARRAY);

        return $this->row($declaration, $query, $row, [], false);
    }

    /** @return array<string, mixed>|null */
    private function firstGroup(QueryBuilder $grouped): ?array
    {
        return (clone $grouped)->setFirstResult(0)->setMaxResults(1)->getQuery()->getArrayResult()[0] ?? null;
    }

    /**
     * @param array<string, mixed>|null $first
     *
     * @return array<string, mixed>
     */
    private static function totalsOverAllGroups(AggregateQuery $query, ?array $first): array
    {
        $totals = [self::COUNT => $first[self::TOTAL.self::COUNT] ?? 0];
        foreach (array_keys($query->asked) as $j) {
            $totals['f'.$j] = $first[self::TOTAL.'f'.$j] ?? null;
        }

        return $totals;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<int|string, object|string|null>> field → id → entity or IRI
     */
    private function references(AggregateDeclaration $declaration, AggregateQuery $query, array $rows): array
    {
        $references = [];
        foreach ($query->groupBy as $i => $field) {
            if (GroupKind::Relation !== $declaration->kindOf($field)) {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_column($rows, 'k'.$i), static fn (mixed $id): bool => null !== $id)));
            $target = $declaration->relationTargets[$field];
            $identifier = $this->manager($target)->getClassMetadata($target)->getSingleIdentifierFieldName();
            $records = [] === $ids || !$declaration->isShownByRef($field) ? [] : $this->readableRecords($target, $identifier, $ids);
            $references[$field] = [];
            foreach ($ids as $id) {
                $references[$field][$id] = $records[$id] ?? $this->iriConverter->getIriFromResource($target, context: ['uri_variables' => [$identifier => $id]]);
            }
        }

        return $references;
    }

    /**
     * @param class-string     $target
     * @param list<int|string> $ids
     *
     * @return array<int|string, object> id → entity
     */
    private function readableRecords(string $target, string $identifier, array $ids): array
    {
        $manager = $this->manager($target);
        $metadata = $manager->getClassMetadata($target);
        $collection = AggregateOperationDecorator::primaryCollection($this->resourceMetadata->create($target), $target);
        $queryBuilder = null === $collection ? $manager->getRepository($target)->createQueryBuilder('o') : $this->filteredQueryBuilder($target, $collection, []);
        $queryBuilder->andWhere(\sprintf('o.%s IN (:aggregate_keys)', $identifier))->setParameter('aggregate_keys', $ids);
        self::fetchJoinNeverLazyInverseToOnes($queryBuilder, $metadata);

        $records = [];
        foreach ($queryBuilder->getQuery()->getResult() as $entity) {
            $records[self::sqlKey($manager, $metadata, $identifier, $entity)] = $entity;
        }

        return $records;
    }

    /** @param ClassMetadata<object> $metadata */
    private static function sqlKey(EntityManagerInterface $manager, ClassMetadata $metadata, string $identifier, object $entity): int|string
    {
        $key = $manager->getConnection()->convertToDatabaseValue($metadata->getIdentifierValues($entity)[$identifier], (string) $metadata->getTypeOfField($identifier));
        if (!\is_int($key) && !\is_string($key)) {
            throw new \LogicException(\sprintf('%s identifier %s has no scalar database value.', $metadata->getName(), $identifier));
        }

        return $key;
    }

    /** @param ClassMetadata<object> $metadata */
    private static function fetchJoinNeverLazyInverseToOnes(QueryBuilder $queryBuilder, ClassMetadata $metadata): void
    {
        foreach ($metadata->getAssociationMappings() as $field => $association) {
            if ($association->isToOne() && !$association->isOwningSide()) {
                $queryBuilder->leftJoin('o.'.$field, 'inverse_'.$field)->addSelect('inverse_'.$field);
            }
        }
    }

    /**
     * @param array<string, mixed>                                 $row
     * @param array<string, array<int|string, object|string|null>> $references
     */
    private function row(AggregateDeclaration $declaration, AggregateQuery $query, array $row, array $references, bool $withKeys = true): AggregateRow
    {
        $keys = [];
        foreach ($withKeys ? $query->groupBy : [] as $i => $field) {
            $value = $row['k'.$i];
            $keys[$field] = match ($declaration->kindOf($field)) {
                GroupKind::Relation => null === $value ? null : ($references[$field][$value] ?? null),
                GroupKind::Date => null === $value ? null : self::day($value),
                default => $value,
            };
        }
        $functions = [];
        foreach ($query->asked as $j => [$function, $field]) {
            $functions[$field][$function->value] = $this->value($declaration, $function, $field, $row['f'.$j]);
        }

        return new AggregateRow($keys, (int) $row[self::COUNT], $functions);
    }

    private function value(AggregateDeclaration $declaration, AggregateFunction $function, string $field, mixed $value): int|string|null
    {
        if (null === $value) {
            return null;
        }

        return match ($declaration->valueType($function, $field)) {
            AggregateValueType::Count, AggregateValueType::Integer => (int) $value,
            AggregateValueType::DateTime => ($value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value))->format(\DateTimeInterface::ATOM),
            AggregateValueType::Decimal => match (true) {
                AggregateFunction::Avg === $function => DecimalRounding::halfAwayFromZero((string) $value, max(2, $declaration->scaleOf($field))),
                $declaration->scaleOf($field) > 0 => DecimalRounding::halfAwayFromZero((string) $value, $declaration->scaleOf($field)),
                default => (string) $value,
            },
        };
    }

    private static function day(mixed $value): string
    {
        return ($value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value))->format('Y-m-d');
    }

    /** @param class-string $class */
    private function manager(string $class): EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass($class);
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
