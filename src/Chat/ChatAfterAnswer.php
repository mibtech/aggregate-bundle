<?php

namespace Mibtech\FoundryBundle\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Psr\Log\LoggerInterface;

final readonly class ChatAfterAnswer
{
    public function __construct(
        private ConversationTitler $titler,
        private ContextTrimmer $trimmer,
        private ChatSpend $spend,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    public function run(ConversationMessage $answer): void
    {
        if ($answer->awaitsClient()) {
            return;
        }
        $conversation = $answer->getConversation();

        foreach ([$this->titler->title(...), $this->trimmer->trim(...)] as $step) {
            $this->spend->start($conversation->getUser());
            try {
                $step($conversation);
            } catch (\Throwable $failure) {
                $this->logFailure($conversation, $failure);
            }

            try {
                $answer->charge($this->spend->total());
                $this->em->flush();
            } catch (\Throwable $failure) {
                $this->logFailure($conversation, $failure);

                return;
            }
        }
    }

    private function logFailure(Conversation $conversation, \Throwable $failure): void
    {
        $this->logger->warning('Chat after-answer step failed for conversation {conversation}: {error}', ['conversation' => $conversation->getId(), 'error' => $failure->getMessage(), 'exception' => $failure]);
    }
}
