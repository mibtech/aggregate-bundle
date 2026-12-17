<?php

namespace Mibtech\FoundryBundle\Chat\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\AnswerEvents;
use Mibtech\FoundryBundle\Chat\ChatAfterAnswer;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Chat\ChatTurn;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Psr\Clock\ClockInterface;

final readonly class WriteAnswerHandler
{
    public function __construct(
        private ChatStream $stream,
        private ChatIdentityInterface $identity,
        private AnswerEvents $events,
        private ChatAfterAnswer $afterAnswer,
        private ConversationMessageRepository $messages,
        private ChatSettings $settings,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(WriteAnswer $job): void
    {
        $answer = $this->em->find(ConversationMessage::class, $job->answerId);
        if (null === $answer || !$this->messages->takeForWorker($job->answerId, $this->clock->now())) {
            return;
        }
        $this->em->refresh($answer);

        if (null !== $this->settings->statementTimeoutMs) {
            $this->em->getConnection()->executeStatement(\sprintf('SET statement_timeout = %d', $this->settings->statementTimeoutMs));
        }
        $conversation = $answer->getConversation();
        $this->identity->actAsChat($conversation->getUser());

        $this->stream->run(new ChatTurn($conversation, $answer, $job->locale, $job->requestLocale, $job->clientTools, $job->toolOutputs), $this->events->writerFor($job->answerId));

        $this->afterAnswer->run($this->em->find(ConversationMessage::class, $job->answerId) ?? $answer);
    }
}
