<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\State\Util\StateOptionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Security\FieldReadAccess;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Optional;

final readonly class QueryParameterDecorator implements ResourceMetadataCollectionFactoryInterface
{
    use StateOptionsTrait;

    private const array IRI = ['type' => 'string', 'format' => 'iri-reference'];

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $inner,
        private ManagerRegistry $doctrine,
        private FieldReadAccess $readAccess,
    ) {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->inner->create($resourceClass);

        foreach ($collection as $resource) {
            $operations = $resource->getOperations();
            foreach ($operations ?? [] as $name => $operation) {
                $parameters = $operation->getParameters();
                if (null !== $parameters) {
                    $class = $operation->getClass() ?? $resourceClass;
                    $this->checkSearchPaths($parameters, $class, $this->getStateOptionsClass($operation, $class, Options::class) ?? $class);
                    $operations->add($name, $operation->withParameters($this->withDefaults($parameters, $operation->getClass() ?? $resourceClass)));
                }
            }
        }

        return $collection;
    }

    /** A typo in a searched path, or a path that skips the resource's own property, fails here, not on each request. */
    private function checkSearchPaths(Parameters $parameters, string $resourceClass, string $entityClass): void
    {
        foreach ($parameters as $parameter) {
            if ($parameter instanceof SearchParameter && class_exists($resourceClass) && class_exists($entityClass)) {
                foreach ($parameter->getProperties() ?? [] as $path) {
                    if ($resourceClass !== $entityClass) {
                        $this->readAccess->checkOwnProperty($resourceClass, $path);
                    }
                    if (str_contains($path, '.')) {
                        $this->readAccess->checkPath($entityClass, $path);
                    }
                }
            }
        }
    }

    private function withDefaults(Parameters $parameters, string $class): Parameters
    {
        $declared = [];
        $open = [];
        $withDefaults = new Parameters();
        foreach ($parameters as $key => $parameter) {
            $key = (string) $key;
            if ($parameter instanceof QueryParameter) {
                $filter = $parameter->getFilter();
                if (null === $parameter->getConstraints() && null !== $filter && is_a($filter, ValueConstrainedFilterInterface::class, true)) {
                    $parameter = $parameter->withConstraints($filter::getValueConstraints());
                }
                // A method call such as Type::enum() is not allowed in an attribute.
                if (null === $parameter->getNativeType() && $filter instanceof EnumFilter) {
                    $parameter = $parameter->withNativeType(Type::enum($filter->enum));
                }
                // On the OpenAPI parameters only: a `schema:` would also change how the value is cast and validated.
                if (null === $parameter->getOpenApi() && $filter instanceof IriFilter) {
                    $parameter = $parameter->withOpenApi([
                        new OpenApiParameter($key, 'query', schema: self::IRI),
                        new OpenApiParameter($key.'[]', 'query', schema: ['type' => 'array', 'items' => self::IRI], style: 'deepObject', explode: true),
                    ]);
                }
                if (null === $parameter->getDescription() && $filter instanceof FreeTextQueryFilter && null !== $parameter->getProperties()) {
                    $parameter = $parameter->withDescription('Searches '.implode(', ', $parameter->getProperties()));
                }
                if (null === $parameter->getProperty() && 1 === preg_match('/^\w+(\.\w+)+$/', $key)) {
                    $parameter = $parameter->withProperty($key);
                }
                if ($filter instanceof IriTreeFilter) {
                    $entityManager = class_exists($class) ? $this->doctrine->getManagerForClass($class) : null;
                    if (!$entityManager instanceof EntityManagerInterface || !class_exists($class)) {
                        throw new \LogicException(\sprintf('IriTreeFilter on "%s": %s is not a Doctrine ORM entity.', $key, $class));
                    }
                    $filter->tree($entityManager, $class, $parameter->getProperty() ?? $key);
                }
                if (1 === preg_match('/^(\w+)\[(:property|[\w.]+)\]$/', $key, $matches)) {
                    $properties = ':property' === $matches[2] ? $parameter->getProperties() : [$matches[2]];
                    $declared[$matches[1]] = [...$declared[$matches[1]] ?? [], ...$properties ?? []];
                    if (null === $properties) {
                        $open[$matches[1]] = true;
                    }
                }
            }
            $withDefaults = $withDefaults->with($key, $parameter);
        }

        foreach ($declared as $base => $properties) {
            if (!$parameters->has($base)) {
                // API Platform's strict validation compares the query's top-level key (`order`) with the expanded keys (`order[email]`), so it refuses every sort without this.
                $withDefaults = $withDefaults->with($base, new QueryParameter(
                    key: $base,
                    openApi: false,
                    hydra: false,
                    // Without `properties:`, API Platform accepts every property, so the field list is not known here.
                    constraints: isset($open[$base]) ? null : [new Collection(fields: array_fill_keys($properties, new Optional()))],
                ));
            }
        }

        return $withDefaults;
    }
}
