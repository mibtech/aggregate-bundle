<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<ConversationMessage>
 */
class ConversationMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversationMessage::class);
    }

    public function sentBy(UserInterface $user, string $clientReference): ?ConversationMessage
    {
        return $this->createQueryBuilder('message')
            ->join('message.conversation', 'conversation')
            ->where('conversation.user = :user')
            ->andWhere('message.clientReference = :clientReference')
            ->setParameter('user', $user)
            ->setParameter('clientReference', $clientReference)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return array{status: ?string, started: bool}|null */
    public function stateOf(int $answerId): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative('SELECT status, started_at FROM conversation_message WHERE id = ?', [$answerId]);

        return false === $row ? null : ['status' => null === $row['status'] ? null : (string) $row['status'], 'started' => null !== $row['started_at']];
    }

    public function takeForWorker(int $answerId, \DateTimeImmutable $now): bool
    {
        $at = $now->format('Y-m-d H:i:sP');

        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE conversation_message SET started_at = ?, heartbeat_at = ? WHERE id = ? AND started_at IS NULL AND status IS NULL',
            [$at, $at, $answerId],
        );
    }

    public function beat(int $answerId, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->update('conversation_message', ['heartbeat_at' => $now->format('Y-m-d H:i:sP')], ['id' => $answerId]);
    }

    /** @return list<ConversationMessage> */
    public function lost(\DateTimeImmutable $staleBefore): array
    {
        return $this->createQueryBuilder('answer')
            ->where('answer.status IS NULL')
            ->andWhere('answer.heartbeatAt < :staleBefore')
            ->setParameter('staleBefore', $staleBefore)
            ->getQuery()
            ->getResult();
    }
}
