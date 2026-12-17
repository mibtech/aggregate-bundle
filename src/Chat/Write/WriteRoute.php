<?php

namespace Mibtech\FoundryBundle\Chat\Write;

final readonly class WriteRoute
{
    /** @param array<string, mixed> $body */
    public function __construct(
        public string $method,
        public string $path,
        public array $body,
        public ?string $target,
    ) {
    }
}
