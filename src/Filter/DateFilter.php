<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Filter\Validator\DateComparison;

final class DateFilter implements FilterInterface, OpenApiParameterFilterInterface, ValueConstrainedFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        new ComparisonFilter(new ExactFilter())->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $context);
    }

    public static function getValueConstraints(): array
    {
        return [new DateComparison()];
    }

    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = (string) $parameter->getKey();

        return array_map(
            static fn (string $operator): OpenApiParameter => new OpenApiParameter(name: "{$key}[{$operator}]", in: 'query', schema: ['oneOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'format' => 'date-time']]]),
            DateComparison::OPERATORS,
        );
    }
}
