<?php

namespace Mibtech\FoundryBundle\Chat\Write;

final readonly class WriteProposal
{
    /**
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $outcome
     */
    public function __construct(
        public int $id,
        public string $reference,
        public int $conversationId,
        public string $operation,
        public ?string $target,
        public array $payload,
        public ?string $fingerprint,
        public WriteProposalStatus $status,
        public ?array $outcome,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpiredAt(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }
}
