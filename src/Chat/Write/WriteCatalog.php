<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Error;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Mibtech\FoundryBundle\Chat\Extension\WritePolicyInterface;
use Mibtech\FoundryBundle\Chat\Tool\FieldDescriber;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Every write operation of the API, named `<resource>.<operation>`: the resource is the path's
 * leading segments, as list_resources names it; the operation is create, update, delete, or the
 * action's fixed segments after the record (steps_approve). Nothing here is listed by hand.
 */
final class WriteCatalog
{
    private const array WRITE_METHODS = ['POST', 'PATCH', 'PUT', 'DELETE'];

    /** @var array<string, WriteOperation>|null */
    private ?array $operations = null;

    /** @var array<string, list<array{name: string, type: string, required?: true, to?: string, values?: list<int|string>}>> */
    private array $fields = [];

    public function __construct(
        private readonly ResourceNameCollectionFactoryInterface $resourceNames,
        private readonly ResourceMetadataCollectionFactoryInterface $metadata,
        private readonly FieldDescriber $describer,
        private readonly WritePolicyInterface $policy,
        private readonly WriteExclusions $exclusions,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ?ResourceAccessCheckerInterface $access,
        private readonly bool $enabled,
    ) {
    }

    /** The project's kill switch: off, the chat proposes nothing and no proposal is applied. */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function get(string $name): ?WriteOperation
    {
        return $this->build()[$name] ?? null;
    }

    /** @return list<WriteOperation> */
    public function forResource(string $resource): array
    {
        return array_values(array_filter($this->build(), static fn (WriteOperation $write): bool => $write->resource === $resource));
    }

    /** @return list<string> */
    public function resourceNames(): array
    {
        $names = array_values(array_unique(array_map(static fn (WriteOperation $write): string => $write->resource, $this->build())));
        sort($names);

        return $names;
    }

    /**
     * Whether the person may propose it, as far as can be told without the record: the route's own
     * security on a record runs again on the dry run and on the apply.
     */
    public function mayPropose(WriteOperation $write): bool
    {
        if (!$this->isAllowed($write)) {
            return false;
        }
        $security = $write->http->getSecurity();
        if (null === $security || null === $this->access) {
            return true;
        }

        try {
            return $this->access->isGranted($write->class, $security, ['object' => null, 'previous_object' => null]);
        } catch (\Throwable) {
            return true;
        }
    }

    /** Writes are on and the project's policy lets the chat propose it for the person; the route's own security is not asked. */
    public function isAllowed(WriteOperation $write): bool
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $this->enabled && $user instanceof UserInterface && $this->policy->allows($user, $write->http);
    }

    public function exclusionOf(WriteOperation $write): ?string
    {
        return $this->exclusions->reasonFor($write);
    }

    /** @return list<array{name: string, type: string, required?: true, to?: string, values?: list<int|string>}> */
    public function fieldsOf(WriteOperation $write): array
    {
        return $this->fields[$write->name] ??= array_values($this->describer->writable($write->class, $write->http, $write->sendsWholeRecord()));
    }

    /** @return array<string, WriteOperation> */
    private function build(): array
    {
        if (null !== $this->operations) {
            return $this->operations;
        }

        $operations = [];
        foreach ($this->resourceNames->create() as $class) {
            foreach ($this->metadata->create($class) as $resource) {
                $collectionPaths = [];
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if ($operation instanceof GetCollection) {
                        $collectionPaths[] = self::template($operation);
                    }
                }
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if ($operation instanceof NotExposed || $operation instanceof Error || $operation->getClass() !== $class
                        || null !== $operation->getDeprecationReason() || !\in_array($operation->getMethod(), self::WRITE_METHODS, true)) {
                        continue;
                    }
                    $write = self::describe($class, $operation, $collectionPaths);
                    $operations[$write->name] = $write;
                }
            }
        }
        ksort($operations);

        return $this->operations = $operations;
    }

    /**
     * @param class-string $class
     * @param list<string> $collectionPaths
     */
    private static function describe(string $class, HttpOperation $operation, array $collectionPaths): WriteOperation
    {
        $path = self::template($operation);
        $segments = explode('/', trim($path, '/'));
        $variables = array_values(array_filter($segments, static fn (string $s): bool => str_starts_with($s, '{')));
        $leading = [];
        foreach ($segments as $segment) {
            if (str_starts_with($segment, '{')) {
                break;
            }
            $leading[] = $segment;
        }

        [$kind, $verb] = match (true) {
            $operation instanceof Delete => [WriteOperation::DELETE, 'delete'],
            'POST' === $operation->getMethod() && [] === $variables && !\in_array(\dirname($path), $collectionPaths, true) => [WriteOperation::CREATE, 'create'],
            'POST' !== $operation->getMethod() && [] !== $variables && str_starts_with((string) end($segments), '{') => [WriteOperation::UPDATE, 'update'],
            default => [WriteOperation::ACTION, self::actionName($segments, [] === $variables ? \count($segments) - 1 : \count($leading))],
        };
        if (WriteOperation::ACTION === $kind && [] === $variables) {
            array_pop($leading);
        }
        $resource = implode('/', $leading);

        return new WriteOperation(
            name: $resource.'.'.$verb,
            resource: $resource,
            operation: $verb,
            kind: $kind,
            class: $class,
            http: $operation,
            uriTemplate: rtrim((string) $operation->getRoutePrefix(), '/').$path,
            pathFields: array_values(array_diff(array_map(static fn (string $v): string => trim($v, '{}'), $variables), ['id'])),
        );
    }

    /**
     * The fixed segments after the record name the action, so /x/{id}/y/{v}/z is y_z and never
     * collides with /x/{id}/z.
     *
     * @param list<string> $segments
     */
    private static function actionName(array $segments, int $from): string
    {
        $fixed = array_filter(\array_slice($segments, $from), static fn (string $s): bool => !str_starts_with($s, '{'));

        return str_replace('-', '_', implode('_', $fixed));
    }

    private static function template(HttpOperation $operation): string
    {
        return str_replace('{._format}', '', (string) $operation->getUriTemplate());
    }
}
