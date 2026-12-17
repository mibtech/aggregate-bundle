<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult as ChatToolResult;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The bundle's tools and the client's, for one answer. A client tool is never run here: its call
 * is handed to the client, and the answer waits for its output.
 */
final class ChatToolbox implements ToolboxInterface
{
    /** @var list<Tool>|null */
    private ?array $tools = null;

    /** @var list<ToolCall> */
    private array $clientCalls = [];

    /**
     * @param list<ClientToolDeclaration>                         $clientTools
     * @param \Closure(ToolCall, ToolStep, ?ChatToolResult): void $onToolStep
     * @param \Closure(ToolCall, \stdClass): void                 $onClientCall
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

    public function getTools(): array
    {
        return $this->tools ??= [
            ...array_map(self::toAgentTool(...), $this->toolbox->tools()),
            ...array_map(self::toClientTool(...), $this->clientTools),
        ];
    }

    /** @return list<ToolCall> */
    public function clientCalls(): array
    {
        return $this->clientCalls;
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        if ($this->stop->requestedNow()) {
            throw new ChatStopped();
        }

        $clientTool = $this->clientTool($toolCall->getName());
        if (null !== $clientTool) {
            $this->clientCalls[] = $toolCall;
            ($this->onClientCall)($toolCall, JsonSchemaShape::ofInput($toolCall->getArguments(), (array) $clientTool->inputSchema));

            return new ToolResult($toolCall, '');
        }

        ($this->onToolStep)($toolCall, ToolStep::Running, null);
        $result = $this->call($toolCall);
        ($this->onToolStep)($toolCall, $result->isError ? ToolStep::Failed : ToolStep::Done, $result);

        return new ToolResult($toolCall, $result->text);
    }

    /** A worker has no request: the person's own stands in for it, so each read is answered in their language. */
    private function call(ToolCall $toolCall): ChatToolResult
    {
        $request = Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => $this->requestLocale]);
        $request->setLocale($this->requestLocale);
        $this->requestStack->push($request);
        try {
            return $this->toolbox->call($toolCall->getName(), $toolCall->getArguments(), $this->conversation);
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

    private static function toAgentTool(ToolInterface $tool): Tool
    {
        /** @var array{type: 'object', properties: array<string, array{type: string, description: string}>, required: list<string>, additionalProperties: false} $inputSchema */
        $inputSchema = $tool->inputSchema();

        return new Tool(new ExecutionReference(self::class, 'execute'), $tool->name(), $tool->description(), $inputSchema);
    }

    private static function toClientTool(ClientToolDeclaration $tool): Tool
    {
        /** @var array{type: 'object', properties: array<string, array{type: string, description: string}>, required: list<string>, additionalProperties: false} $inputSchema */
        $inputSchema = JsonSchemaShape::ofSchema((array) $tool->inputSchema);

        return new Tool(new ExecutionReference(self::class, 'execute'), (string) $tool->name, (string) $tool->description, $inputSchema);
    }
}
