<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Chat;

use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Chat\Claude;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Anthropic's Messages API as the SDK reaches it over HTTP, scripted: the scenario is the last line
 * of the person's latest question, the lines above being the context the chat adds.
 */
final class ScriptedAnthropic implements ClientInterface
{
    public const string CHAT_MODEL = 'test-chat';

    public const string TITLE_MODEL = 'test-title';

    public const string TITLE = 'Scripted title';

    /** The web tools as the chat must declare them: few uses, and no address taken from what the chat's own tools read. */
    private const array WEB_TOOLS = [
        ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 5],
        ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'max_uses' => 5, 'url_sources' => ['client_tool_results' => ['type' => 'none']]],
    ];

    private static int $busyCalls = 0;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $raw = (string) $request->getBody();
        /** @var array{model: string, system?: string, messages: list<array{role: string, content: mixed}>, thinking?: array<string, mixed>, tools?: list<array<string, mixed>>, output_config?: array{effort?: string}, stream?: bool} $body */
        $body = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        if (!($body['stream'] ?? false)) {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_title', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => match (true) {
                    // At a higher effort, the thinking would take the whole output.
                    'low' !== ($body['output_config']['effort'] ?? null) => [],
                    self::TITLE_MODEL === $body['model'] => [['type' => 'text', 'text' => self::TITLE]],
                    // A summary call that comes back without text.
                    str_contains($raw, 'unsummarized') => [],
                    default => [['type' => 'text', 'text' => 'A summary.']],
                },
                'stop_reason' => 'low' === ($body['output_config']['effort'] ?? null) ? 'end_turn' : 'max_tokens', 'stop_sequence' => null, 'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
            ], \JSON_THROW_ON_ERROR));
        }

        return self::answer($body, $raw);
    }

    /** @param array{model: string, system?: string, messages: list<array{role: string, content: mixed}>, thinking?: array<string, mixed>, tools?: list<array<string, mixed>>} $body */
    private static function answer(array $body, string $raw): ResponseInterface
    {
        $messages = $body['messages'];
        $last = end($messages);
        [$scenario, $argument] = self::scenarioOf($messages) + [1 => ''];
        $toolResult = \is_array($last['content']) ? self::toolResultOf($last['content']) : null;
        if (null !== $toolResult) {
            return match ($scenario) {
                'steps' => self::stream($body, array_map(static fn (int $i): array => ['text', "w$i "], range(1, 20)), pauseMicroseconds: 100_000),
                'signed' => self::stream($body, [['text', self::sentBackUnchanged($raw) ? 'kept' : 'lost']]),
                default => self::stream($body, [['text', $scenario.': '], ['text', $toolResult]]),
            };
        }

        return match ($scenario) {
            'hello' => self::stream($body, [['text', 'Hello'], ['text', ' there.']]),
            'asker' => self::stream($body, [['text', $body['system'] ?? '']]),
            // A long answer, and usage as large as what the request sends: four bytes a token.
            'long' => self::stream($body, [['text', str_repeat('A long answer. ', 200)]], inputTokens: intdiv(\strlen($raw), 4)),
            'read' => self::stream($body, [['tool', 'call_read', 'get_item', ['iri' => $argument]]], 'tool_use'),
            'filter' => self::stream($body, [['tool', 'call_filter', 'query_collection', ['resource' => 'contacts', 'params' => ['email' => $argument]]]], 'tool_use'),
            'propose' => self::stream($body, [['tool', 'call_propose', 'propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => $argument]]]], 'tool_use'),
            'steps' => self::stream($body, [['tool', 'call_list', 'list_resources', new \stdClass()]], 'tool_use'),
            'busy' => 0 === self::$busyCalls++
                ? self::stream($body, [['thinking', 'Waiting.']], error: 'rate_limit_error')
                : self::stream($body, [['thinking', 'Waiting.'], ['text', 'Ready.']]),
            'thinkcut' => self::goOns($messages) < 2
                ? self::stream($body, [['thinking', 'Still thinking. ']], 'max_tokens')
                : self::stream($body, [['text', 'Done.']]),
            'think' => Claude::THINKING === array_intersect_key($body['thinking'] ?? [], Claude::THINKING)
                ? self::stream($body, [['thinking', 'Looking '], ['thinking', 'at it.'], ['text', 'Done.']])
                : self::stream($body, [['text', 'No reasoning was asked for.']]),
            'pick' => self::stream($body, [['tool', 'call_pick', 'pick_color', ['palette' => new \stdClass()]]], 'tool_use'),
            'signed' => self::stream($body, [['thinking', 'Listing.'], ['tool', 'call_signed', 'query_collection', ['resource' => 'contacts', 'params' => new \stdClass()]]], 'tool_use'),
            'replayed' => self::stream($body, [['text', self::sentBackUnchanged($raw) ? 'kept' : 'lost']]),
            'search' => self::WEB_TOOLS === \array_slice($body['tools'] ?? [], -2)
                ? self::stream($body, [
                    ['block', ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => $argument]]],
                    ['block', ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                        ['type' => 'web_search_result', 'url' => 'https://example.com/a', 'title' => 'Page A', 'encrypted_content' => 'e1', 'page_age' => null],
                        ['type' => 'web_search_result', 'url' => 'https://example.com/b', 'title' => 'Page B', 'encrypted_content' => 'e2', 'page_age' => null],
                    ]]],
                    ['text', 'Found.'],
                ])
                : self::stream($body, [['text', 'No web search.']]),
            'cleared' => self::stream($body, [['text', str_contains($raw, '"content":{"type":"web_search_tool_result_error","error_code":"unavailable"}') && !str_contains($raw, 'example.com/a') ? 'cleared' : 'kept']]),
            'paused' => self::stream($body, [['text', 'Searching. ']], 'pause_turn'),
            'slow' => self::stream($body, array_map(static fn (int $i): array => ['text', "w$i "], range(1, 40)), pauseMicroseconds: 100_000),
            'cut' => ['role' => 'user', 'content' => ChatStream::GO_ON] === $last
                ? self::stream($body, [['text', ' and the end.']])
                : self::stream($body, [['text', 'The start']], 'max_tokens'),
            default => self::stream($body, [['text', 'Unknown scenario.']]),
        };
    }

    /** The thinking block and the tool input the scenario "signed" wrote, an empty object in it, come back as they were written. */
    private static function sentBackUnchanged(string $raw): bool
    {
        $signed = false;
        $emptyInput = false;
        foreach (json_decode($raw, flags: \JSON_THROW_ON_ERROR)->messages as $message) {
            foreach (\is_array($message->content) ? $message->content : [] as $block) {
                $signed = $signed || ('thinking' === $block->type && 'Listing.' === $block->thinking && 'scripted-signature' === $block->signature);
                $emptyInput = $emptyInput || ('tool_use' === $block->type && 'call_signed' === $block->id && $block->input->params instanceof \stdClass && [] === (array) $block->input->params);
            }
        }

        return $signed && $emptyInput;
    }

    /** @param list<mixed> $content */
    private static function toolResultOf(array $content): ?string
    {
        foreach ($content as $block) {
            if (\is_array($block) && 'tool_result' === ($block['type'] ?? null)) {
                return (string) $block['content'];
            }
        }

        return null;
    }

    /** @param list<array{role: string, content: mixed}> $messages */
    private static function goOns(array $messages): int
    {
        return \count(array_filter($messages, static fn (array $message): bool => ChatStream::GO_ON === $message['content']));
    }

    /**
     * @param list<array{role: string, content: mixed}> $messages
     *
     * @return array{0: string, 1?: string}
     */
    private static function scenarioOf(array $messages): array
    {
        foreach (array_reverse($messages) as $message) {
            if ('user' === $message['role'] && \is_string($message['content']) && ChatStream::GO_ON !== $message['content']) {
                $lines = explode("\n", $message['content']);

                return explode(' ', (string) end($lines), 2);
            }
        }

        return [''];
    }

    /**
     * @param array{model: string}                                                                                                                                   $body
     * @param list<array{0: 'text'|'thinking', 1: string}|array{0: 'tool', 1: string, 2: string, 3: array<mixed>|object}|array{0: 'block', 1: array<string, mixed>}> $items
     */
    private static function stream(array $body, array $items, string $stopReason = 'end_turn', int $pauseMicroseconds = 0, ?string $error = null, int $inputTokens = 100): ResponseInterface
    {
        $events = [['message_start', ['message' => [
            'id' => 'msg_scripted', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => 1],
        ]]]];
        $index = -1;
        $open = null;
        foreach ($items as $item) {
            if ('block' === $item[0]) {
                if (null !== $open) {
                    $events = [...$events, ...self::blockStop($open, $index)];
                }
                $open = null;
                $events[] = ['content_block_start', ['index' => ++$index, 'content_block' => $item[1]]];
                $events[] = ['content_block_stop', ['index' => $index]];

                continue;
            }
            if ($open !== $item[0] || 'tool' === $item[0]) {
                if (null !== $open) {
                    $events = [...$events, ...self::blockStop($open, $index)];
                }
                $open = $item[0];
                $events[] = ['content_block_start', ['index' => ++$index, 'content_block' => match ($item[0]) {
                    'text' => ['type' => 'text', 'text' => ''],
                    'thinking' => ['type' => 'thinking', 'thinking' => '', 'signature' => ''],
                    'tool' => ['type' => 'tool_use', 'id' => $item[1], 'name' => $item[2], 'input' => new \stdClass()],
                }]];
            }
            $events[] = ['content_block_delta', ['index' => $index, 'delta' => match ($item[0]) {
                'text' => ['type' => 'text_delta', 'text' => $item[1]],
                'thinking' => ['type' => 'thinking_delta', 'thinking' => $item[1]],
                'tool' => ['type' => 'input_json_delta', 'partial_json' => json_encode($item[3], \JSON_THROW_ON_ERROR)],
            }], $pauseMicroseconds];
        }
        if (null !== $error) {
            $events[] = ['error', ['error' => ['type' => $error, 'message' => 'Scripted '.$error.'.']]];
        } else {
            if (null !== $open) {
                $events = [...$events, ...self::blockStop($open, $index)];
            }
            $events[] = ['message_delta', ['delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 10]]];
            $events[] = ['message_stop', []];
        }

        return new Response(200, ['Content-Type' => 'text/event-stream'], new ScriptedBody((static function () use ($events): \Generator {
            foreach ($events as $event) {
                usleep($event[2] ?? 0);
                yield 'event: '.$event[0]."\ndata: ".json_encode(['type' => $event[0], ...$event[1]], \JSON_THROW_ON_ERROR)."\n\n";
            }
        })()));
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private static function blockStop(string $kind, int $index): array
    {
        return [
            ...('thinking' === $kind ? [['content_block_delta', ['index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => 'scripted-signature']]]] : []),
            ['content_block_stop', ['index' => $index]],
        ];
    }
}
