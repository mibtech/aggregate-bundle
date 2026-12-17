<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\Operation;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Write\WriteCatalog;

final readonly class ListResourcesTool implements ToolInterface
{
    public function __construct(
        private ResourceCatalog $catalog,
        private FieldDescriber $fields,
        private FilterDescriber $filters,
        private TreatedParameters $treated,
        private WriteCatalog $writes,
        private ToolError $error,
    ) {
    }

    public function name(): string
    {
        return 'list_resources';
    }

    public function description(): string
    {
        return <<<'TXT'
            Discover what you can read. No argument: the lists you may read, each with its purpose and
            whether it has an aggregate. `resource`: its filters, sort keys, fields with their kind,
            whether items can be fetched, what its aggregate offers, and the writes you may propose on
            it with the fields each takes. Call this before query_collection when you do not know the
            list's name. A field missing from a row is empty for that record.
            TXT;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'description' => 'A list name, to get its filters, sort keys and fields.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments, Conversation $conversation): ToolResult
    {
        $resource = $arguments['resource'] ?? null;
        if (\is_string($resource) && '' !== $resource) {
            return $this->describe($resource);
        }

        $resources = [];
        foreach ($this->catalog->routeNames() as $route) {
            $resources[] = ['resource' => $route] + array_filter(['purpose' => $this->catalog->purposeOf($route)]) + ['aggregate' => null !== $this->catalog->aggregateDeclaration($route)];
        }

        return ToolResult::of(['resources' => $resources]);
    }

    private function describe(string $route): ToolResult
    {
        $collection = $this->catalog->collectionOperation($route);
        $class = $this->catalog->classForRoute($route);
        if (null === $collection || null === $class) {
            return $this->error->unknownResource($route, $this->catalog->routeNames());
        }

        $fields = $this->fields->of($class, $collection);
        $item = $this->catalog->itemOperationForClass($class);
        $itemFields = null === $item ? [] : $this->fields->of($class, $item);
        $aggregate = $this->catalog->aggregateDeclaration($route);

        return ToolResult::of(['resource' => $route] + array_filter(['purpose' => $this->catalog->purposeOf($route)]) + [
            'filters' => $this->filters->of($class, $collection),
            'sort' => $this->sortKeysOf($class, $collection),
            'fields' => array_values($fields),
            'itemFields' => array_values(array_diff_key($itemFields, $fields)),
            'item' => null !== $item,
        ] + (null === $aggregate ? [] : ['aggregate' => [
            'groupBy' => $aggregate->groupByFields(),
            'dates' => $aggregate->dates(),
            'measures' => $aggregate->measureFields(),
        ]]) + $this->writesOf($route));
    }

    /** @return array{writes?: list<array<string, mixed>>, notOffered?: list<array{operation: string, reason: string}>} */
    private function writesOf(string $route): array
    {
        if (!$this->writes->isEnabled()) {
            return [];
        }
        $writes = $notOffered = [];
        foreach ($this->writes->forResource($route) as $write) {
            if (!$this->writes->mayPropose($write)) {
                continue;
            }
            $reason = $this->writes->exclusionOf($write);
            if (null !== $reason) {
                $notOffered[] = ['operation' => $write->operation, 'reason' => $reason];
                continue;
            }
            $writes[] = array_filter([
                'operation' => $write->operation,
                'kind' => $write->kind,
                'purpose' => $write->purpose(),
                'fields' => $this->writes->fieldsOf($write),
                'pathFields' => $write->pathFields,
            ], static fn (mixed $value): bool => null !== $value && [] !== $value);
        }

        return array_filter(['writes' => $writes, 'notOffered' => $notOffered]);
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function sortKeysOf(string $class, Operation $collection): array
    {
        $keys = [];
        foreach ($collection->getParameters() ?? [] as $key => $parameter) {
            $key = (string) $key;
            if ('order[:property]' === $key) {
                array_push($keys, ...($parameter->getProperties() ?? []));
            } elseif (str_starts_with($key, 'order[')) {
                $keys[] = $parameter->getProperty() ?? substr($key, \strlen('order['), -1);
            }
        }

        return array_values(array_filter(array_unique($keys), fn (string $property): bool => !$this->treated->isTreated($class, $property)));
    }
}
