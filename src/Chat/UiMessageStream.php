<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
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

    /**
     * @param \Closure(ServerEvent): mixed                             $send
     * @param list<array<string, mixed>>                               $parts the stored parts of the answer it continues
     * @param list<array{tool: string, resource: string, url: string}> $reads the stored reads of the answer it continues
     */
    public function __construct(
        private readonly \Closure $send,
        private array $parts = [],
        private array $reads = [],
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
        }
        if (null !== $this->openReasoningId) {
            $this->part(['type' => 'reasoning-end', 'id' => $this->openReasoningId]);
            $this->openReasoningId = null;
        }
    }

    /** A step streams once when it starts and again when it ends, under the same id, so a client replaces it. */
    public function toolActivity(string $toolCallId, string $tool, ?string $resource, string $label, ToolStep $step, ?ToolRead $read = null): void
    {
        $this->endOpenPart();
        $this->part([
            'type' => ConversationMessagePartType::ToolActivity->value,
            'id' => $toolCallId,
            'data' => ['tool' => $tool, 'resource' => $read->resource ?? $resource, 'label' => $label, 'state' => $step->value] + (null === $read ? [] : ['url' => $read->url]),
        ]);
    }

    /** @param array<string, mixed> $card a `data-proposal` part, which stays in the answer */
    public function proposal(array $card): void
    {
        $this->endOpenPart();
        $this->kept = true;
        $this->part($card);
    }

    /** @return list<array{tool: string, resource: string, url: string}> */
    public function reads(): array
    {
        return $this->reads;
    }

    public function clientToolCall(string $toolCallId, string $toolName, object $input): void
    {
        $this->endOpenPart();
        $this->part(['type' => 'tool-input-start', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'dynamic' => true]);
        $this->part(['type' => 'tool-input-available', 'toolCallId' => $toolCallId, 'toolName' => $toolName, 'input' => $input, 'dynamic' => true]);
    }

    public function clientToolOutput(ClientToolOutput $output): void
    {
        $this->part($output->failed()
            ? ['type' => 'tool-output-error', 'toolCallId' => $output->toolCallId, 'errorText' => $output->errorText, 'dynamic' => true]
            : ['type' => 'tool-output-available', 'toolCallId' => $output->toolCallId, 'output' => $output->output, 'dynamic' => true]);
    }

    public function closeClientCalls(string $notRun): void
    {
        $this->parts = ConversationMessage::withPendingCallsNotRun($this->parts, $notRun);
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
     * What a run kept, rebuilt from what it sent after the parts and reads it continued.
     *
     * @param list<array<string, mixed>>                               $parts
     * @param list<array{tool: string, resource: string, url: string}> $reads
     * @param list<string>                                             $sent
     */
    public static function replayed(array $parts, array $reads, array $sent): self
    {
        $stream = new self(static function (): void {}, $parts, $reads);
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
            'text-delta' => $this->keepDelta(ConversationMessagePartType::Text, $part['delta']),
            'reasoning-start' => $this->parts[] = ['type' => ConversationMessagePartType::Reasoning->value, 'text' => ''],
            'reasoning-delta' => $this->keepDelta(ConversationMessagePartType::Reasoning, $part['delta']),
            ConversationMessagePartType::ToolActivity->value => $this->keepActivity($part['id'], (array) $part['data']),
            ConversationMessagePartType::Proposal->value => $this->parts[] = ChatProposals::stored($part),
            'tool-input-available' => $this->parts[] = ['type' => ConversationMessagePartType::DynamicTool->value, 'toolCallId' => $part['toolCallId'], 'toolName' => $part['toolName'], 'state' => ConversationMessage::TOOL_AWAITING, 'input' => $part['input']],
            'tool-output-available', 'tool-output-error' => $this->settle($part['toolCallId'], $part['output'] ?? null, $part['errorText'] ?? null),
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

    /**
     * @param array<string, mixed> $activity
     */
    private function keepActivity(string $toolCallId, array $activity): void
    {
        if (isset($activity['url']) && !\in_array($activity['url'], array_column($this->reads, 'url'), true)) {
            $this->reads[] = ['tool' => $activity['tool'], 'resource' => $activity['resource'], 'url' => $activity['url']];
        }

        $step = ['type' => ConversationMessagePartType::ToolActivity->value, 'id' => $toolCallId, 'data' => $activity];
        foreach ($this->parts as $i => $part) {
            if (ConversationMessagePartType::ToolActivity->value === $part['type'] && $toolCallId === $part['id']) {
                $this->parts[$i] = $step;

                return;
            }
        }
        $this->parts[] = $step;
    }

    private function settle(string $toolCallId, mixed $output, ?string $errorText): void
    {
        foreach ($this->parts as $i => $part) {
            if (($part['toolCallId'] ?? null) === $toolCallId) {
                $this->parts[$i] = ConversationMessage::settled($part, $output, $errorText);
            }
        }
    }
}
