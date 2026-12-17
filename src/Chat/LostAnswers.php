<?php

namespace Mibtech\FoundryBundle\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageRole;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LostAnswers
{
    public function __construct(
        private ConversationMessageRepository $messages,
        private ConversationRepository $conversations,
        private AnswerEvents $events,
        private ConversationMessageEventRepository $sent,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function reap(): int
    {
        $reaped = 0;
        foreach ($this->messages->lost($this->events->staleBefore()) as $answer) {
            $this->em->wrapInTransaction(function () use ($answer, &$reaped): void {
                $conversation = $answer->getConversation();
                $this->conversations->lockForAnswer($conversation);
                if ($this->isLost($conversation)) {
                    $this->declare($conversation);
                    ++$reaped;
                }
            });
        }

        return $reaped;
    }

    public function abandon(int $answerId): void
    {
        $this->em->wrapInTransaction(function () use ($answerId): void {
            $answer = $this->em->find(ConversationMessage::class, $answerId);
            if (null === $answer) {
                return;
            }
            $conversation = $answer->getConversation();
            $this->conversations->lockForAnswer($conversation);
            $this->em->refresh($answer);
            if ($conversation->getActiveAnswer() === $answer && null === $answer->getStatus() && !$answer->isStarted()) {
                $this->declare($conversation);
            }
        });
    }

    public function isLost(Conversation $conversation): bool
    {
        $answer = $conversation->getActiveAnswer();
        if (null === $answer) {
            return false;
        }
        $this->em->refresh($answer);

        return $answer->isLost($this->events->staleBefore());
    }

    /**
     * The caller holds the conversation's lock and flushes.
     */
    public function declare(Conversation $conversation): void
    {
        $answer = $conversation->getActiveAnswer() ?? throw new \LogicException('No answer to declare lost.');
        $locale = self::localeOf($conversation);
        $streamed = UiMessageStream::replayed($answer->getPartsAsSent(), array_column($this->sent->after((int) $answer->getId(), 0), 'data'));
        $notFinished = $this->translator->trans('tool_not_finished', [], 'chat', $locale);
        $stream = new UiMessageStream($this->events->writerFor((int) $answer->getId()), $streamed->parts());
        $stream->endOpenCalls($notFinished);
        $answer->lose(AnswerFailure::WORKER_LOST, $stream->parts(), $notFinished, $this->clock->now());
        $conversation->endAnswer($answer);
        $conversation->touch($this->clock->now());

        $outcome = new AnswerOutcome();
        $outcome->fail(AnswerFailure::WORKER_LOST);
        $stream->error($this->translator->trans(AnswerFailure::messageKey(AnswerFailure::WORKER_LOST), [], 'chat', $locale));
        $stream->finish($outcome->ending());
        $this->logger->warning('Chat answer {answer} was lost with its worker', ['answer' => $answer->getId()]);
    }

    private static function localeOf(Conversation $conversation): ?string
    {
        $questions = array_filter($conversation->getThread(), static fn (ConversationMessage $message): bool => ConversationMessageRole::User === $message->getRole());

        return [] === $questions ? null : end($questions)->getLocale();
    }
}
