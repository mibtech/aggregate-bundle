<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The bundle's tools and the client's, for one answer. A client tool is never run here: its call
 * is handed to the client, and the answer waits for its output.
 */
final class ChatToolbox
{
    /** @var array<string, string> the name of each client call, by its id */
    private array $clientCalls = [];

    /**
     * @param list<ClientToolDeclaration>                                       $clientTools
     * @param \Closure(string, string, array<string, mixed>, ?ToolResult): void $onToolStep   the call, then its result
     * @param \Closure(string, string, \stdClass): void                         $onClientCall
     */
    public function __construct(
        private readonly Toolbox $toolbox,
        private readonly Conversation $conversation,
        private readonly StopSignal $stop,
        private readonly RequestStack $requestStack,
        private readonly string $requestLocale,
        private readonly array $clientTools,
        private readonly \Closure $onToolStep,
        private readonly \Closure $onClientCall,
    ) {
    }

    /** @return list<array{name: string, description: string, input_schema: array<array-key, mixed>}> */
    public function definitions(): array
    {
        return [
            ...array_map(static fn (ToolInterface $tool): array => ['name' => $tool->name(), 'description' => $tool->description(), 'input_schema' => JsonSchemaShape::ofSchema($tool->inputSchema())], $this->toolbox->tools()),
            ...array_map(static fn (ClientToolDeclaration $tool): array => ['name' => (string) $tool->name, 'description' => (string) $tool->description, 'input_schema' => JsonSchemaShape::ofSchema((array) $tool->inputSchema)], $this->clientTools),
        ];
    }

    /** @return array<string, string> */
    public function clientCalls(): array
    {
        return $this->clientCalls;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return ?string what the model reads, null for a call handed to the client
     */
    public function execute(string $id, string $name, array $input): ?string
    {
        if ($this->stop->requestedNow()) {
            throw new ChatStopped();
        }

        $clientTool = $this->clientTool($name);
        if (null !== $clientTool) {
            $this->clientCalls[$id] = $name;
            ($this->onClientCall)($id, $name, JsonSchemaShape::ofInput($input, (array) $clientTool->inputSchema));

            return null;
        }

        ($this->onToolStep)($id, $name, $input, null);
        $result = $this->call($name, $input);
        ($this->onToolStep)($id, $name, $input, $result);

        return $result->text;
    }

    /**
     * A worker has no request: the person's own stands in for it, so each read is answered in their language.
     *
     * @param array<string, mixed> $input
     */
    private function call(string $name, array $input): ToolResult
    {
        $request = Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => $this->requestLocale]);
        $request->setLocale($this->requestLocale);
        $this->requestStack->push($request);
        try {
            return $this->toolbox->call($name, $input, $this->conversation);
        } finally {
            $this->requestStack->pop();
        }
    }

    private function clientTool(string $name): ?ClientToolDeclaration
    {
        foreach ($this->clientTools as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        return null;
    }
}
