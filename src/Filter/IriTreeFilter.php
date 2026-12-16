<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryBuilderHelper;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\ParameterProviderFilterInterface;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\State\ParameterNotFound;
use ApiPlatform\State\ParameterProvider\IriConverterParameterProvider;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;
use Doctrine\ORM\QueryBuilder;

final readonly class IriTreeFilter implements FilterInterface, OpenApiParameterFilterInterface, ParameterProviderFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function __construct(public string $parent = 'parent')
    {
    }

    public static function getParameterProvider(): string
    {
        return IriConverterParameterProvider::class;
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        \assert($parameter instanceof Parameter);
        $value = $parameter->getValue();
        if (null === $value || $value instanceof ParameterNotFound || '' === $value) {
            return;
        }

        $entityManager = $queryBuilder->getEntityManager();
        $hops = explode('.', $parameter->getProperty() ?? (string) $parameter->getKey());
        $relation = (string) array_pop($hops);
        $alias = $queryBuilder->getRootAliases()[0];
        /** @var class-string $class */
        $class = $resourceClass;
        foreach ($hops as $hop) {
            $class = $entityManager->getClassMetadata($class)->getAssociationTargetClass($hop);
            $alias = QueryBuilderHelper::addJoinOnce($queryBuilder, $queryNameGenerator, $alias, $hop);
        }
        $tree = $entityManager->getClassMetadata($entityManager->getClassMetadata($class)->getAssociationTargetClass($relation));

        $roots = array_values(array_filter(\is_array($value) ? $value : [$value], static fn (mixed $record): bool => $record instanceof $tree->name));
        $ids = [] === $roots ? [] : $this->withDescendants($entityManager, $tree, $roots);
        if ([] === $ids) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $name = $queryNameGenerator->generateParameterName($relation);
        $queryBuilder->andWhere(\sprintf('%s.%s IN (:%s)', $alias, $relation, $name))->setParameter($name, $ids);
    }

    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = (string) $parameter->getKey();
        $iri = ['type' => 'string', 'format' => 'iri-reference'];

        return [
            new OpenApiParameter(name: $key, in: 'query', schema: $iri),
            new OpenApiParameter(name: $key.'[]', in: 'query', schema: ['type' => 'array', 'items' => $iri], style: 'deepObject', explode: true),
        ];
    }

    /**
     * UNION, not UNION ALL, drops the rows already found, so a loop in the data ends the recursion.
     *
     * @param ClassMetadata<object> $tree
     * @param list<object>          $roots
     *
     * @return list<mixed>
     */
    private function withDescendants(EntityManagerInterface $entityManager, ClassMetadata $tree, array $roots): array
    {
        $mapping = $tree->hasAssociation($this->parent) ? $tree->getAssociationMapping($this->parent) : null;
        if (!$mapping instanceof ToOneOwningSideMapping || $mapping->targetEntity !== $tree->name || 1 !== \count($mapping->joinColumns)) {
            throw new \LogicException(\sprintf('%s has no "%s" relation to itself with one join column, so IriTreeFilter cannot walk its tree.', $tree->name, $this->parent));
        }

        $identifier = $tree->getSingleIdentifierFieldName();
        $platform = $entityManager->getConnection()->getDatabasePlatform();
        $quotes = $entityManager->getConfiguration()->getQuoteStrategy();
        $type = Type::getType((string) $tree->getTypeOfField($identifier));
        $ids = array_map(static fn (object $root): mixed => $type->convertToDatabaseValue($tree->getIdentifierValues($root)[$identifier], $platform), $roots);

        $sql = \sprintf(
            'WITH RECURSIVE tree (id) AS (SELECT %1$s FROM %2$s WHERE %1$s IN (:ids) UNION SELECT child.%1$s FROM %2$s child INNER JOIN tree ON child.%3$s = tree.id) SELECT id FROM tree',
            $quotes->getColumnName($identifier, $tree, $platform),
            $quotes->getTableName($tree, $platform),
            $quotes->getJoinColumnName($mapping->joinColumns[0], $tree, $platform),
        );

        return $entityManager->getConnection()->fetchFirstColumn($sql, ['ids' => $ids], ['ids' => array_all($ids, static fn (mixed $id): bool => \is_int($id)) ? ArrayParameterType::INTEGER : ArrayParameterType::STRING]);
    }
}
