<?php

namespace Mibtech\FoundryBundle\Chat;

use Anthropic\Beta\Messages\BetaCitationCharLocation;
use Anthropic\Beta\Messages\BetaCitationContentBlockLocation;
use Anthropic\Beta\Messages\BetaCitationPageLocation;
use Anthropic\Beta\Messages\BetaCitationsDelta;
use Anthropic\Beta\Messages\BetaInputJSONDelta;
use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaRawContentBlockDeltaEvent;
use Anthropic\Beta\Messages\BetaRawContentBlockStartEvent;
use Anthropic\Beta\Messages\BetaRawContentBlockStopEvent;
use Anthropic\Beta\Messages\BetaServerToolUseBlock;
use Anthropic\Beta\Messages\BetaTextDelta;
use Anthropic\Beta\Messages\BetaThinkingDelta;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Beta\Messages\BetaWebFetchBlock;
use Anthropic\Beta\Messages\BetaWebFetchToolResultBlock;
use Anthropic\Beta\Messages\BetaWebSearchToolResultBlock;
use Anthropic\Core\Exceptions\APIStatusException;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ChatStream
{
    public const int MAX_CONTINUATIONS = 3;

    public const int MAX_PAUSES = 5;

    /**
     * Anthropic's server tools, as the AI SDK's Anthropic provider names each call and types its
     * input: code execution's bash and text editor calls are calls of `code_execution`.
     */
    private const array SERVER_TOOLS = [
        'web_search' => ['web_search', null],
        'web_fetch' => ['web_fetch', null],
        'code_execution' => ['code_execution', 'programmatic-tool-call'],
        'bash_code_execution' => ['code_execution', 'bash_code_execution'],
        'text_editor_code_execution' => ['code_execution', 'text_editor_code_execution'],
    ];

    /** A server tool's text shown in the parts; the turn record keeps all of it. */
    public const int SERVER_OUTPUT_BYTES = 4096;

    public const string GO_ON = 'Your last reply was cut off at the output limit. Go on from exactly where it stopped, without repeating it; if you were writing a tool call, write it again, smaller.';

    public function __construct(
        private Claude $claude,
        private Toolbox $toolbox,
        private StopSignal $stopSignal,
        private ChatSpend $spend,
        private ContextBuilder $contextBuilder,
        private ChatFiles $files,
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
        $stream = new UiMessageStream($send, $turn->answer->getPartsAsSent());
        foreach ($turn->toolOutputs as $output) {
            $stream->clientToolOutput($output);
        }

        $outcome = new AnswerOutcome();
        try {
            $this->answer($turn, $stream, $outcome);
        } catch (\Throwable $failure) {
            $this->logger->error('Chat answer {answer} failed: {error}', ['answer' => $turn->answer->getId(), 'error' => $failure->getMessage(), 'exception' => $failure]);
            $outcome->fail(AnswerFailure::codeOf($failure instanceof AnswerCut && 'max_tokens' === $failure->stopReason ? ($this->spend->exhausted() ?? $failure) : $failure));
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
        $toolbox = new ChatToolbox(
            $this->toolbox,
            $turn->conversation,
            $stop,
            $this->requestStack,
            $turn->requestLocale,
            $turn->clientTools,
            static function (string $id, string $name, array $input, ?ToolResult $result) use ($stream): void {
                $approval = $result?->meta[ToolResult::PROPOSAL_META] ?? null;
                match (true) {
                    null === $result => $stream->toolCall($id, $name, (object) $input),
                    \is_array($approval) => $stream->approvalRequest($id, $approval),
                    $result->isError => $stream->toolError($id, $result->text),
                    default => $stream->toolOutput($id, $result->meta[ToolResult::READ_META] ?? null),
                };
            },
            static function (string $id, string $name, \stdClass $input) use ($stream): void {
                $stream->toolCall($id, $name, $input);
            },
        );
        $files = $this->files->upload($turn->conversation);
        $attached = [];
        foreach ($files as $file) {
            $attached[(string) $file->anthropicFileId] = $file;
        }
        $system = $this->contextBuilder->system($turn->conversation);
        $context = $this->contextBuilder->build($turn->conversation, $turn->answer, $files);
        $turnMessages = $this->priorOf($turn);
        $sinceCut = [\count($turnMessages), $stream->stepProgress()];
        $stalled = false;
        $continuations = 0;
        $pauses = 0;

        while (true) {
            $stream->startStep();
            $call = fn (?string $container): BetaMessage => $this->claude->stream($system, [...$context, ...$turnMessages], $toolbox->definitions(), $container, fn (object $event) => $this->forward($event, $stream, $stop, $attached));
            $container = $turn->conversation->getContainer($this->clock->now());
            try {
                $message = $call($container);
            } catch (APIStatusException $failure) {
                if (null === $container || !self::isContainerGone($failure)) {
                    throw $failure;
                }
                $this->conversations->rememberContainer($turn->conversation, null, null);
                $message = $call(null);
            }
            /** @var list<array<string, mixed>> $content */
            $content = TurnRecord::wire($message->content);
            if (null !== $message->container) {
                $this->conversations->rememberContainer($turn->conversation, $message->container->id, \DateTimeImmutable::createFromInterface($message->container->expiresAt));
            }
            foreach ($this->files->created($turn->conversation, $content) as $file) {
                $stream->file($this->files->part($file));
            }

            if ('max_tokens' === $message->stopReason) {
                $advanced = $sinceCut !== [\count($turnMessages), $stream->stepProgress()];
                if (($stalled && !$advanced) || self::MAX_CONTINUATIONS === $continuations++) {
                    throw new AnswerCut('max_tokens', 'The answer was cut at the output limit.');
                }
                $stalled = !$advanced;
                // A server tool's call the cut ended never gets its result.
                $stream->endServerCalls($this->translator->trans('tool_not_finished', [], 'chat', $turn->locale));

                $partial = implode('', array_column(array_filter($content, static fn (array $block): bool => 'text' === $block['type']), 'text'));
                if ('' !== trim($partial)) {
                    $turnMessages[] = ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $partial]]];
                }
                $turnMessages[] = ['role' => 'user', 'content' => self::GO_ON];
                $sinceCut = [\count($turnMessages), $stream->stepProgress()];
                $stream->continueStep();

                continue;
            }
            if ('model_context_window_exceeded' === $message->stopReason) {
                throw new AnswerCut($message->stopReason, 'The conversation exceeds the model\'s context window.');
            }

            $turnMessages[] = ['role' => 'assistant', 'content' => $content];
            if ('pause_turn' === $message->stopReason) {
                if (self::MAX_PAUSES === $pauses++) {
                    throw new AnswerCut($message->stopReason, 'The server tools paused the answer too many times.');
                }

                continue;
            }
            if ('tool_use' !== $message->stopReason) {
                break;
            }

            $results = [];
            foreach ($content as $block) {
                if ('tool_use' !== $block['type']) {
                    continue;
                }
                /** @var array<string, mixed> $input */
                $input = json_decode((string) json_encode($block['input']), true) ?? [];
                $text = $toolbox->execute($block['id'], $block['name'], $input);
                if (null !== $text) {
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'content' => $text];
                }
            }
            if ([] !== $results) {
                $turnMessages[] = ['role' => 'user', 'content' => $results];
            }
            if ([] !== $toolbox->clientCalls()) {
                $outcome->awaitClient($this->turnRecord->record(self::withoutGoOns($turnMessages)), array_values($toolbox->clientCalls()));

                return;
            }
        }

        $outcome->complete($this->turnRecord->record(self::withoutGoOns($turnMessages)));
        if ('refusal' === $message->stopReason) {
            $outcome->fail(AnswerFailure::REFUSED);
        }
    }

    /**
     * @return list<array{role: string, content: mixed}>
     */
    private function priorOf(ChatTurn $turn): array
    {
        if (!$turn->resumes()) {
            return [];
        }

        $record = $turn->answer->getTurnRecord() ?? [];
        $prior = $this->turnRecord->messages($record);
        if ([] === $prior && [] !== $record) {
            throw new NotResumable();
        }
        $results = array_map(static fn (ClientToolOutput $output): array => [
            'type' => 'tool_result',
            'tool_use_id' => (string) $output->toolCallId,
            'content' => (string) json_encode($output->failed() ? ['error' => $output->errorText] : ['output' => $output->output], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        ], $turn->toolOutputs);

        $last = array_key_last($prior);
        if (null !== $last && 'user' === $prior[$last]['role'] && \is_array($prior[$last]['content'])) {
            $prior[$last]['content'] = [...$prior[$last]['content'], ...$results];

            return $prior;
        }

        return [...$prior, ['role' => 'user', 'content' => $results]];
    }

    /**
     * The turn as it is replayed later: a later turn would read a "go on" as a cut the person saw,
     * so each one goes, and the text it went on from joins the rest of the reply.
     *
     * @param list<array{role: string, content: mixed}> $messages
     *
     * @return list<array{role: string, content: mixed}>
     */
    private static function withoutGoOns(array $messages): array
    {
        $kept = [];
        $joinNext = false;
        foreach ($messages as $message) {
            if ('user' === $message['role'] && self::GO_ON === $message['content']) {
                $joinNext = true;

                continue;
            }
            $last = array_key_last($kept);
            if ($joinNext && null !== $last && 'assistant' === $message['role'] && 'assistant' === $kept[$last]['role']) {
                $kept[$last]['content'] = self::joined($kept[$last]['content'], $message['content']);
            } else {
                $kept[] = $message;
            }
            $joinNext = false;
        }

        return $kept;
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     *
     * @return list<array<string, mixed>>
     */
    private static function joined(array $before, array $after): array
    {
        $last = array_key_last($before);
        if (null !== $last && 'text' === $before[$last]['type'] && 'text' === ($after[0]['type'] ?? null)) {
            $before[$last]['text'] .= $after[0]['text'];
            array_shift($after);
        }

        return [...$before, ...$after];
    }

    /**
     * @param array<string, FileRef> $attached the conversation's files, by their id at Anthropic
     */
    private function forward(object $event, UiMessageStream $stream, StopSignal $stop, array $attached): void
    {
        $stream->alive();
        if ($event instanceof BetaRawContentBlockDeltaEvent) {
            match (true) {
                $event->delta instanceof BetaThinkingDelta => $stream->reasoning($event->delta->thinking),
                $event->delta instanceof BetaTextDelta => $stream->text($event->delta->text),
                $event->delta instanceof BetaCitationsDelta => self::cite($event->delta->citation, $stream, $attached),
                $event->delta instanceof BetaInputJSONDelta => $stream->serverToolInput($event->delta->partialJSON),
                default => null,
            };
        }
        if ($event instanceof BetaRawContentBlockStopEvent) {
            $stream->endServerToolCall();
        }
        if ($event instanceof BetaRawContentBlockStartEvent) {
            $block = $event->contentBlock;
            if ($block instanceof BetaToolUseBlock || $block instanceof BetaServerToolUseBlock) {
                $stream->endOpenPart();
            }
            /** @var array<string, mixed> $wire */
            $wire = TurnRecord::wire($block);
            if ($block instanceof BetaServerToolUseBlock && isset(self::SERVER_TOOLS[$block->name])) {
                [$toolName, $inputType] = self::SERVER_TOOLS[$block->name];
                // A web tool sends its input with the block; code execution sends it in deltas.
                $input = \is_array($wire['input'] ?? null) ? UiMessageStream::encode($wire['input']) : '';
                $stream->serverToolCall($block->id, $toolName, $input, $inputType);
            }
            self::serverToolResult($wire, $stream);
            if ($block instanceof BetaWebSearchToolResultBlock && \is_array($block->content)) {
                foreach ($block->content as $result) {
                    $stream->source($result->url, $result->title);
                }
            }
            if ($block instanceof BetaWebFetchToolResultBlock && $block->content instanceof BetaWebFetchBlock) {
                $stream->source($block->content->url, $block->content->content->title);
            }
        }

        if ($stop->requested()) {
            throw new ChatStopped();
        }
    }

    /**
     * A server tool's result, as the AI SDK's Anthropic provider maps it: a web result in its own
     * names, code execution's result as the API wrote it. A page's encrypted content and a fetched
     * page's text stay out: no client uses them, and the model gets them back from the turn record. An error is the tool's error code; a
     * command that ran and failed is a result, with its return code.
     *
     * @param array<string, mixed> $block
     */
    private static function serverToolResult(array $block, UiMessageStream $stream): void
    {
        $content = $block['content'] ?? null;
        if (!\is_string($block['tool_use_id'] ?? null) || !\in_array($block['type'], ['web_search_tool_result', 'web_fetch_tool_result', 'code_execution_tool_result', 'bash_code_execution_tool_result', 'text_editor_code_execution_tool_result'], true)) {
            return;
        }
        $id = $block['tool_use_id'];
        $type = \is_array($content) ? ($content['type'] ?? null) : null;
        if (\is_string($type) && str_ends_with($type, '_tool_result_error')) {
            $stream->serverToolError($id, (string) json_encode(['type' => $type, 'errorCode' => $content['error_code'] ?? null], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return;
        }

        $stream->serverToolOutput($id, match ($block['type']) {
            'web_search_tool_result' => array_map(static fn (array $result): array => [
                'url' => $result['url'],
                ...(null === ($result['title'] ?? null) ? [] : ['title' => $result['title']]),
                'pageAge' => $result['page_age'] ?? null,
                'type' => $result['type'],
            ], \is_array($content) && array_is_list($content) ? $content : []),
            'web_fetch_tool_result' => [
                'type' => $type,
                'url' => $content['url'] ?? null,
                'retrievedAt' => $content['retrieved_at'] ?? null,
                'content' => [
                    'type' => $content['content']['type'] ?? null,
                    'title' => $content['content']['title'] ?? null,
                    'citations' => $content['content']['citations'] ?? null,
                    'source' => [
                        'type' => $content['content']['source']['type'] ?? null,
                        'mediaType' => $content['content']['source']['media_type'] ?? null,
                    ],
                ],
            ],
            'code_execution_tool_result' => self::capped([
                'type' => $type,
                ...('encrypted_code_execution_result' === $type ? ['encrypted_stdout' => $content['encrypted_stdout'] ?? null] : ['stdout' => $content['stdout'] ?? null]),
                'stderr' => $content['stderr'] ?? null,
                'return_code' => $content['return_code'] ?? null,
                'content' => $content['content'] ?? [],
            ]),
            default => \is_array($content) ? self::capped($content) : $content,
        });
    }

    /**
     * Code execution's output with each text (stdout, stderr, a viewed file's `content`) cut to its
     * first bytes, and `truncated` when one was cut: the parts show the run, the turn record keeps it.
     *
     * @param array<string, mixed> $output
     *
     * @return array<string, mixed>
     */
    private static function capped(array $output): array
    {
        foreach (['stdout', 'stderr', 'content'] as $field) {
            if (\is_string($output[$field] ?? null) && \strlen($output[$field]) > self::SERVER_OUTPUT_BYTES) {
                $output[$field] = mb_strcut($output[$field], 0, self::SERVER_OUTPUT_BYTES, 'UTF-8');
                $output['truncated'] = true;
            }
        }

        return $output;
    }

    /** The API refuses a container that has expired: the call then runs without it, in a new one. */
    private static function isContainerGone(APIStatusException $failure): bool
    {
        return \in_array($failure->status, [400, 404], true)
            && (str_contains((string) $failure->getErrorCode(), 'container') || str_contains(strtolower((string) $failure->getAPIMessage()), 'container'));
    }

    /**
     * A citation of an attached document streams as the AI SDK's own Anthropic provider sends it.
     *
     * @param array<string, FileRef> $attached
     */
    private static function cite(object $citation, UiMessageStream $stream, array $attached): void
    {
        $isDocument = $citation instanceof BetaCitationCharLocation || $citation instanceof BetaCitationPageLocation || $citation instanceof BetaCitationContentBlockLocation;
        $file = $isDocument ? ($attached[(string) $citation->fileID] ?? null) : null;
        if (null === $file) {
            return;
        }
        /** @var array<string, mixed> $wire */
        $wire = TurnRecord::wire($citation);
        unset($wire['file_id']);
        $stream->sourceDocument($file->mediaType, $file->filename, $wire);
    }

    private function close(ChatTurn $turn, UiMessageStream $stream, AnswerOutcome $outcome): void
    {
        [$conversation, $answer] = $this->em->contains($turn->answer)
            ? [$turn->conversation, $turn->answer]
            : [$this->em->find(Conversation::class, $turn->conversation->getId()) ?? $turn->conversation, $this->em->find(ConversationMessage::class, $turn->answer->getId()) ?? $turn->answer];
        $usage = $this->spend->total();
        if (ConversationMessageStatus::AwaitingClient !== $outcome->status()) {
            $stream->endOpenCalls($this->translator->trans('tool_not_finished', [], 'chat', $turn->locale));
        }
        $stream->finishStep();
        if (ConversationMessageStatus::Failed === $outcome->status()) {
            $stream->error($this->translator->trans(AnswerFailure::messageKey((string) $outcome->errorCode()), [], 'chat', $turn->locale));
        }
        if (ConversationMessageStatus::Interrupted === $outcome->status()) {
            $stream->abort();
        }
        $tokenUsage = $usage->toArray();
        if (null !== $tokenUsage) {
            $stream->metadata(['tokenUsage' => $tokenUsage]);
        }

        $record = [] !== $outcome->record() ? $outcome->record() : ($answer->getTurnRecord() ?? []);
        $this->em->wrapInTransaction(function () use ($conversation, $answer, $stream, $outcome, $record, $usage): void {
            $this->conversations->lockForAnswer($conversation);
            $this->em->refresh($answer);
            $answer->finish($outcome->status(), $outcome->errorCode(), $stream->parts(), $record, $usage);
            $conversation->endAnswer($answer);
            $conversation->touch($this->clock->now());
        });
        $outcome->settle($answer, $usage);

        $stream->finish($outcome->ending());
    }
}
