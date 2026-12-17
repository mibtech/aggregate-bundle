<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Psr\Clock\ClockInterface;

final readonly class ConversationLock
{
    public function __construct(
        private LostAnswers $lostAnswers,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The caller holds the conversation's row lock.
     *
     * @throws ConversationBusy
     */
    public function claim(Conversation $conversation, ConversationMessage $answer): void
    {
        $this->releaseLost($conversation);
        $conversation->startAnswer($answer, $this->clock->now());
    }

    /**
     * The caller holds the conversation's row lock.
     *
     * @throws ConversationBusy
     */
    public function assertIdle(Conversation $conversation): void
    {
        $this->releaseLost($conversation);
        $running = $conversation->getActiveAnswer();
        if (null !== $running) {
            throw new ConversationBusy((int) $running->getId());
        }
    }

    private function releaseLost(Conversation $conversation): void
    {
        if ($this->lostAnswers->isLost($conversation)) {
            $this->lostAnswers->declare($conversation);
        }
    }
}
