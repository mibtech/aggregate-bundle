<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Symfony\Component\HttpFoundation\ServerEvent;

final class UiMessageStream
{
    public const string PROTOCOL_HEADER = 'x-vercel-ai-ui-message-stream';
    public const string PROTOCOL_VERSION = 'v1';

    private int $textParts = 0;

    private ?string $openTextId = null;

    private int $reasoningParts = 0;

    private ?string $openReasoningId = null;

    private bool $stepOpen = false;

    private bool $kept = false;

    private bool $continuing = false;

    /** @var list<array<string, mixed>> */
    private array $heldSources = [];

    /** @var array{toolCallId: string, toolName: string, input: string, inputType: ?string}|null */
    private ?array $openServerCall = null;

    /**
     * @param \Closure(ServerEvent): mixed $send
     * @param list<array<string, mixed>>   $parts the stored parts of the answer it continues
     */
    public function __construct(
        private readonly \Closure $send,
        private array $parts = [],
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public static function start(string $messageId, array $metadata): string
    {
        return self::encode(['type' => 'start', 'messageId' => $messageId, 'messageMetadata' => $metadata]);
    }

    /**
     * @param array<string, mixed> $part
     */
    public static function encode(array $part): string
    {
        return (string) json_encode($part, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
    }

    public function continueStep(): void
    {
        $this->continuing = true;
    }

    public function startStep(): void
    {
        if ($this->continuing) {
            $this->continuing = false;

            return;
        }
        $this->finishStep();
        $this->part(['type' => 'start-step']);
        $this->stepOpen = true;
    }

    public function finishStep(): void
    {
        $this->endOpenPart();
        if ($this->stepOpen) {
            $this->part(['type' => 'finish-step']);
            $this->stepOpen = false;
        }
    }

    public function text(string $delta): void
    {
        if ('' === $delta) {
            return;
        }
        if (null === $this->openTextId) {
            $this->endOpenPart();
            $this->openTextId = 't'.$this->textParts++;
            $this->part(['type' => 'text-start', 'id' => $this->openTextId]);
        }

        $this->kept = true;
        $this->part(['type' => 'text-delta', 'id' => $this->openTextId, 'delta' => $delta]);
    }

    public function reasoning(string $delta): void
    {
        if ('' === $delta) {
            return;
        }
        if (null === $this->openReasoningId) {
            $this->endOpenPart();
            $this->openReasoningId = 'r'.$this->reasoningParts++;
            $this->kept = true;
            $this->part(['type' => 'reasoning-start', 'id' => $this->openReasoningId]);
        }

        $this->part(['type' => 'reasoning-delta', 'id' => $this->openReasoningId, 'delta' => $delta]);
    }

    /** Ends the text or the reasoning being written. */
    public function endOpenPart(): void
    {
        if (null !== $this->openTextId) {
            $this->part(['type' => 'text-end', 'id' => $this->openTextId]);
            $this->openTextId = null;
            foreach ($this->heldSources as $source) {
                $this->part($source);
            }
            $this->heldSources = [];
        }
        if (null !== $this->openReasoningId) {
            $this->part(['type' => 'reasoning-end', 'id' => $this->openReasoningId]);
            $this->openReasoningId = null;
        }
    }

    public function source(string $url, ?string $title): void
    {
        $sources = \count(array_filter($this->parts, static fn (array $part): bool => ConversationMessagePartType::SourceUrl->value === $part['type']));
        $this->kept = true;
        $this->part(['type' => 'source-url', 'sourceId' => 's'.$sources, 'url' => $url, ...(null === $title ? [] : ['title' => $title])]);
    }

    /**
     * @param array<string, mixed> $citation the model's citation, as the API wrote it
     */
    public function sourceDocument(string $mediaType, string $title, array $citation): void
    {
        $sources = \count(array_filter($this->parts, static fn (array $part): bool => ConversationMessagePartType::SourceDocument->value === $part['type']));
        $sources += \count($this->heldSources);
        $this->kept = true;
        $source = ['type' => 'source-document', 'sourceId' => 'd'.$sources, 'mediaType' => $mediaType, 'title' => $title, 'filename' => $title, 'providerMetadata' => ['anthropic' => $citation]];
        if (null === $this->openTextId) {
            $this->part($source);
        } else {
            $this->heldSources[] = $source;
        }
    }

    /** @param array{mediaType: string, filename: string, url: string} $file */
    public function file(array $file): void
    {
        $this->endOpenPart();
        $this->kept = true;
        $this->part(['type' => 'file', 'url' => $file['url'], 'mediaType' => $file['mediaType'], 'filename' => $file['filename']]);
    }

    public function toolCall(string $toolCallId, string $toolName, object $input): void
    {
        $this->endOpenPart();
        $this->kept = true;
        $this->part(['type' => 'tool-input-start', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'dynamic' => true]);
        $this->part(['type' => 'tool-input-available', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'input' => $input, 'dynamic' => true]);
    }

    /**
     * A call of one of Anthropic's server tools, as the AI SDK's own Anthropic provider streams it:
     * its input comes whole with the block or in deltas, and goes out when the block ends, its
     * `type` first when the provider adds one.
     */
    public function serverToolCall(string $toolCallId, string $toolName, string $input, ?string $inputType): void
    {
        $this->endOpenPart();
        $this->kept = true;
        $this->part(['type' => 'tool-input-start', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'providerExecuted' => true, 'dynamic' => true]);
        $this->openServerCall = ['toolCallId' => $toolCallId, 'toolName' => $toolName, 'input' => $input, 'inputType' => $inputType];
    }

    public function serverToolInput(string $delta): void
    {
        if (null !== $this->openServerCall) {
            $this->openServerCall['input'] .= $delta;
        }
    }

    public function endServerToolCall(): void
    {
        if (null === $this->openServerCall) {
            return;
        }
        ['toolCallId' => $toolCallId, 'toolName' => $toolName, 'input' => $input, 'inputType' => $inputType] = $this->openServerCall;
        $this->openServerCall = null;
        $decoded = json_decode('' === $input ? '{}' : $input);
        $decoded = $decoded instanceof \stdClass ? $decoded : new \stdClass();
        if (null !== $inputType && !isset($decoded->type)) {
            $decoded = (object) ['type' => $inputType, ...get_object_vars($decoded)];
        }
        $this->part(['type' => 'tool-input-available', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'input' => $decoded, 'providerExecuted' => true, 'dynamic' => true]);
    }

    public function serverToolOutput(string $toolCallId, mixed $output): void
    {
        $this->kept = true;
        $this->part(['type' => 'tool-output-available', 'toolCallId' => $toolCallId, 'output' => $output, 'providerExecuted' => true, 'dynamic' => true]);
    }

    public function serverToolError(string $toolCallId, string $errorText): void
    {
        $this->kept = true;
        $this->part(['type' => 'tool-output-error', 'toolCallId' => $toolCallId, 'errorText' => $errorText, 'providerExecuted' => true, 'dynamic' => true]);
    }

    public function toolOutput(string $toolCallId, mixed $output): void
    {
        $this->kept = true;
        $this->part(['type' => 'tool-output-available', 'toolCallId' => $toolCallId, 'output' => $output, 'dynamic' => true]);
    }

    public function toolError(string $toolCallId, string $errorText): void
    {
        $this->kept = true;
        $this->part(['type' => 'tool-output-error', 'toolCallId' => $toolCallId, 'errorText' => $errorText, 'dynamic' => true]);
    }

    /** @param array<mixed> $approval as `ChatProposals::approval()` made it */
    public function approvalRequest(string $toolCallId, array $approval): void
    {
        $this->kept = true;
        $this->part(['type' => 'tool-approval-request', 'approvalId' => $approval['id'], 'toolCallId' => $toolCallId, 'approvalDescriptor' => $approval['descriptor']]);
    }

    public function clientToolOutput(ClientToolOutput $output): void
    {
        $this->part($output->failed()
            ? ['type' => 'tool-output-error', 'toolCallId' => $output->toolCallId, 'errorText' => $output->errorText, 'dynamic' => true]
            : ['type' => 'tool-output-available', 'toolCallId' => $output->toolCallId, 'output' => $output->output, 'dynamic' => true]);
    }

    /** Ends each server tool's call still open: a call cut at the output limit never gets its result. */
    public function endServerCalls(string $errorText): void
    {
        $this->endServerToolCall();
        foreach ($this->parts as $part) {
            if (ConversationMessage::isPendingToolCall($part) && true === ($part['providerExecuted'] ?? null)) {
                $this->serverToolError((string) $part['toolCallId'], $errorText);
            }
        }
    }

    /** Ends each call still open, so a client following the stream shows what is stored. */
    public function endOpenCalls(string $errorText): void
    {
        $this->endServerToolCall();
        foreach (array_filter($this->parts, ConversationMessage::isPendingToolCall(...)) as $part) {
            $this->toolError((string) $part['toolCallId'], $errorText);
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function metadata(array $metadata): void
    {
        $this->part(['type' => 'message-metadata', 'messageMetadata' => $metadata]);
    }

    public function error(string $errorText): void
    {
        $this->finishStep();
        $this->part(['type' => 'error', 'errorText' => $errorText]);
    }

    public function abort(): void
    {
        $this->finishStep();
        $this->part(['type' => 'abort']);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function finish(array $metadata): void
    {
        $this->finishStep();
        $this->part(['type' => 'finish', 'messageMetadata' => $metadata]);
        ($this->send)(new ServerEvent(AnswerEvents::DONE));
    }

    public function alive(): void
    {
        ($this->send)(new ServerEvent('', comment: 'alive'));
    }

    /** What the current step has written, its reasoning included, so a cut that only reasoned still counts as progress. */
    public function stepProgress(): int
    {
        $written = 0;
        foreach (array_reverse($this->parts) as $part) {
            if (ConversationMessagePartType::StepStart->value === $part['type']) {
                break;
            }
            $written += \strlen($part['text'] ?? '');
        }

        return $written;
    }

    public function stepText(): string
    {
        $text = '';
        foreach (array_reverse($this->parts) as $part) {
            if (ConversationMessagePartType::StepStart->value === $part['type']) {
                break;
            }
            if (ConversationMessagePartType::Text->value === $part['type']) {
                $text = $part['text'].$text;
            }
        }

        return $text;
    }

    public function hasKeptOutput(): bool
    {
        return $this->kept;
    }

    /** @return list<array<string, mixed>> */
    public function parts(): array
    {
        return $this->parts;
    }

    /**
     * What a run kept, rebuilt from what it sent after the parts it continued.
     *
     * @param list<array<string, mixed>> $parts
     * @param list<string>               $sent
     */
    public static function replayed(array $parts, array $sent): self
    {
        $stream = new self(static function (): void {}, $parts);
        foreach ($sent as $data) {
            $part = json_decode($data);
            if ($part instanceof \stdClass) {
                $stream->keep((array) $part);
            }
        }

        return $stream;
    }

    /**
     * @param array<string, mixed> $part
     */
    private function part(array $part): void
    {
        $this->keep($part);
        ($this->send)(new ServerEvent(self::encode($part)));
    }

    /**
     * @param array<string, mixed> $part
     */
    private function keep(array $part): void
    {
        match ($part['type']) {
            'start-step' => $this->parts[] = ['type' => ConversationMessagePartType::StepStart->value],
            'text-start' => $this->parts[] = ['type' => ConversationMessagePartType::Text->value, 'text' => ''],
            'reasoning-start' => $this->parts[] = ['type' => ConversationMessagePartType::Reasoning->value, 'id' => $part['id'], 'text' => ''],
            'text-delta' => $this->keepDelta(ConversationMessagePartType::Text, $part['delta']),
            'reasoning-delta' => $this->keepDelta(ConversationMessagePartType::Reasoning, $part['delta']),
            'text-end' => $this->keepEnd(ConversationMessagePartType::Text),
            'reasoning-end' => $this->keepEnd(ConversationMessagePartType::Reasoning),
            'source-url' => $this->parts[] = ['type' => ConversationMessagePartType::SourceUrl->value, ...array_intersect_key($part, ['sourceId' => true, 'url' => true, 'title' => true])],
            'source-document' => $this->parts[] = ['type' => ConversationMessagePartType::SourceDocument->value, ...array_intersect_key($part, ['sourceId' => true, 'mediaType' => true, 'title' => true, 'filename' => true, 'providerMetadata' => true])],
            'file' => $this->parts[] = ['type' => ConversationMessagePartType::File->value, ...array_intersect_key($part, ['mediaType' => true, 'filename' => true, 'url' => true])],
            'tool-input-available' => $this->parts[] = ['type' => ConversationMessagePartType::DynamicTool->value, 'toolCallId' => $part['toolCallId'], 'toolName' => $part['toolName'], 'state' => ConversationMessage::TOOL_AWAITING, 'input' => $part['input'], ...array_intersect_key($part, ['providerExecuted' => true])],
            'tool-output-available', 'tool-output-error' => $this->settle($part['toolCallId'], $part['output'] ?? null, $part['errorText'] ?? null),
            'tool-approval-request' => $this->settle($part['toolCallId'], approval: ['id' => $part['approvalId'], 'descriptor' => $part['approvalDescriptor']]),
            default => null,
        };
    }

    private function keepDelta(ConversationMessagePartType $type, string $delta): void
    {
        if ($type->value !== (end($this->parts)['type'] ?? null)) {
            $this->parts[] = ['type' => $type->value, 'text' => ''];
        }
        $this->parts[\count($this->parts) - 1]['text'] .= $delta;
    }

    private function keepEnd(ConversationMessagePartType $type): void
    {
        $last = array_key_last($this->parts);
        if (null !== $last && $type->value === $this->parts[$last]['type']) {
            $this->parts[$last]['state'] = ConversationMessage::PART_DONE;
        }
    }

    /** @param array<string, mixed>|null $approval */
    private function settle(string $toolCallId, mixed $output = null, ?string $errorText = null, ?array $approval = null): void
    {
        foreach ($this->parts as $i => $part) {
            if (($part['toolCallId'] ?? null) === $toolCallId) {
                $this->parts[$i] = null === $approval ? ConversationMessage::settled($part, $output, $errorText) : array_replace($part, ['state' => ConversationMessage::TOOL_APPROVAL_REQUESTED, 'approval' => $approval]);
            }
        }
    }
}
