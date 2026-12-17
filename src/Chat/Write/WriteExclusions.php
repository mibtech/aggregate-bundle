<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Mibtech\FoundryBundle\Chat\Extension\WriteExclusionProviderInterface;

/** The writes the project excludes from the chat, one reason each. */
final class WriteExclusions
{
    /** @var array<string, string>|null */
    private ?array $reasons = null;

    /** @param iterable<WriteExclusionProviderInterface> $providers */
    public function __construct(
        private readonly iterable $providers,
    ) {
    }

    public function reasonFor(WriteOperation $operation): ?string
    {
        if (null === $this->reasons) {
            $this->reasons = [];
            foreach ($this->providers as $provider) {
                $this->reasons = $provider->exclusions() + $this->reasons;
            }
        }

        return $this->reasons[$operation->name] ?? null;
    }
}
