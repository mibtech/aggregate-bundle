<?php

namespace Mibtech\FoundryBundle\Chat;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult as ChatToolResult;
use Psr\Log\LoggerInterface;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ChatStream
{
    public const int MAX_CONTINUATIONS = 3;

    /** The model's reasoning, as a readable summary: it thinks the same whatever the display. */
    public const array THINKING = ['type' => 'adaptive', 'display' => 'summarized'];

    public const string GO_ON = 'Your last reply was cut off at the output limit. Go on from exactly where it stopped, without repeating it; if you were writing a tool call, write it again, smaller.';

    public function __construct(
        private ChatAgentFactory $agents,
        private Toolbox $toolbox,
        private StopSignal $stopSignal,
        private ChatSpend $spend,
        private ContextBuilder $contextBuilder,
        private TurnRecord $turnRecord,
        private ConversationRepository $conversations,
        private EntityManagerInterface $em,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(ServerEvent): mixed $send
     */
    public function run(ChatTurn $turn, \Closure $send): AnswerOutcome
    {
        $stream = new UiMessageStream($send, $turn->answer->getPartsAsSent(), $turn->answer->getReads());
        foreach ($turn->toolOutputs as $output) {
            $stream->clientToolOutput($output);
        }

        $outcome = new AnswerOutcome();
        try {
            $this->answer($turn, $stream, $outcome);
        } catch (\Throwable $failure) {
            $this->logger->error('Chat answer {answer} failed: {error}', ['answer' => $turn->answer->getId(), 'error' => $failure->getMessage(), 'exception' => $failure]);
            $outcome->fail(AnswerFailure::codeOf($failure instanceof MaxOutputTokensException ? ($this->spend->exhausted() ?? $failure) : $failure));
        } finally {
            $this->close($turn, $stream, $outcome);
        }

        return $outcome;
    }

    private function answer(ChatTurn $turn, UiMessageStream $stream, AnswerOutcome $outcome): void
    {
        $stop = $this->stopSignal->forAnswer($turn->answer);
        $this->spend->start($turn->conversation->getUser());

        for ($attempt = 1;; ++$attempt) {
            try {
                $this->attempt($turn, $stream, $stop, $outcome);

                return;
            } catch (ChatStopped) {
                $outcome->interrupt();

                return;
            } catch (\Throwable $failure) {
                $retryAfter = AnswerFailure::retryAfterSeconds($failure);
                if (1 === $attempt && !$stream->hasKeptOutput() && null !== $retryAfter) {
                    $this->clock->sleep($retryAfter);

                    continue;
                }

                throw $failure;
            }
        }
    }

    private function attempt(ChatTurn $turn, UiMessageStream $stream, StopSignal $stop, AnswerOutcome $outcome): void
    {
        $prior = $this->priorOf($turn);
        $toolbox = new ChatToolbox(
            $this->toolbox,
            $turn->conversation,
            $stop,
            $this->requestStack,
            $turn->requestLocale,
            $turn->clientTools,
            function (ToolCall $call, ToolStep $step, ?ChatToolResult $result) use ($stream, $turn): void {
                $stream->toolActivity($call->getId(), $call->getName(), self::resourceOf($call), $this->toolLabel($call->getName(), $turn->locale), $step, null === $result ? null : ToolRead::of($call->getName(), $result));
                $card = $result?->meta[ChatToolResult::PROPOSAL_META] ?? null;
                if (\is_array($card)) {
                    $stream->proposal($card);
                }
            },
            static function (ToolCall $call, \stdClass $input) use ($stream): void {
                $stream->clientToolCall($call->getId(), $call->getName(), $input);
            },
        );
        $messages = $this->contextBuilder->build($turn->conversation, $turn->answer);
        foreach ($prior as $message) {
            $messages = $messages->with($message);
        }
        $sentBefore = $messages->getMessages();

        [$execution, $instructions] = $this->callContinuingCuts($toolbox, $messages, $stream, $stop);
        $result = $execution->getResult();
        $produced = self::producedSince($execution->getMessages()->getMessages(), [...$sentBefore, ...$instructions]);

        $clientCalls = $toolbox->clientCalls();
        if ([] !== $clientCalls) {
            array_pop($produced);
            $outcome->awaitClient(
                $this->turnRecord->record([...$prior, ...self::withoutResultsOf($clientCalls, $produced)]),
                array_map(static fn (ToolCall $call): string => $call->getName(), $clientCalls),
            );

            return;
        }

        $outcome->complete($this->turnRecord->record([...$prior, ...$produced]));
        if (self::isRefusal($result)) {
            $outcome->fail(AnswerFailure::REFUSED);
        }
    }

    /**
     * @return array{ExecutionInterface, list<MessageInterface>} the execution, and the instructions to go on, which belong to no turn
     */
    private function callContinuingCuts(ChatToolbox $toolbox, MessageBag $messages, UiMessageStream $stream, StopSignal $stop): array
    {
        $progress = new InMemoryMessageStore();
        $agent = $this->agents->chat($toolbox, $progress);
        $instructions = [];
        $givenBack = '';
        $stalled = false;
        for ($continuations = 0;; ++$continuations) {
            $before = [\count($messages), \strlen($stream->stepText())];
            try {
                $execution = $agent->call($messages, ['stream' => true, 'thinking' => self::THINKING]);
                $this->forward($execution, $stream, $stop);

                return [$execution, $instructions];
            } catch (MaxOutputTokensException $cut) {
                $messages = $progress->load($messages->getId());
                $advanced = $before !== [\count($messages), \strlen($stream->stepText())];
                if (($stalled && !$advanced) || self::MAX_CONTINUATIONS === $continuations) {
                    throw $cut;
                }
                $stalled = !$advanced;

                $stepText = $stream->stepText();
                $partial = str_starts_with($stepText, $givenBack) ? substr($stepText, \strlen($givenBack)) : $stepText;
                $givenBack = $stepText;
                if ('' !== trim($partial)) {
                    $messages = $messages->with(Message::ofAssistant($partial));
                }
                $messages = $messages->with($instructions[] = Message::ofUser(self::GO_ON));
                $stream->continueStep();
            }
        }
    }

    /**
     * @return list<MessageInterface>
     */
    private function priorOf(ChatTurn $turn): array
    {
        if (!$turn->resumes()) {
            return [];
        }

        $calls = [];
        foreach ($turn->answer->pendingToolCalls() as $pending) {
            $calls[$pending['toolCallId']] = new ToolCall($pending['toolCallId'], $pending['toolName'], $pending['input']);
        }

        return [...$this->turnRecord->messages($turn->answer->getTurnRecord() ?? []), ...array_map(
            static fn (ClientToolOutput $output): ToolCallMessage => Message::ofToolCall(
                $calls[(string) $output->toolCallId],
                (string) json_encode($output->failed() ? ['error' => $output->errorText] : ['output' => $output->output], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ),
            $turn->toolOutputs,
        )];
    }

    private function forward(ExecutionInterface $execution, UiMessageStream $stream, StopSignal $stop): void
    {
        $textInThisStep = false;
        foreach ($execution as $update) {
            $stream->alive();
            if ($update instanceof Progress && Progress::STAGE_MODEL_REQUEST === $update->getStage()) {
                $stream->startStep();
                $textInThisStep = false;
            }
            if ($update instanceof Progress && Progress::STAGE_DELTA === $update->getStage()) {
                $delta = $update->getPayload();
                if ($delta instanceof ThinkingDelta) {
                    $stream->reasoning($delta->getThinking());
                }
                if ($delta instanceof TextDelta) {
                    $stream->text($delta->getText());
                    $textInThisStep = true;
                }
                if ($delta instanceof ToolCallStart) {
                    $stream->endOpenPart();
                }
            }

            if ($stop->requested()) {
                $execution->cancel();
                throw new ChatStopped();
            }
        }

        if (!$textInThisStep) {
            $stream->text(self::textOf($execution->getResult()));
        }
    }

    private function close(ChatTurn $turn, UiMessageStream $stream, AnswerOutcome $outcome): void
    {
        [$conversation, $answer] = $this->em->contains($turn->answer)
            ? [$turn->conversation, $turn->answer]
            : [$this->em->find(Conversation::class, $turn->conversation->getId()) ?? $turn->conversation, $this->em->find(ConversationMessage::class, $turn->answer->getId()) ?? $turn->answer];
        $usage = $this->spend->total();
        $stream->finishStep();
        if (ConversationMessageStatus::AwaitingClient !== $outcome->status()) {
            $stream->closeClientCalls($this->translator->trans('client_tool_not_run', [], 'chat', $turn->locale));
        }
        if (ConversationMessageStatus::Failed === $outcome->status()) {
            $stream->error($this->translator->trans(AnswerFailure::messageKey((string) $outcome->errorCode()), [], 'chat', $turn->locale));
        }
        if (ConversationMessageStatus::Interrupted === $outcome->status()) {
            $stream->abort();
        }
        $metadata = array_filter(['tokenUsage' => $usage->toArray(), 'reads' => $stream->reads()]);
        if ([] !== $metadata) {
            $stream->metadata($metadata);
        }

        $record = [] !== $outcome->record() ? $outcome->record() : ($answer->getTurnRecord() ?? []);
        $this->em->wrapInTransaction(function () use ($conversation, $answer, $stream, $outcome, $record, $usage): void {
            $this->conversations->lockForAnswer($conversation);
            $this->em->refresh($answer);
            $answer->finish($outcome->status(), $outcome->errorCode(), $stream->parts(), $record, $usage, $stream->reads());
            $conversation->endAnswer($answer);
            $conversation->touch($this->clock->now());
        });
        $outcome->settle($answer, $usage);

        $stream->finish($outcome->ending());
    }

    /**
     * @param list<MessageInterface> $messages
     * @param list<MessageInterface> $sentBefore
     *
     * @return list<MessageInterface>
     */
    private static function producedSince(array $messages, array $sentBefore): array
    {
        return array_values(array_filter($messages, static fn (MessageInterface $message): bool => !$message instanceof SystemMessage && !\in_array($message, $sentBefore, true)));
    }

    /**
     * @param list<ToolCall>         $calls
     * @param list<MessageInterface> $messages
     *
     * @return list<MessageInterface>
     */
    private static function withoutResultsOf(array $calls, array $messages): array
    {
        $ids = array_map(static fn (ToolCall $call): string => $call->getId(), $calls);

        return array_values(array_filter($messages, static fn (MessageInterface $message): bool => !$message instanceof ToolCallMessage || !\in_array($message->getToolCall()->getId(), $ids, true)));
    }

    private function toolLabel(string $tool, string $locale): string
    {
        $key = 'tool.'.$tool;
        $label = $this->translator->trans($key, [], 'chat', $locale);

        return $label === $key ? $this->translator->trans('tool.default', [], 'chat', $locale) : $label;
    }

    private static function resourceOf(ToolCall $call): ?string
    {
        $resource = $call->getArguments()['resource'] ?? null;

        return \is_string($resource) ? $resource : null;
    }

    private static function textOf(ResultInterface $result): string
    {
        return match (true) {
            $result instanceof TextResult => (string) $result->getContent(),
            $result instanceof MultiPartResult => $result->asText(),
            default => '',
        };
    }

    private static function isRefusal(ResultInterface $result): bool
    {
        $reason = $result->getMetadata()->get('finish_reason');

        return $reason instanceof FinishReason && $reason->is(FinishReasonCase::CONTENT_FILTER);
    }
}
