<?php

namespace Mibtech\AggregateBundle\Metadata;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Mibtech\AggregateBundle\Aggregate\AggregateDeclaration;
use Mibtech\AggregateBundle\Aggregate\AggregateDeclarations;
use Mibtech\AggregateBundle\Aggregate\AggregateFunction;
use Mibtech\AggregateBundle\Aggregate\AggregateResponseSchema;
use Mibtech\AggregateBundle\Aggregate\Interval;
use Mibtech\AggregateBundle\Attribute\Aggregatable;
use Mibtech\AggregateBundle\State\AggregateProvider;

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

        foreach ($collection as $resource) {
            $operations = $resource->getOperations();
            $primary = null === $operations ? null : self::primaryCollection($operations, $resourceClass);
            if (null !== $operations && null !== $primary) {
                $aggregate = $this->aggregateOperation($resourceClass, $primary, $attribute);
                $operations->add((string) $aggregate->getName(), $aggregate);
            }
        }

        return $collection;
    }

    /** @param Operations<HttpOperation> $operations */
    public static function primaryCollection(Operations $operations, string $resourceClass): ?GetCollection
    {
        $primary = null;
        foreach ($operations as $operation) {
            if (!$operation instanceof GetCollection || $operation->getClass() !== $resourceClass || isset($operation->getExtraProperties()[AggregateDeclaration::EXTRA_PROPERTY])) {
                continue;
            }
            $route = AggregateDeclarations::routeOf($operation);
            if (!str_contains($route, '{') && (null === $primary || substr_count($route, '/') < substr_count(AggregateDeclarations::routeOf($primary), '/'))) {
                $primary = $operation;
            }
        }

        return $primary;
    }

    /** @param class-string $class */
    private function aggregateOperation(string $class, GetCollection $collection, Aggregatable $attribute): GetCollection
    {
        $collections = [];
        $declaration = $this->declarations->resolve($class, $collection, $attribute, function (string $related) use (&$collections): ?GetCollection {
            if (!\array_key_exists($related, $collections)) {
                $collections[$related] = null;
                foreach ($this->inner->create($related) as $resource) {
                    $operations = $resource->getOperations();
                    $collections[$related] ??= null === $operations ? null : self::primaryCollection($operations, $related);
                }
            }

            return $collections[$related];
        });

        $parameters = new Parameters();
        foreach ($collection->getParameters() ?? [] as $key => $parameter) {
            if (!self::isSortKey((string) $key)) {
                $parameters->add((string) $key, clone $parameter);
            }
        }
        foreach ($this->ownParameters($declaration) as $key => $parameter) {
            $parameters->add($key, $parameter->withKey($key));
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
