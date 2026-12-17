<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;

final readonly class GetItemTool implements ToolInterface
{
    public function __construct(
        private ResourceCatalog $catalog,
        private IriRouteMatcher $routes,
        private SubRequestReader $reader,
        private ToolError $error,
    ) {
    }

    public function name(): string
    {
        return 'get_item';
    }

    public function description(): string
    {
        return <<<'TXT'
            Fetch one record by its @id IRI. Follow a link from a query_collection result or a
            relation; never construct an IRI. Returns the record as the API returns it to you. An IRI
            outside the records you may read returns an error.
            TXT;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'iri' => ['type' => 'string', 'description' => 'An @id returned by another tool. Never build one.'],
            ],
            'required' => ['iri'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments, Conversation $conversation): ToolResult
    {
        $iri = \is_string($arguments['iri'] ?? null) ? $arguments['iri'] : '';
        $path = parse_url($iri, \PHP_URL_PATH);
        $operationName = $this->routes->match($iri)['_api_operation_name'] ?? null;
        if (!\is_string($path) || !\is_string($operationName) || !$this->catalog->isItemOperation($operationName)) {
            return $this->error->outOfBoundaryIri($iri);
        }

        $response = $this->reader->get($path);
        if ($response->getStatusCode() >= 400) {
            return $this->error->notFound();
        }

        return ToolResult::read(LeanRows::of($this->reader->body($response)), trim(\dirname($path), '/'), $path);
    }
}
