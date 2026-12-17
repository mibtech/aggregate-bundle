<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Mibtech\FoundryBundle\Aggregate\AggregateDeclaration;
use Mibtech\FoundryBundle\Aggregate\AggregateDeclarations;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The lists the tools read, named by their route. Built from metadata alone and cached; whether
 * the person may read one is asked on every call.
 */
final class ResourceCatalog
{
    /** The paging parameters a tool accepts on every list, whether or not it declares them. */
    public const array PAGING_PARAMS = ['page', 'itemsPerPage'];

    /** @var array<string, array{class: class-string, operation: GetCollection, params: list<string>}>|null */
    private ?array $collections = null;

    /** @var array<class-string, Get> */
    private array $itemOperations = [];

    /** @var array<string, true> */
    private array $itemOperationNames = [];

    /** @var array<string, array{declaration: AggregateDeclaration, operation: GetCollection}> collection route → its aggregate */
    private array $aggregates = [];

    public function __construct(
        private readonly ResourceNameCollectionFactoryInterface $resourceNames,
        private readonly ResourceMetadataCollectionFactoryInterface $metadata,
        private readonly UrlGeneratorInterface $urls,
        private readonly ?ResourceAccessCheckerInterface $access,
    ) {
    }

    /** @return list<string> the lists the person may read */
    public function routeNames(): array
    {
        return array_values(array_filter(array_keys($this->build()), $this->isVisible(...)));
    }

    public function collectionOperation(string $route): ?GetCollection
    {
        return $this->isVisible($route) ? $this->build()[$route]['operation'] : null;
    }

    /** @return class-string|null */
    public function classForRoute(string $route): ?string
    {
        return $this->build()[$route]['class'] ?? null;
    }

    /** @param class-string $class */
    public function routeForClass(string $class): ?string
    {
        foreach ($this->build() as $route => $entry) {
            if ($entry['class'] === $class && $this->isVisible($route)) {
                return $route;
            }
        }

        return null;
    }

    public function purposeOf(string $route): ?string
    {
        $firstLine = strtok((string) $this->collectionOperation($route)?->getDescription(), "\n");

        return false === $firstLine ? null : $firstLine;
    }

    /** @return list<string> */
    public function declaredParamBaseKeys(string $route): array
    {
        return $this->build()[$route]['params'] ?? [];
    }

    public function pathOf(string $route): string
    {
        return $this->urls->generate((string) $this->build()[$route]['operation']->getName());
    }

    /** @param class-string $class */
    public function itemOperationForClass(string $class): ?Get
    {
        $this->build();

        return $this->itemOperations[$class] ?? null;
    }

    public function isItemOperation(string $operationName): bool
    {
        $this->build();

        return isset($this->itemOperationNames[$operationName]);
    }

    /** The aggregate a list the person may read carries, when its entity is #[Aggregatable]. */
    public function aggregateDeclaration(string $route): ?AggregateDeclaration
    {
        $this->build();

        return $this->isVisible($route) ? ($this->aggregates[$route]['declaration'] ?? null) : null;
    }

    public function aggregatePathOf(string $route): string
    {
        $this->build();

        return $this->urls->generate((string) $this->aggregates[$route]['operation']->getName());
    }

    /** @return list<string> */
    public function aggregatableRouteNames(): array
    {
        return array_values(array_filter($this->routeNames(), fn (string $route): bool => null !== $this->aggregateDeclaration($route)));
    }

    private function isVisible(string $route): bool
    {
        $entry = $this->build()[$route] ?? null;
        if (null === $entry) {
            return false;
        }
        $security = $entry['operation']->getSecurity();
        if (null === $security || null === $this->access) {
            return true;
        }

        try {
            return $this->access->isGranted($entry['class'], (string) $security, ['object' => null, 'previous_object' => null]);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array{class: class-string, operation: GetCollection, params: list<string>}> */
    private function build(): array
    {
        if (null !== $this->collections) {
            return $this->collections;
        }

        $collections = [];
        foreach ($this->resourceNames->create() as $class) {
            foreach ($this->metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $name => $operation) {
                    if ($operation->getClass() !== $class) {
                        continue;
                    }
                    $aggregate = AggregateDeclaration::fromOperation($operation);
                    if (null !== $aggregate && $operation instanceof GetCollection) {
                        $this->aggregates[$aggregate->route] = ['declaration' => $aggregate, 'operation' => $operation];
                    } elseif ($operation instanceof GetCollection && !str_contains($route = AggregateDeclarations::routeOf($operation), '{')) {
                        $collections[$route] = ['class' => $class, 'operation' => $operation, 'params' => self::paramBaseKeys($operation)];
                    } elseif ($operation instanceof Get) {
                        $this->itemOperations[$class] ??= $operation;
                        $this->itemOperationNames[(string) $name] = true;
                    }
                }
            }
        }

        ksort($collections);

        return $this->collections = $collections;
    }

    /** @return list<string> */
    private static function paramBaseKeys(Operation $operation): array
    {
        $keys = self::PAGING_PARAMS;
        foreach ($operation->getParameters() ?? [] as $key => $parameter) {
            $keys[] = substr((string) $key, 0, strcspn((string) $key, '['));
        }

        return array_values(array_unique($keys));
    }
}
