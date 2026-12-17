<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

/** A tool the chat's model calls, run in process as the person. */
interface ToolInterface
{
    public const string TAG = 'mibtech_foundry.chat.tool';

    public function name(): string;

    public function description(): string;

    /** @return array{type: 'object', properties: array<string, array<string, mixed>>, required?: list<string>, additionalProperties: false} */
    public function inputSchema(): array;

    /** @param array<string, mixed> $arguments */
    public function call(array $arguments): ToolResult;
}
