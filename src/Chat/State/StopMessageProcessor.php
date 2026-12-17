<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\AnswerEvents;
use Mibtech\FoundryBundle\Chat\AnswerOutcome;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\UiMessageStream;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements ProcessorInterface<ConversationMessage, ConversationMessage>
 */
final readonly class StopMessageProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private ConversationRepository $conversations,
        private AnswerEvents $events,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ConversationMessage
    {
        $message = ReadData::of($context, ConversationMessage::class);
        $request = $context['request'] ?? null;
        $locale = $request instanceof Request ? $request->getLocale() : null;
        $this->em->wrapInTransaction(function () use ($message, $locale): void {
            $conversation = $message->getConversation();
            $this->conversations->lockForAnswer($conversation);
            $this->em->refresh($message);
            $notRun = $this->translator->trans('client_tool_not_run', [], 'chat', $locale);
            $message->abandonClientCalls($notRun);
            $message->requestStop($this->clock->now());
            if ($conversation->getActiveAnswer() === $message && !$message->isStarted()) {
                $this->endQueued($message, $notRun);
            }
        });

        return $message;
    }

    private function endQueued(ConversationMessage $answer, string $notRun): void
    {
        $answer->finish(ConversationMessageStatus::Interrupted, null, ConversationMessage::withPendingCallsNotRun($answer->getPartsAsSent(), $notRun), $answer->getTurnRecord() ?? [], new TokenSpend(), $answer->getReads());
        $answer->getConversation()->endAnswer($answer);

        $outcome = new AnswerOutcome();
        $outcome->interrupt();
        $stream = new UiMessageStream($this->events->writerFor((int) $answer->getId()));
        $stream->abort();
        $stream->finish($outcome->ending());
    }
}
