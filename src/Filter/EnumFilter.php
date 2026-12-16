<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Filter\Validator\FilterOperators;

// API Platform's ExactFilter takes no [ne].
final readonly class EnumFilter implements FilterInterface, OpenApiParameterFilterInterface, ValueConstrainedFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    /** @param class-string<\BackedEnum> $enum */
    public function __construct(public string $enum)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        \assert($parameter instanceof Parameter);
        $value = $parameter->getValue();
        if (\is_array($value) && !array_is_list($value)) {
            $context = ['parameter' => (clone $parameter)->setValue($value['ne'] ?? null), 'operator' => '!='] + $context;
        }

        new ExactFilter()->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $context);
    }

    public static function getValueConstraints(): array
    {
        // QueryParameterDecorator sets the nativeType, so API Platform casts each value to the enum and leaves a value outside it uncast.
        return [new FilterOperators(['ne'], \BackedEnum::class)];
    }

    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = (string) $parameter->getKey();
        $schema = $parameter->getSchema() ?? ['type' => 'string'];

        return [
            new OpenApiParameter(name: $key, in: 'query', schema: $schema),
            new OpenApiParameter(name: $key.'[]', in: 'query', schema: ['type' => 'array', 'items' => $schema], style: 'deepObject', explode: true),
            new OpenApiParameter(name: $key.'[ne]', in: 'query', schema: $schema),
        ];
    }
}
