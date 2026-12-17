<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Symfony\Component\HttpFoundation\Response;

final readonly class QueryCollectionTool implements ToolInterface
{
    private const int MAX_PER_PAGE = 100;

    public function __construct(
        private ResourceCatalog $catalog,
        private ListParameters $listParameters,
        private FieldDescriber $fields,
        private SubRequestReader $reader,
        private ToolError $error,
        private int $readingBound,
    ) {
    }

    public function name(): string
    {
        return 'query_collection';
    }

    public function description(): string
    {
        return <<<'TXT'
            Read a list you may read, named as list_resources names it. `params` are that list's own
            filters plus order[...], page and itemsPerPage (100 at most; 0 returns only the count).
            `fields` keeps only the fields you name. Each item carries its @id for get_item.
            `coverage` says how much of the result this page is; `guidance` appears when the total is
            above the reading bound. Compose only from complete reads within the bound and state the
            totals you read; count with coverage.total when a filter expresses the question; never add
            up amounts: use aggregate.
            TXT;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'description' => 'A list name as list_resources gives it.'],
                'params' => ['type' => 'object', 'description' => 'Filters of that list as name and value, all strings. Sort with order[<sortKey>] set to asc or desc; page with page and itemsPerPage.'],
                'fields' => ['type' => 'string', 'description' => 'Field names to keep in each item, separated by commas, as list_resources names them. @id is always kept. Leave out for every field.'],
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

        $params = $arguments['params'] ?? [];
        $declared = $this->catalog->declaredParamBaseKeys($resource);
        $refusal = $this->listParameters->refusal($resource, $class, $collection, $params, $declared);
        if (null !== $refusal) {
            return $refusal;
        }
        \assert(\is_array($params));
        $perPage = $params['itemsPerPage'] ?? null;
        if (null !== $perPage && (!is_numeric($perPage) || (int) $perPage < 0 || (int) $perPage > self::MAX_PER_PAGE)) {
            return $this->error->invalidValue(\sprintf('itemsPerPage is a number from 0 to %d', self::MAX_PER_PAGE));
        }

        $kept = [];
        $fields = $arguments['fields'] ?? null;
        if (\is_string($fields) && '' !== trim($fields)) {
            $served = ['@id', ...array_keys($this->fields->of($class, $collection))];
            $asked = array_values(array_filter(array_map(trim(...), explode(',', $fields))));
            $unknown = array_diff($asked, $served);
            if ([] !== $unknown) {
                return $this->error->invalidValue(\sprintf("'%s' is not a field of '%s'. Fields: %s.", implode("', '", $unknown), $resource, implode(', ', $served)));
            }
            $kept = array_flip(['@id', ...$asked]);
        }

        $path = $this->catalog->pathOf($resource);
        $response = $this->reader->get($path, $params);
        if ($response->getStatusCode() >= 400) {
            $refusal = $this->reader->refusal($response);
            if (null !== $refusal && Response::HTTP_GATEWAY_TIMEOUT === $response->getStatusCode()) {
                return $this->error->refused($refusal.' '.$this->listParameters->narrowing($class, $collection, $declared).'.');
            }

            return null !== $refusal ? $this->error->refused($refusal) : $this->error->forStatus($response->getStatusCode());
        }

        $body = $this->reader->body($response);
        $items = LeanRows::of(array_values((array) ($body['member'] ?? [])));
        if ([] !== $kept) {
            $items = array_map(static fn (array $item): array => array_intersect_key($item, $kept), $items);
        }
        $total = isset($body['totalItems']) ? (int) $body['totalItems'] : null;
        $matched = $total ?? \count($items);
        $overBound = $matched > $this->readingBound;
        $items = \array_slice($items, 0, $this->readingBound);
        $view = (array) ($body['view'] ?? []);
        $page = max(1, (int) ($params['page'] ?? 1));
        $lastPage = self::pageOf($view['last'] ?? null) ?? $page;

        $url = ReadUrl::of($path, $params);

        return ToolResult::read([
            'resource' => $resource,
            'url' => $url,
            'items' => $items,
            'coverage' => [
                'returned' => \count($items),
                'total' => $total,
                'page' => $page,
                'pagesRemaining' => max(0, $lastPage - $page),
                'lastPage' => !isset($view['next']),
                'overBound' => $overBound,
            ],
            'guidance' => $overBound ? \sprintf(
                '%d records exceed the %d-record reading bound: do not compose or count from pages. %s; the total above is exact.',
                $matched,
                $this->readingBound,
                $this->listParameters->narrowing($class, $collection, $declared),
            ) : null,
            'totalItems' => $total,
        ], $resource, $url);
    }

    private static function pageOf(mixed $link): ?int
    {
        if (!\is_string($link)) {
            return null;
        }
        parse_str((string) parse_url($link, \PHP_URL_QUERY), $query);

        return isset($query['page']) && is_numeric($query['page']) ? (int) $query['page'] : null;
    }
}
