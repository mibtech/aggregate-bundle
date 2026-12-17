<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Chat;

use Mibtech\FoundryBundle\Chat\ChatStream;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\FallbackModelCatalog;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockResultConverter;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

final class ScriptedPlatform implements PlatformInterface
{
    public const string CHAT_MODEL = 'test-chat';

    public const string TITLE_MODEL = 'test-title';

    public const string TITLE = 'Scripted title';

    private static int $busyCalls = 0;

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        \assert($input instanceof MessageBag);
        $name = $model instanceof Model ? $model->getName() : $model;
        $result = self::TITLE_MODEL === $name ? new TextResult(self::TITLE) : self::answer($input, $options);
        $result->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 100, completionTokens: 10, model: $name));

        return new DeferredResult(new MockResultConverter(), new InMemoryRawResult(object: $result), $options);
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return new FallbackModelCatalog();
    }

    /** @param array<string, mixed> $options */
    private static function answer(MessageBag $messages, array $options): ResultInterface
    {
        $all = $messages->getMessages();
        $last = end($all);
        [$scenario, $argument] = self::scenarioOf($messages) + [1 => ''];
        if ($last instanceof ToolCallMessage) {
            return 'steps' === $scenario
                ? self::stream(array_map(static fn (int $i): string => "w$i ", range(1, 20)), pauseMicroseconds: 100_000)
                : self::stream([$scenario.': ', (string) $last->asText()]);
        }

        return match ($scenario) {
            'hello' => self::stream(['Hello', ' there.']),
            'read' => new ToolCallResult([new ToolCall('call_read', 'get_item', ['iri' => $argument])]),
            'filter' => new ToolCallResult([new ToolCall('call_filter', 'query_collection', ['resource' => 'contacts', 'params' => ['email' => $argument]])]),
            'propose' => new ToolCallResult([new ToolCall('call_propose', 'propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => $argument]])]),
            'steps' => new ToolCallResult([new ToolCall('call_list', 'list_resources', [])]),
            'busy' => 0 === self::$busyCalls++
                ? self::stream([new ThinkingDelta('Waiting.')], cut: new RateLimitExceededException(0))
                : self::stream([new ThinkingDelta('Waiting.'), 'Ready.']),
            'thinkcut' => self::goOns($messages) < 2
                ? self::stream([new ThinkingDelta('Still thinking. ')], cut: new MaxOutputTokensException('Cut at the output limit.'))
                : self::stream(['Done.']),
            'think' => ChatStream::THINKING === ($options['thinking'] ?? null)
                ? self::stream([new ThinkingDelta('Looking '), new ThinkingDelta('at it.'), new TextDelta('Done.')])
                : new TextResult('No reasoning was asked for.'),
            'pick' => new ToolCallResult([new ToolCall('call_pick', 'pick_color', ['palette' => []])]),
            'slow' => self::stream(array_map(static fn (int $i): string => "w$i ", range(1, 40)), pauseMicroseconds: 100_000),
            'cut' => $last instanceof UserMessage && ChatStream::GO_ON === $last->asText()
                ? self::stream([' and the end.'])
                : self::stream(['The start'], cut: new MaxOutputTokensException('Cut at the output limit.')),
            default => new TextResult('Unknown scenario.'),
        };
    }

    private static function goOns(MessageBag $messages): int
    {
        return \count(array_filter($messages->getMessages(), static fn ($message): bool => $message instanceof UserMessage && ChatStream::GO_ON === $message->asText()));
    }

    /**
     * The scenario is the last line of the person's latest question: the lines above are the context the chat adds.
     *
     * @return array{0: string, 1?: string}
     */
    private static function scenarioOf(MessageBag $messages): array
    {
        foreach (array_reverse($messages->getMessages()) as $message) {
            if ($message instanceof UserMessage && ChatStream::GO_ON !== $message->asText()) {
                $lines = explode("\n", (string) $message->asText());

                return explode(' ', (string) end($lines), 2);
            }
        }

        return [''];
    }

    /** @param list<string|DeltaInterface> $deltas */
    private static function stream(array $deltas, int $pauseMicroseconds = 0, ?\Throwable $cut = null): StreamResult
    {
        return new StreamResult((static function () use ($deltas, $pauseMicroseconds, $cut): \Generator {
            foreach ($deltas as $delta) {
                usleep($pauseMicroseconds);
                yield \is_string($delta) ? new TextDelta($delta) : $delta;
            }
            if (null !== $cut) {
                throw $cut;
            }
        })());
    }
}
