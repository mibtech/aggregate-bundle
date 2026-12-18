<?php

namespace Mibtech\FoundryBundle\Chat\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\AnswerLauncher;
use Mibtech\FoundryBundle\Chat\AnswerToWrite;
use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\ContextBuilder;
use Mibtech\FoundryBundle\Chat\ConversationBusy;
use Mibtech\FoundryBundle\Chat\ConversationLock;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Dto\ConversationMessageInput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\NoPendingToolCall;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\ToolOutputsMismatch;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @implements ProcessorInterface<ConversationMessageInput, Response>
 */
final readonly class SendMessageProcessor implements ProcessorInterface
{
    public function __construct(
        private AnswerLauncher $launcher,
        private ContextBuilder $contextBuilder,
        private ChatFiles $files,
        private ChatProposals $proposals,
        private ConversationLock $lock,
        private ConversationRepository $conversations,
        private ConversationMessageRepository $messages,
        private EntityManagerInterface $em,
        private TokenStorageInterface $tokenStorage,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $request = $context['request'] ?? null;
        $request = $request instanceof Request ? $request : null;

        return $this->launcher->launch($request, function () use ($data, $request): AnswerToWrite {
            $user = $this->tokenStorage->getToken()?->getUser();
            \assert($user instanceof UserInterface);
            \assert(null !== $data->context);
            $messageContext = $data->context->toArray();
            $locale = $messageContext['locale'];
            if ([] !== $data->toolOutputs) {
                return new AnswerToWrite(null, $this->resume($data, $request), $locale, $data->clientTools, $data->toolOutputs);
            }
            [$question, $answer] = $this->ask($user, $data, $messageContext, $locale);

            return new AnswerToWrite($question, $answer, $locale, $data->clientTools);
        });
    }

    /**
     * @param array{locale: string, timezone: string, query?: ?string} $messageContext
     *
     * @return array{ConversationMessage, ConversationMessage}
     *
     * @throws ConversationBusy
     */
    private function ask(UserInterface $user, ConversationMessageInput $data, array $messageContext, string $locale): array
    {
        $now = $this->clock->now();
        $conversation = $data->conversation ?? new Conversation($user, $now);
        $this->conversations->lockForAnswer($conversation);
        $earlier = $this->messages->sentBy($user, (string) $data->clientReference);
        if (null !== $earlier) {
            throw new ConversationBusy((int) $earlier->getId());
        }

        $conversation->getAwaitingAnswer()?->abandonClientCalls($this->translator->trans('client_tool_not_run', [], 'chat', $locale));
        $outcomes = $this->proposals->outcomesOf($conversation);
        $text = trim((string) $data->text);
        $files = $this->files->attach($conversation, ...$data->files);
        $question = ConversationMessage::fromPerson($conversation, $text, (string) $data->clientReference, $messageContext, $now, array_map($this->files->part(...), $files));
        $question->sentToModelAs($this->contextBuilder->modelText($text, $messageContext, $outcomes));
        $answer = ConversationMessage::answerTo($conversation, $now);
        $this->lock->claim($conversation, $answer);

        $this->em->persist($conversation);
        $this->em->persist($question);
        $this->em->persist($answer);
        foreach ($files as $file) {
            $this->em->persist($file);
        }

        return [$question, $answer];
    }

    /**
     * @throws NoPendingToolCall
     * @throws ToolOutputsMismatch
     * @throws ConversationBusy
     */
    private function resume(ConversationMessageInput $data, ?Request $request): ConversationMessage
    {
        $conversation = $data->conversation;
        \assert($conversation instanceof Conversation);
        $this->conversations->lockForAnswer($conversation);
        $answer = $conversation->getAwaitingAnswer() ?? throw new NoPendingToolCall();

        $answered = array_map(static fn (ClientToolOutput $output): string => (string) $output->toolCallId, $data->toolOutputs);
        $pending = $answer->pendingToolCallIds();
        sort($answered);
        sort($pending);
        if ($answered !== $pending) {
            throw new ToolOutputsMismatch();
        }

        $answer->resume();
        $this->lock->claim($conversation, $answer);
        self::keepObjectsOf($data->toolOutputs, $request);

        return $answer;
    }

    /**
     * The body was decoded to arrays, so an output's empty object came back as an empty list; the
     * outputs are read again from the request as sent.
     *
     * @param list<ClientToolOutput> $outputs
     */
    private static function keepObjectsOf(array $outputs, ?Request $request): void
    {
        $sent = null === $request ? null : json_decode((string) $request->getContent(), false);
        $byCall = [];
        foreach (\is_object($sent) && \is_array($sent->toolOutputs ?? null) ? $sent->toolOutputs : [] as $output) {
            if (\is_object($output) && \is_string($output->toolCallId ?? null) && property_exists($output, 'output')) {
                $byCall[$output->toolCallId] = $output->output;
            }
        }

        foreach ($outputs as $output) {
            if (\array_key_exists((string) $output->toolCallId, $byCall)) {
                $output->output = $byCall[(string) $output->toolCallId];
            }
        }
    }
}
