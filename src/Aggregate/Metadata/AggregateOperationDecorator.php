<?php

namespace Mibtech\FoundryBundle\Aggregate\Metadata;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Mibtech\FoundryBundle\Aggregate\AggregateDeclaration;
use Mibtech\FoundryBundle\Aggregate\AggregateDeclarations;
use Mibtech\FoundryBundle\Aggregate\AggregateFunction;
use Mibtech\FoundryBundle\Aggregate\AggregateResponseSchema;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Aggregate\Interval;
use Mibtech\FoundryBundle\Aggregate\State\AggregateProvider;

/** Decorates outside the factories that build the collection's parameters, so it copies them complete. */
final readonly class AggregateOperationDecorator implements ResourceMetadataCollectionFactoryInterface
{
    public const string DESCRIPTION = 'Counts, sums and other figures per group, computed live from the rows you may read. A null key is the group of rows without a value and belongs in the answer.';

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $inner,
        private AggregateDeclarations $declarations,
    ) {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->inner->create($resourceClass);
        $attribute = class_exists($resourceClass) ? AggregateDeclarations::attributeOf($resourceClass) : null;
        if (null === $attribute) {
            return $collection;
        }

        $found = self::primaryWithItsOperations($collection, $resourceClass);
        if (null !== $found) {
            [$primary, $owner] = $found;
            $aggregate = $this->aggregateOperation($resourceClass, $primary, $attribute);
            $owner->add((string) $aggregate->getName(), $aggregate);
        }

        return $collection;
    }

    /** The class's own collection without URI variables and with the shortest path, over all its resources. */
    public static function primaryCollection(ResourceMetadataCollection $collection, string $resourceClass): ?GetCollection
    {
        return self::primaryWithItsOperations($collection, $resourceClass)[0] ?? null;
    }

    /** @return array{GetCollection, Operations<HttpOperation>}|null */
    private static function primaryWithItsOperations(ResourceMetadataCollection $collection, string $resourceClass): ?array
    {
        $found = null;
        foreach ($collection as $resource) {
            $operations = $resource->getOperations();
            $candidate = null === $operations ? null : self::shortestCollection($operations, $resourceClass);
            if (null !== $operations && null !== $candidate && (null === $found || self::depth($candidate) < self::depth($found[0]))) {
                $found = [$candidate, $operations];
            }
        }

        return $found;
    }

    /** @param Operations<HttpOperation> $operations */
    private static function shortestCollection(Operations $operations, string $resourceClass): ?GetCollection
    {
        $primary = null;
        foreach ($operations as $operation) {
            if (!$operation instanceof GetCollection || $operation->getClass() !== $resourceClass || isset($operation->getExtraProperties()[AggregateDeclaration::EXTRA_PROPERTY])) {
                continue;
            }
            if (!str_contains(AggregateDeclarations::routeOf($operation), '{') && (null === $primary || self::depth($operation) < self::depth($primary))) {
                $primary = $operation;
            }
        }

        return $primary;
    }

    private static function depth(GetCollection $collection): int
    {
        return substr_count(AggregateDeclarations::routeOf($collection), '/');
    }

    /** @param class-string $class */
    private function aggregateOperation(string $class, GetCollection $collection, Aggregatable $attribute): GetCollection
    {
        $declaration = $this->declarations->resolve($class, $collection, $attribute);

        $parameters = new Parameters();
        foreach ($collection->getParameters() ?? [] as $key => $parameter) {
            if (!self::isSortKey((string) $key)) {
                $parameters = $parameters->with((string) $key, $parameter);
            }
        }
        foreach ($this->ownParameters($declaration) as $key => $parameter) {
            $parameters = $parameters->with($key, $parameter->withKey($key));
        }

        $template = \sprintf('/%s/aggregate{._format}', $declaration->route);
        $openapi = $collection->getOpenapi();
        if (false !== $openapi) {
            $openapi = ($openapi instanceof OpenApiOperation ? $openapi : new OpenApiOperation())->withResponse(200, AggregateResponseSchema::response($declaration));
        }

        // Derived from the collection so it keeps the controller, formats, security and class the inner factories gave it.
        return $collection
            ->withUriTemplate($template)
            ->withName(\sprintf('_api_%s_get_collection', $template))
            ->withDescription(self::DESCRIPTION)
            ->withOpenapi($openapi)
            ->withProvider(AggregateProvider::class)
            ->withForceEager(false)
            ->withParameters($parameters)
            ->withStrictQueryParameterValidation(true)
            ->withPaginationItemsPerPage(100)
            ->withPaginationMaximumItemsPerPage(100)
            ->withPaginationClientItemsPerPage(true)
            ->withNormalizationContext(['skip_null_values' => false])
            ->withExtraProperties($collection->getExtraProperties() + [AggregateDeclaration::EXTRA_PROPERTY => $declaration->toArray()]);
    }

    /** A collection's sort parameters would clash with the aggregate's own `order`. */
    private static function isSortKey(string $key): bool
    {
        return 'order' === $key || str_starts_with($key, 'order[');
    }

    /** @return array<string, QueryParameter> */
    private function ownParameters(AggregateDeclaration $declaration): array
    {
        $list = static fn (array $enum): array => ['type' => 'array', 'items' => [] === $enum ? ['type' => 'string'] : ['type' => 'string', 'enum' => $enum]];
        $keyed = static fn (array $enum): array => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => $enum]];
        $words = static fn (array $names): string => [] === $names ? 'none' : implode(', ', $names);

        $parameters = [
            'groupBy' => new QueryParameter(
                schema: $list($declaration->groupByFields()),
                description: \sprintf('Fields to group by, one per groupBy[]: %s. A date takes interval[<date>]. None: the root totals.', $words($declaration->groupByFields())),
                castToArray: true,
            ),
            'interval' => new QueryParameter(
                schema: $keyed(Interval::values()),
                description: \sprintf('Unit of a date in groupBy[], as interval[<date>]=<unit>. Dates: %s. Units: day (default), week, month, quarter, year.', $words($declaration->dates()))
                    .(null === $declaration->dayWindow ? '' : \sprintf(' By day, the date needs a lower bound ([gte] or [gt]) and an upper bound ([lte] or [lt]) at most %d days apart, the lower first.', $declaration->dayWindow)),
                castToArray: true,
            ),
        ];
        foreach (AggregateFunction::ASKABLE as $function) {
            $accepted = $declaration->acceptedFor($function);
            $parameters[$function->value] = new QueryParameter(
                schema: $list($accepted),
                description: \sprintf('%s of a field, one per %s[]. Accepts: %s.', ucfirst($function->value), $function->value, $words($accepted)),
                castToArray: true,
            );
        }
        $parameters['order'] = new QueryParameter(
            schema: $keyed(['asc', 'desc']),
            description: 'One order[<key>]=asc|desc on a group key of the call or a <field>.<function> path. Default: the first function asked (sum, avg, min, max, distinct), else count, descending. A relation key orders by its identifier.',
            castToArray: true,
        );

        return $parameters;
    }
}
