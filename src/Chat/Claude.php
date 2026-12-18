<?php

namespace Mibtech\FoundryBundle\Chat;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaRawMessageStartEvent;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\FileParam;
use Anthropic\Lib\Streaming\MessageAccumulator;

final readonly class Claude
{
    public const array THINKING = ['type' => 'adaptive', 'display' => 'summarized'];

    /** A title or a summary needs little thinking: at the model's default effort, thinking can take the whole output. */
    public const string BACKGROUND_EFFORT = 'low';

    /**
     * The chat builds its history itself and trims it (cleared tool results, a summary): a thinking
     * block whose history changed is dropped rather than refused.
     */
    private const string THINKING_BINDING_BETA = 'thinking-binding-controls-2026-08-01';

    public function __construct(
        private Client $client,
        private ChatSpend $spend,
        private ChatSettings $settings,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     * @param \Closure(object): void     $onEvent
     *
     * @throws ChatBudgetExhausted
     * @throws AnswerCut
     */
    public function stream(string $system, array $messages, array $tools, ?string $container, \Closure $onEvent): BetaMessage
    {
        $this->spend->assertAvailable();
        $stream = $this->client->beta->messages->createStream(
            maxTokens: $this->maxTokens($this->settings->maxOutputTokens),
            messages: $messages, // @phpstan-ignore argument.type (in the API's own shape, which the SDK maps by the API's names)
            model: $this->settings->model,
            cacheControl: ['type' => 'ephemeral'],
            container: $this->settings->codeExecution ? $container : null,
            outputConfig: ['effort' => $this->settings->effort],
            system: $system,
            thinking: [...self::THINKING, 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']],
            tools: [...$tools, ...$this->serverTools()], // @phpstan-ignore argument.type (in the API's own shape, which the SDK maps by the API's names)
            betas: [self::THINKING_BINDING_BETA],
        );

        $accumulator = MessageAccumulator::forBetaMessages();
        $started = false;
        try {
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
                $started = $started || $event instanceof BetaRawMessageStartEvent;
                $onEvent($event);
            }
        } finally {
            $stream->close();
            if ($started) {
                $this->spend->meter(self::betaMessage($accumulator));
            }
        }

        if (!$started || !$accumulator->isComplete()) {
            throw new AnswerCut(null, 'The stream ended before message_stop.');
        }

        return self::betaMessage($accumulator);
    }

    /**
     * @throws ChatBudgetExhausted
     * @throws AnswerCut
     */
    public function complete(string $model, string $system, string $text, int $maxTokens): string
    {
        $this->spend->assertAvailable();
        $message = $this->client->beta->messages->create(
            maxTokens: $this->maxTokens($maxTokens),
            messages: [['role' => 'user', 'content' => $text]],
            model: $model,
            outputConfig: ['effort' => self::BACKGROUND_EFFORT],
            system: $system,
        );
        $this->spend->meter($message);
        if ('max_tokens' === $message->stopReason) {
            throw new AnswerCut($message->stopReason, 'The call was cut at the output limit.');
        }

        $written = '';
        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $written .= $block->text;
            }
        }

        return $written;
    }

    public function upload(string $content, string $filename, string $mediaType): string
    {
        return $this->client->files->upload(file: FileParam::fromString($content, $filename, $mediaType))->id;
    }

    /**
     * @return array{string, string} the file's name and its content
     *
     * @throws \LengthException          above $maxBytes
     * @throws \UnexpectedValueException for a file the API does not let out
     */
    public function download(string $fileId, int $maxBytes): array
    {
        $metadata = $this->client->files->retrieveMetadata($fileId);
        if (false === $metadata->downloadable) {
            throw new \UnexpectedValueException('The file cannot be downloaded.');
        }
        if ($metadata->sizeBytes > $maxBytes) {
            throw new \LengthException(\sprintf('The file holds %d bytes, above the %d kept.', $metadata->sizeBytes, $maxBytes));
        }

        return [$metadata->filename, $this->client->files->download($fileId)];
    }

    public function delete(string $fileId): void
    {
        $this->client->files->delete($fileId);
    }

    private function maxTokens(int $asked): int
    {
        return min($asked, $this->settings->maxOutputTokens, $this->spend->remaining());
    }

    /** @return list<array<string, mixed>> */
    private function serverTools(): array
    {
        return [
            ...($this->settings->webSearch ? [['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => $this->settings->webMaxUses]] : []),
            ...($this->settings->webFetch ? [[
                'type' => 'web_fetch_20260209',
                'name' => 'web_fetch',
                'max_uses' => $this->settings->webMaxUses,
                // The chat's tools return data that other people wrote: an address in it must not lead the model to send that data out.
                'url_sources' => ['client_tool_results' => ['type' => 'none']],
            ]] : []),
            ...($this->settings->codeExecution ? [['type' => 'code_execution_20260521', 'name' => 'code_execution']] : []),
        ];
    }

    private static function betaMessage(MessageAccumulator $accumulator): BetaMessage
    {
        $message = $accumulator->message();
        \assert($message instanceof BetaMessage);

        return $message;
    }
}
