<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Common\Filter\OpenApiFilterTrait;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * An exact match on a pseudonymized field, in the vocabulary the caller is served: a person matches
 * the real value, every other caller matches the `psu_` stand-in it saw in a row. A real value from
 * such a caller is refused rather than matched, so the filter never confirms a guess.
 */
final readonly class PseudonymExactFilter implements FilterInterface, JsonSchemaFilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;
    use OpenApiFilterTrait;

    public function __construct(
        private EntityManagerInterface $em,
        private PseudonymService $pseudonyms,
        private DirectCaller $directCaller,
    ) {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'] ?? null;
        if (!$parameter instanceof Parameter) {
            return;
        }
        $value = self::firstString($parameter->getValue());
        $property = $parameter->getProperty() ?? $parameter->getKey();
        if (null === $value || null === $property) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $name = $queryNameGenerator->generateParameterName($property);
        if ($this->directCaller->isDirect()) {
            $queryBuilder->andWhere("$alias.$property = :$name")->setParameter($name, $value);

            return;
        }

        \assert(class_exists($resourceClass));
        if (!str_starts_with($value, PseudonymService::PREFIX)) {
            throw new UnprocessableEntityHttpException('filter.pseudonym_expected');
        }

        [$ids, $type] = $this->idsServedAs($resourceClass, $property, $value);
        if ([] === $ids) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }
        $queryBuilder->andWhere("$alias.id IN (:$name)")->setParameter($name, $ids, $type);
    }

    public function getSchema(Parameter $parameter): array
    {
        return ['type' => 'string'];
    }

    private static function firstString(mixed $value): ?string
    {
        foreach (is_iterable($value) ? $value : [$value] as $item) {
            $item = $item instanceof \BackedEnum ? $item->value : $item;
            $item = \is_int($item) ? (string) $item : $item;
            if (\is_string($item) && '' !== trim($item)) {
                return trim($item);
            }
        }

        return null;
    }

    /**
     * @param class-string $resourceClass
     *
     * @return array{list<int>|list<string>, ArrayParameterType}
     */
    private function idsServedAs(string $resourceClass, string $property, string $pseudonym): array
    {
        $metadata = $this->em->getClassMetadata($resourceClass);
        $table = null !== $metadata->getSchemaName() ? $metadata->getSchemaName().'.'.$metadata->getTableName() : $metadata->getTableName();
        ['sql' => $expression, 'parameters' => [$inner, $outer]] = $this->pseudonyms->sqlPseudonym($metadata->getColumnName($property), 'inner_key', 'outer_key');

        $ids = $this->em->getConnection()->fetchFirstColumn(
            \sprintf('SELECT %s FROM %s WHERE %s = :pseudonym', $metadata->getSingleIdentifierColumnName(), $table, $expression),
            ['pseudonym' => $pseudonym, 'inner_key' => $inner, 'outer_key' => $outer],
            ['pseudonym' => ParameterType::STRING, 'inner_key' => ParameterType::BINARY, 'outer_key' => ParameterType::BINARY],
        );

        if (\in_array($metadata->getTypeOfField($metadata->getSingleIdentifierFieldName()), [Types::INTEGER, Types::BIGINT, Types::SMALLINT], true)) {
            return [array_map(intval(...), $ids), ArrayParameterType::INTEGER];
        }

        return [array_map(strval(...), $ids), ArrayParameterType::STRING];
    }
}
