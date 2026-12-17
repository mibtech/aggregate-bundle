<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Doctrine\WriteProposalSchemaListener;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Psr\Clock\ClockInterface;

/**
 * Proposals live in their own table, written through DBAL only: a refused write closes the entity
 * manager, and the outcome must still be stored; and no flush ever carries a dry run's changes.
 */
final readonly class WriteProposalStore
{
    private const string TABLE = WriteProposalSchemaListener::TABLE;

    private const array TYPES = [
        'payload' => Types::JSON,
        'outcome' => Types::JSON,
        'created_at' => Types::DATETIME_IMMUTABLE,
        'expires_at' => Types::DATETIME_IMMUTABLE,
    ];

    private Connection $connection;

    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private int $ttl,
    ) {
        $this->connection = $em->getConnection();
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    /**
     * Bound to the conversation and to its owner, read from the conversation itself.
     *
     * @param array<string, mixed> $payload
     */
    public function create(int $conversationId, string $operation, ?string $target, array $payload, ?string $fingerprint): WriteProposal
    {
        $now = $this->clock->now();
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE expires_at < ? AND status = ?', [$now, WriteProposalStatus::Pending->value], [Types::DATETIME_IMMUTABLE]);

        $reference = 'prp_'.bin2hex(random_bytes(8));
        $this->connection->insert(self::TABLE, [
            'reference' => $reference,
            'user_id' => $this->ownerOf($conversationId),
            'conversation_id' => $conversationId,
            'operation' => $operation,
            'target' => $target,
            'payload' => $payload,
            'fingerprint' => $fingerprint,
            'status' => WriteProposalStatus::Pending->value,
            'created_at' => $now,
            'expires_at' => $now->modify(\sprintf('+%d seconds', $this->ttl)),
        ], self::TYPES);

        return $this->find($reference) ?? throw new \LogicException('A proposal just written could not be read back.');
    }

    public function find(string $reference): ?WriteProposal
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE reference = ?', [$reference]);

        return false === $row ? null : $this->hydrate($row);
    }

    /** @param list<string> $references */
    public function expire(array $references): void
    {
        if ([] !== $references) {
            $this->connection->executeStatement(
                'UPDATE '.self::TABLE.' SET expires_at = ? WHERE reference IN (?) AND status = ?',
                [$this->clock->now(), $references, WriteProposalStatus::Pending->value],
                [Types::DATETIME_IMMUTABLE, ArrayParameterType::STRING],
            );
        }
    }

    /** True for exactly one caller: the conditional update is the claim. */
    public function claim(WriteProposal $proposal): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE '.self::TABLE.' SET status = ? WHERE id = ? AND status = ?',
            [WriteProposalStatus::Applying->value, $proposal->id, WriteProposalStatus::Pending->value],
        );
    }

    /** @param array<string, mixed> $outcome */
    public function conclude(WriteProposal $proposal, WriteProposalStatus $status, array $outcome): void
    {
        $this->connection->update(self::TABLE, ['status' => $status->value, 'outcome' => $outcome], ['id' => $proposal->id], self::TYPES);
    }

    private function ownerOf(int $conversationId): int|string
    {
        $metadata = $this->em->getClassMetadata(Conversation::class);
        $owner = $this->connection->fetchOne(\sprintf(
            'SELECT %s FROM %s WHERE %s = ?',
            $metadata->getSingleAssociationJoinColumnName('user'),
            $metadata->getTableName(),
            $metadata->getSingleIdentifierColumnName(),
        ), [$conversationId]);

        return \is_int($owner) || \is_string($owner) ? $owner : throw new \LogicException(\sprintf('No conversation %d to bind a proposal to.', $conversationId));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): WriteProposal
    {
        $platform = $this->connection->getDatabasePlatform();
        $read = static fn (string $column): mixed => Type::getType(self::TYPES[$column])->convertToPHPValue($row[$column], $platform);
        $payload = $read('payload');
        $outcome = $read('outcome');
        $createdAt = $read('created_at');
        $expiresAt = $read('expires_at');
        \assert(\is_array($payload) && (null === $outcome || \is_array($outcome)) && $createdAt instanceof \DateTimeImmutable && $expiresAt instanceof \DateTimeImmutable);

        return new WriteProposal(
            id: (int) $row['id'],
            reference: (string) $row['reference'],
            conversationId: (int) $row['conversation_id'],
            operation: (string) $row['operation'],
            target: null === $row['target'] ? null : (string) $row['target'],
            payload: $payload,
            fingerprint: null === $row['fingerprint'] ? null : (string) $row['fingerprint'],
            status: WriteProposalStatus::from((string) $row['status']),
            outcome: $outcome,
            createdAt: $createdAt,
            expiresAt: $expiresAt,
        );
    }
}
