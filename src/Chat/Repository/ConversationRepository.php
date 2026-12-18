<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;

/**
 * @extends ServiceEntityRepository<Conversation>
 */
class ConversationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Conversation::class);
    }

    public function lockForAnswer(Conversation $conversation): void
    {
        if (null !== $conversation->getId()) {
            $this->getEntityManager()->refresh($conversation, LockMode::PESSIMISTIC_WRITE);
        }
    }

    public function rememberContainer(Conversation $conversation, ?string $id, ?\DateTimeImmutable $expiresAt): void
    {
        $conversation->useContainer($id, $expiresAt);
        $this->createQueryBuilder('conversation')
            ->update()
            ->set('conversation.containerId', ':id')
            ->set('conversation.containerExpiresAt', ':expiresAt')
            ->where('conversation.id = :conversation')
            ->setParameter('id', $id)
            ->setParameter('expiresAt', $expiresAt, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('conversation', $conversation->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<int> $kept conversations not erased this time
     */
    public function purge(\DateTimeImmutable $deletedBefore, \DateTimeImmutable $untouchedBefore, array $kept = []): int
    {
        $query = $this->createQueryBuilder('conversation')
            ->delete()
            ->where('conversation.deletedAt < :deletedBefore OR conversation.updatedAt < :untouchedBefore')
            ->setParameter('deletedBefore', $deletedBefore)
            ->setParameter('untouchedBefore', $untouchedBefore);
        if ([] !== $kept) {
            $query->andWhere('conversation.id NOT IN (:kept)')->setParameter('kept', $kept);
        }

        return (int) $query->getQuery()->execute();
    }
}
