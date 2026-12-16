<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Filter\Validator\FilterOperators;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

// API Platform's IriFilter fails on a resource's own identifier ("No mapping found for field 'id'").
final readonly class SelfIriFilter implements FilterInterface, OpenApiParameterFilterInterface, ValueConstrainedFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function __construct(private IriConverterInterface $iriConverter)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'];
        \assert($parameter instanceof Parameter);
        $value = $parameter->getValue();
        $operator = '=';
        if (\is_array($value) && !array_is_list($value)) {
            $value = $value['ne'] ?? null;
            $operator = '!=';
        }
        if (\is_array($value)) {
            $value = array_values(array_filter($value, static fn (mixed $iri): bool => '' !== $iri));
        }
        if (null === $value || '' === $value || [] === $value) {
            return;
        }

        $ids = array_map(fn (mixed $iri): mixed => $this->id((string) $iri, $resourceClass, $queryBuilder), (array) $value);
        new ExactFilter()->apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, [
            'parameter' => (clone $parameter)->setValue(\is_array($value) ? $ids : $ids[0]),
            'operator' => $operator,
        ] + $context);
    }

    public static function getValueConstraints(): array
    {
        return [new FilterOperators(['ne'])];
    }

    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = (string) $parameter->getKey();

        return [
            new OpenApiParameter(name: $key, in: 'query', schema: ['type' => 'string', 'format' => 'iri-reference']),
            new OpenApiParameter(name: $key.'[]', in: 'query', schema: ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'iri-reference']], style: 'deepObject', explode: true),
            new OpenApiParameter(name: $key.'[ne]', in: 'query', schema: ['type' => 'string', 'format' => 'iri-reference']),
        ];
    }

    private function id(string $iri, string $resourceClass, QueryBuilder $queryBuilder): mixed
    {
        try {
            $resource = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (InvalidArgumentException $e) {
            // An HTTP exception, so a client's mistake is logged as a warning, not as critical.
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
        if (!$resource instanceof $resourceClass) {
            throw new BadRequestHttpException('filter.other_resource_iri');
        }
        $identifiers = $queryBuilder->getEntityManager()->getClassMetadata($resource::class)->getIdentifierValues($resource);

        return reset($identifiers);
    }
}
