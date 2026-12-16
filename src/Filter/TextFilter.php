<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\EndSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\StartSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\WordStartSearchFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Filter\Validator\FilterOperators;

final class TextFilter implements FilterInterface, OpenApiParameterFilterInterface, ValueConstrainedFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    private const array SEARCHES = [
        'contains' => PartialSearchFilter::class,
        'start' => StartSearchFilter::class,
        'end' => EndSearchFilter::class,
        'word' => WordStartSearchFilter::class,
    ];

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        \assert($parameter instanceof Parameter);
        $value = $parameter->getValue();

        if (!\is_array($value) || array_is_list($value)) {
            new ExactFilter()->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $context);

            return;
        }

        foreach ($value as $operator => $operand) {
            if (!\is_string($operand) || '' === $operand) {
                continue;
            }
            $operandContext = ['parameter' => (clone $parameter)->setValue($operand)] + $context;
            if ('ne' === $operator) {
                new ExactFilter()->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, ['operator' => '!='] + $operandContext);
            } elseif (isset(self::SEARCHES[$operator])) {
                new (self::SEARCHES[$operator])()->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $operandContext);
            }
        }
    }

    public static function getValueConstraints(): array
    {
        return [new FilterOperators(self::operators())];
    }

    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = (string) $parameter->getKey();
        $parameters = [
            new OpenApiParameter(name: $key, in: 'query', schema: ['type' => 'string']),
            new OpenApiParameter(name: $key.'[]', in: 'query', schema: ['type' => 'array', 'items' => ['type' => 'string']], style: 'deepObject', explode: true),
        ];
        foreach (self::operators() as $operator) {
            $parameters[] = new OpenApiParameter(name: "{$key}[{$operator}]", in: 'query', schema: ['type' => 'string']);
        }

        return $parameters;
    }

    /** @return list<string> */
    private static function operators(): array
    {
        return ['ne', ...array_keys(self::SEARCHES)];
    }
}
