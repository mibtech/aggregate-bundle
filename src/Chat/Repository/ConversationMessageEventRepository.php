<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessageEvent;

/**
 * Written and read through DBAL: the worker appends while the unit of work holds the answer, and
 * a tail reads rows another process committed.
 *
 * @extends ServiceEntityRepository<ConversationMessageEvent>
 */
class ConversationMessageEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversationMessageEvent::class);
    }

    public function append(int $messageId, string $data, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->insert('conversation_message_event', [
            'message_id' => $messageId,
            'data' => $data,
            'created_at' => $now->format('Y-m-d H:i:sP'),
        ]);
    }

    /** @return list<array{id: int, data: string}> */
    public function after(int $messageId, int $afterId): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, data FROM conversation_message_event WHERE message_id = ? AND id > ? ORDER BY id',
            [$messageId, $afterId],
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'data' => (string) $row['data']], $rows);
    }

    public function clear(int $messageId): void
    {
        $this->getEntityManager()->getConnection()->delete('conversation_message_event', ['message_id' => $messageId]);
    }

    public function purge(\DateTimeImmutable $before): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM conversation_message_event WHERE created_at < ?',
            [$before->format('Y-m-d H:i:sP')],
        );
    }
}
