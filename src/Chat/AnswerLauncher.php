<?php

namespace Mibtech\FoundryBundle\Chat;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class AnswerLauncher
{
    public function __construct(
        private AnswerTail $tail,
        private ChatSpend $spend,
        private ConversationMessageEventRepository $events,
        private MessageBusInterface $bus,
        private EntityManagerInterface $em,
        private IriConverterInterface $iris,
        private TokenStorageInterface $tokenStorage,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param \Closure(): AnswerToWrite $prepare runs in the transaction that queues the answer
     */
    public function launch(?Request $request, \Closure $prepare): Response
    {
        $requestLocale = $request?->getLocale() ?? $this->translator->getLocale();
        $person = $this->tokenStorage->getToken()?->getUser() ?? throw new \LogicException('Only a person signed in launches an answer.');
        $this->spend->start($person);
        $spent = $this->spend->exhausted();
        if (null !== $spent) {
            return $this->refuse(Response::HTTP_TOO_MANY_REQUESTS, $spent->errorCode, AnswerFailure::messageKey($spent->errorCode), $requestLocale);
        }

        $this->em->beginTransaction();
        try {
            $write = $prepare();
            $this->em->flush();
            $this->startStream($write);
            $this->bus->dispatch(new WriteAnswer((int) $write->answer->getId(), $write->locale, $requestLocale, $write->clientTools, $write->toolOutputs));
            $this->em->commit();
        } catch (ConversationBusy $busy) {
            $this->discard();

            return $this->refuse(Response::HTTP_CONFLICT, 'chat.message_in_progress', 'message_in_progress', $requestLocale, ['message' => $this->iriOfMessage($busy->answeringMessageId)]);
        } catch (NotRegenerable) {
            $this->discard();

            return $this->refuse(Response::HTTP_CONFLICT, 'chat.not_regenerable', 'not_regenerable', $requestLocale);
        } catch (NoPendingToolCall) {
            $this->discard();

            return $this->refuse(Response::HTTP_CONFLICT, 'chat.no_pending_tool_call', 'no_pending_tool_call', $requestLocale);
        } catch (ToolOutputsMismatch) {
            $this->discard();

            return $this->refuse(Response::HTTP_UNPROCESSABLE_ENTITY, 'chat.tool_outputs_mismatch', 'tool_outputs_mismatch', $requestLocale);
        }

        return $this->tail->response((int) $write->answer->getId());
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function refuse(int $status, string $code, string $messageKey, string $locale, array $extra = []): Response
    {
        return ChatRefusal::response($status, $code, $this->translator->trans($messageKey, [], 'chat', $locale), $extra);
    }

    public function iriOfMessage(int $id): string
    {
        return (string) $this->iris->getIriFromResource(ConversationMessage::class, context: ['uri_variables' => ['id' => $id]]);
    }

    private function startStream(AnswerToWrite $write): void
    {
        $answer = $write->answer;
        $this->events->clear((int) $answer->getId());
        $this->events->append((int) $answer->getId(), UiMessageStream::start((string) $answer->getId(), array_filter([
            'conversation' => $this->iris->getIriFromResource($answer->getConversation()),
            'message' => $this->iris->getIriFromResource($answer),
            'userMessage' => null === $write->question ? null : $this->iris->getIriFromResource($write->question),
            'replaces' => null === $write->replaces ? null : $this->iris->getIriFromResource($write->replaces),
        ])), $this->clock->now());
    }

    private function discard(): void
    {
        $this->em->rollback();
        $this->em->clear();
    }
}
