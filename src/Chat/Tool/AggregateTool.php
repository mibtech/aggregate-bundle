<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Mibtech\FoundryBundle\Aggregate\AggregateFunction;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;

/** Runs on the list's own aggregate endpoint, so the aggregate's field checks apply to the chat as to anyone. */
final readonly class AggregateTool implements ToolInterface
{
    private const int GROUPS_PER_PAGE = 100;

    public function __construct(
        private ResourceCatalog $catalog,
        private ListParameters $listParameters,
        private SubRequestReader $reader,
        private ToolError $error,
        private int $readingBound,
    ) {
    }

    public function name(): string
    {
        return 'aggregate';
    }

    public function description(): string
    {
        return <<<'TXT'
            Count, sum, average, min, max or count distinct over a list's rows, grouped by its fields:
            "orders per status", "visits per month and contact". Exact, computed live from the rows you
            may read, with the list's own `params` (its filters) applied first. `list_resources` on the
            list shows what it offers under `aggregate` (groupBy, dates, measures); a list without that
            section has no aggregate. Rows carry the group keys as named, `count`, then one object per
            aggregated field; a `null` key is the unattributed group and belongs in the answer; `totals`
            is the same query ungrouped. Use this instead of counting pages or adding up amounts.
            TXT;
    }

    public function inputSchema(): array
    {
        $list = static fn (string $description): array => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $description];

        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'description' => 'A list name as list_resources gives it; its description shows what it aggregates under `aggregate`.'],
                'groupBy' => $list('Fields to group by, from aggregate.groupBy, a dotted one read through its relation. Left out: one row for the whole result.'),
                'interval' => ['type' => 'object', 'description' => 'For a date in groupBy, the period of its key: day, week, month, quarter or year, as {"createdAt": "month"}. Default day.'],
                'sum' => $list('Measures to sum, from aggregate.measures.'),
                'avg' => $list('Measures to average.'),
                'min' => $list('Measures or dates whose smallest value is wanted.'),
                'max' => $list('Measures or dates whose largest value is wanted.'),
                'distinct' => $list('Group-by fields (not dates) whose number of distinct values is wanted.'),
                'order' => ['type' => 'object', 'description' => 'One sort, as {"count": "desc"}: a group key of the call or a field.function path such as amount.sum. Default: the first function asked, else count, descending.'],
                'params' => ['type' => 'object', 'description' => "The list's own filters, the same `params` as query_collection. They apply before grouping; sorting and paging are the arguments above."],
                'page' => ['type' => 'integer', 'description' => 'Page of groups, 100 per page. Left out: the first.'],
            ],
            'required' => ['resource'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments, Conversation $conversation): ToolResult
    {
        $resource = \is_string($arguments['resource'] ?? null) ? $arguments['resource'] : '';
        $collection = $this->catalog->collectionOperation($resource);
        $class = $this->catalog->classForRoute($resource);
        if (null === $collection || null === $class) {
            return $this->error->unknownResource($resource, $this->catalog->routeNames());
        }
        if (null === $this->catalog->aggregateDeclaration($resource)) {
            return $this->error->notAggregatable($resource, $this->catalog->aggregatableRouteNames());
        }

        $filters = $arguments['params'] ?? [];
        $declared = array_values(array_diff($this->catalog->declaredParamBaseKeys($resource), ResourceCatalog::PAGING_PARAMS, ['order']));
        $refusal = $this->listParameters->refusal($resource, $class, $collection, $filters, $declared);
        if (null !== $refusal) {
            return $refusal;
        }
        \assert(\is_array($filters));

        $path = $this->catalog->aggregatePathOf($resource);
        $params = $filters + self::aggregateParams($arguments);
        $response = $this->reader->get($path, $params);
        if ($response->getStatusCode() >= 400) {
            $refusal = $this->reader->refusal($response);

            return null !== $refusal ? $this->error->refused($refusal) : $this->error->forStatus($response->getStatusCode());
        }

        $body = $this->reader->body($response);
        $view = (array) ($body['view'] ?? []);
        $totalGroups = (int) ($body['totalItems'] ?? 0);
        $overBound = $totalGroups > $this->readingBound;
        $url = ReadUrl::of($path, $params);

        return ToolResult::read([
            'resource' => $resource,
            'url' => $url,
            'rows' => \array_slice(LeanRows::of(array_values((array) ($body['member'] ?? []))), 0, $this->readingBound),
            'totals' => isset($body['totals']) ? LeanRows::of((array) $body['totals']) : null,
            'totalGroups' => $totalGroups,
            'page' => \is_int($arguments['page'] ?? null) ? $arguments['page'] : 1,
            'lastPage' => !isset($view['next']),
            'overBound' => $overBound,
            'guidance' => $overBound ? \sprintf(
                '%d groups exceed the %d-row reading bound: do not compose from pages. Group by fewer or coarser keys, or %s.',
                $totalGroups,
                $this->readingBound,
                lcfirst($this->listParameters->narrowing($class, $collection, $declared)),
            ) : null,
        ], $resource, $url);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function aggregateParams(array $arguments): array
    {
        $params = ['itemsPerPage' => self::GROUPS_PER_PAGE];
        $names = ['groupBy', 'interval', 'order', 'page', ...array_map(static fn (AggregateFunction $function): string => $function->value, AggregateFunction::ASKABLE)];
        foreach ($names as $name) {
            if (null !== ($arguments[$name] ?? null)) {
                $params[$name] = $arguments[$name];
            }
        }

        return $params;
    }
}
