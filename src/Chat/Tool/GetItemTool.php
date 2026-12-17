<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RouterInterface;

final readonly class GetItemTool implements ToolInterface
{
    public function __construct(
        private ResourceCatalog $catalog,
        private RouterInterface $router,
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

    public function call(array $arguments): ToolResult
    {
        $iri = \is_string($arguments['iri'] ?? null) ? $arguments['iri'] : '';
        $path = parse_url($iri, \PHP_URL_PATH);
        $operationName = \is_string($path) && '' !== $path ? $this->match($path)['_api_operation_name'] ?? null : null;
        if (!\is_string($path) || !\is_string($operationName) || !$this->catalog->isItemOperation($operationName)) {
            return $this->error->outOfBoundaryIri($iri);
        }

        $response = $this->reader->get($path);
        if ($response->getStatusCode() >= 400) {
            return $this->error->notFound();
        }

        return ToolResult::read(LeanRows::of($this->reader->body($response)), trim(\dirname($path), '/'), $path);
    }

    /**
     * The route an @id reads through, matched under a GET context without changing the shared one.
     *
     * @return array<string, mixed>
     */
    private function match(string $path): array
    {
        $context = clone $this->router->getContext();
        $context->setMethod('GET');

        try {
            return new UrlMatcher($this->router->getRouteCollection(), $context)->match($path);
        } catch (RoutingException) {
            return [];
        }
    }
}
