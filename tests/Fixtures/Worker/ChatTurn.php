<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Worker;

final readonly class ChatTurn
{
    /** @param list<array{string, array<string, mixed>}> $calls tool name and arguments */
    public function __construct(
        public ?string $user,
        public array $calls,
    ) {
    }
}
