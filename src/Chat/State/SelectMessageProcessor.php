<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\AnswerLauncher;
use Mibtech\FoundryBundle\Chat\ConversationBusy;
use Mibtech\FoundryBundle\Chat\ConversationLock;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\ShownThread;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements ProcessorInterface<ConversationMessage, Conversation|Response>
 */
final readonly class SelectMessageProcessor implements ProcessorInterface
{
    public function __construct(
        private AnswerLauncher $launcher,
        private ConversationLock $lock,
        private ShownThread $thread,
        private ConversationRepository $conversations,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Conversation|Response
    {
        $message = ReadData::of($context, ConversationMessage::class);
        $request = $context['request'] ?? null;
        $locale = $request instanceof Request ? $request->getLocale() : $this->translator->getLocale();
        $conversation = $message->getConversation();

        try {
            $this->em->wrapInTransaction(function () use ($conversation, $message, $locale): void {
                $this->conversations->lockForAnswer($conversation);
                $this->lock->assertIdle($conversation);
                if (!\in_array($message, $conversation->getThread(), true)) {
                    $this->thread->show($conversation, $conversation->newestLeafUnder($message), $locale);
                }
            });
        } catch (ConversationBusy $busy) {
            $this->em->clear();

            return $this->launcher->refuse(Response::HTTP_CONFLICT, 'chat.message_in_progress', 'message_in_progress', $locale, ['message' => $this->launcher->iriOfMessage($busy->answeringMessageId)]);
        }

        return $conversation;
    }
}
