<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Tool\ToolResult;

final readonly class ToolRead
{
    private function __construct(
        public string $tool,
        public string $resource,
        public string $url,
    ) {
    }

    public static function of(string $tool, ToolResult $result): ?self
    {
        $read = $result->meta[ToolResult::READ_META] ?? null;
        if ($result->isError || !\is_array($read) || !\is_string($read['url'] ?? null) || !\is_string($read['resource'] ?? null)) {
            return null;
        }

        return new self($tool, $read['resource'], $read['url']);
    }
}
