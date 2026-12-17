<?php

namespace Mibtech\FoundryBundle\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Psr\Clock\ClockInterface;

final class StopSignal
{
    private const string CHECK_INTERVAL = '+1 second';

    private ?\DateTimeImmutable $nextCheck = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly ?ConversationMessage $answer = null,
    ) {
    }

    public function forAnswer(ConversationMessage $answer): self
    {
        return new self($this->em, $this->clock, $answer);
    }

    public function requested(): bool
    {
        $now = $this->clock->now();
        if (null !== $this->nextCheck && $now < $this->nextCheck) {
            return false;
        }
        $this->nextCheck = $now->modify(self::CHECK_INTERVAL);

        return $this->requestedNow();
    }

    public function requestedNow(): bool
    {
        $answer = $this->answer ?? throw new \LogicException('A stop signal watches one answer: call forAnswer() first.');

        return null !== $this->em->createQuery('SELECT m.stopRequestedAt FROM '.ConversationMessage::class.' m WHERE m.id = :id')
            ->setParameter('id', $answer->getId())
            ->getSingleScalarResult();
    }
}
