<?php

namespace Mibtech\FoundryBundle\Chat\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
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

    public function purge(\DateTimeImmutable $deletedBefore, \DateTimeImmutable $untouchedBefore): int
    {
        return (int) $this->createQueryBuilder('conversation')
            ->delete()
            ->where('conversation.deletedAt < :deletedBefore')
            ->orWhere('conversation.updatedAt < :untouchedBefore')
            ->setParameter('deletedBefore', $deletedBefore)
            ->setParameter('untouchedBefore', $untouchedBefore)
            ->getQuery()
            ->execute();
    }
}
