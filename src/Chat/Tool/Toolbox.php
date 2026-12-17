<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** The tools the chat offers its model, and the one way to call them. */
final readonly class Toolbox
{
    /** @var array<string, ToolInterface> */
    private array $tools;

    /** @param iterable<ToolInterface> $tools */
    public function __construct(
        iterable $tools,
        private TokenStorageInterface $tokenStorage,
        private ChatIdentityInterface $chatIdentity,
        private ToolError $error,
        private LoggerInterface $logger,
    ) {
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name()] = $tool;
        }
        $this->tools = $byName;
    }

    /** @return list<ToolInterface> */
    public function tools(): array
    {
        return array_values($this->tools);
    }

    /**
     * A refusal or a failure is a result the model reads and corrects from, never an exception.
     *
     * @param array<string, mixed> $arguments
     */
    public function call(string $name, array $arguments, Conversation $conversation): ToolResult
    {
        $tool = $this->tools[$name] ?? null;
        if (null === $tool) {
            return $this->error->unknownTool($name, array_keys($this->tools));
        }
        $accepted = array_keys($tool->inputSchema()['properties']);
        $unknown = array_values(array_diff(array_map(strval(...), array_keys($arguments)), $accepted));
        if ([] !== $unknown) {
            return $this->error->unknownArgument($name, $unknown, $accepted);
        }
        // A person reads the real values, which must never reach the model.
        $token = $this->tokenStorage->getToken();
        if (null === $token?->getUser() || !$this->chatIdentity->isChat($token)) {
            return $this->error->denied();
        }

        try {
            return $tool->call($arguments, $conversation);
        } catch (\Throwable $e) {
            $this->logger->error('Chat tool "{tool}" failed: {message}', ['tool' => $name, 'message' => $e->getMessage(), 'exception' => $e]);

            return $this->error->internal();
        }
    }
}
