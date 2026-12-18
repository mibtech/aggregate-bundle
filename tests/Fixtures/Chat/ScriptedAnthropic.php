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

    /** A one-pixel PNG, as a file the model's code creates. */
    public const string CHART_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public const string CHART_FILE = 'file_chart';

    public const string BIG_FILE = 'file_big';

    /** A file whose deletion fails; a deleted file the API no longer has is file_gone. */
    public const string STUCK_FILE = 'file_stuck';

    public static function deletedLog(): string
    {
        return sys_get_temp_dir().'/scripted-anthropic-deleted.log';
    }

    private static int $busyCalls = 0;

    private static int $uploads = 0;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, '/v1/files')) {
            return self::files($request->getMethod(), $path);
        }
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

    /** Anthropic's Files API: an upload gets a new id; the model's chart can be read back. */
    private static function files(string $method, string $path): ResponseInterface
    {
        $json = static fn (array $body): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
        $metadata = static fn (string $id, string $filename, string $mimeType, int $size, bool $downloadable): array => [
            'id' => $id, 'type' => 'file', 'filename' => $filename, 'mime_type' => $mimeType, 'size_bytes' => $size, 'created_at' => '2026-12-18T10:00:00Z', 'downloadable' => $downloadable,
        ];

        return match (true) {
            'POST' === $method => $json($metadata('file_up_'.++self::$uploads, 'upload', 'application/octet-stream', 1, false)),
            'DELETE' === $method && str_ends_with($path, self::STUCK_FILE) => new Response(500, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Scripted failure.']], \JSON_THROW_ON_ERROR)),
            'DELETE' === $method && str_ends_with($path, 'file_gone') => new Response(404, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'No such file.']], \JSON_THROW_ON_ERROR)),
            'DELETE' === $method => false !== file_put_contents(self::deletedLog(), basename($path)."\n", \FILE_APPEND) ? $json(['id' => basename($path), 'type' => 'file_deleted']) : $json([]),
            '/v1/files/'.self::BIG_FILE === $path => $json($metadata(self::BIG_FILE, 'huge.csv', 'text/csv', 11 * 1024 * 1024, true)),
            '/v1/files/'.self::CHART_FILE === $path => $json($metadata(self::CHART_FILE, 'chart.png', 'image/png', \strlen((string) base64_decode(self::CHART_PNG, true)), true)),
            '/v1/files/'.self::CHART_FILE.'/content' === $path => new Response(200, ['Content-Type' => 'application/octet-stream'], (string) base64_decode(self::CHART_PNG, true)),
            default => new Response(404, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'No such file.']], \JSON_THROW_ON_ERROR)),
        };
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
            'files' => self::stream($body, [['text', self::blocksSent($messages)]]),
            'chart' => \in_array(['type' => 'code_execution_20260521', 'name' => 'code_execution'], $body['tools'] ?? [], true)
                ? self::stream($body, [
                    ['server', 'srvtoolu_chart', 'bash_code_execution', ['command' => 'python chart.py']],
                    ['block', ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_chart', 'content' => [
                        'type' => 'bash_code_execution_result', 'stdout' => '', 'stderr' => '', 'return_code' => 0,
                        'content' => [['type' => 'bash_code_execution_output', 'file_id' => self::CHART_FILE]],
                    ]]],
                    ['text', 'Here is the chart.'.('container_chart' === ($body['container'] ?? null) ? ' In container_chart.' : '')],
                ], container: ['id' => 'container_chart', 'expires_at' => '2099-01-01T00:00:00Z'])
                : self::stream($body, [['text', 'No code execution.']]),
            'failedrun' => self::stream($body, [
                ['server', 'srvtoolu_failed', 'bash_code_execution', ['command' => 'python slow.py']],
                ['block', ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_failed', 'content' => ['type' => 'bash_code_execution_tool_result_error', 'error_code' => 'execution_time_exceeded']]],
                ['text', 'It timed out.'],
            ]),
            // A run cut at the output limit, then a call to the client's tool.
            'cutrun' => ChatStream::GO_ON === $last['content']
                ? self::stream($body, [['tool', 'call_pick', 'pick_color', ['palette' => new \stdClass()]]], 'tool_use')
                : self::stream($body, [['server', 'srvtoolu_cut', 'bash_code_execution', ['command' => 'python long.py']]], 'max_tokens'),
            'loudrun' => self::stream($body, [
                ['server', 'srvtoolu_loud', 'bash_code_execution', ['command' => 'python loud.py']],
                ['block', ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_loud', 'content' => [
                    'type' => 'bash_code_execution_result', 'stdout' => str_repeat('é', 3000), 'stderr' => 'warning', 'return_code' => 0, 'content' => [],
                ]]],
                ['text', 'Printed.'],
            ]),
            'bigchart' => self::stream($body, [
                ['block', ['type' => 'server_tool_use', 'id' => 'srvtoolu_big', 'name' => 'bash_code_execution', 'input' => ['command' => 'python big.py']]],
                ['block', ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_big', 'content' => [
                    'type' => 'bash_code_execution_result', 'stdout' => '', 'stderr' => '', 'return_code' => 0,
                    'content' => [['type' => 'bash_code_execution_output', 'file_id' => self::BIG_FILE]],
                ]]],
                ['text', 'Too big.'],
            ]),
            'pausedchart' => 'assistant' === $last['role']
                ? self::stream($body, [['text', 'container_chart' === ($body['container'] ?? null) ? 'Went on in container_chart.' : 'Went on in a new container.']])
                : self::stream($body, [['text', 'Running. ']], 'pause_turn', container: ['id' => 'container_chart', 'expires_at' => '2099-01-01T00:00:00Z']),
            'expired' => 'container_gone' === ($body['container'] ?? null)
                ? new Response(400, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Container container_gone has expired.']], \JSON_THROW_ON_ERROR))
                : self::stream($body, [['text', null === ($body['container'] ?? null) ? 'In a new container.' : 'In an old container.']]),
            'cite' => null === self::documentOf($messages)
                ? self::stream($body, [['text', 'No document.']])
                : self::stream($body, [
                    ['text', 'The total is 42.'],
                    ['citation', ['type' => 'page_location', 'cited_text' => 'Total: 42', 'document_index' => 0, 'document_title' => 'report.pdf', 'start_page_number' => 2, 'end_page_number' => 3, 'file_id' => self::documentOf($messages)]],
                    ['text', ' Done.'],
                ]),
            'search' => self::WEB_TOOLS === array_values(array_filter($body['tools'] ?? [], static fn (array $tool): bool => str_starts_with((string) ($tool['type'] ?? ''), 'web_')))
                ? self::stream($body, [
                    ['block', ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => $argument]]],
                    ['block', ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                        ['type' => 'web_search_result', 'url' => 'https://example.com/a', 'title' => 'Page A', 'encrypted_content' => 'e1', 'page_age' => null],
                        ['type' => 'web_search_result', 'url' => 'https://example.com/b', 'title' => 'Page B', 'encrypted_content' => 'e2', 'page_age' => null],
                    ]]],
                    ['text', 'Found.'],
                ])
                : self::stream($body, [['text', 'No web search.']]),
            'fetch' => self::stream($body, [
                ['block', ['type' => 'server_tool_use', 'id' => 'srvtoolu_fetch', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/hours']]],
                ['block', ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_fetch', 'content' => [
                    'type' => 'web_fetch_result', 'url' => 'https://example.com/hours', 'retrieved_at' => '2026-12-18T10:00:00Z',
                    'content' => ['type' => 'document', 'title' => 'Hours', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'Open from 9 to 5.']],
                ]]],
                ['text', 'Fetched.'],
            ]),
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

    /**
     * Each file block of the questions sent, in order: a later turn shows the earlier files went back.
     *
     * @param list<array{role: string, content: mixed}> $messages
     */
    private static function blocksSent(array $messages): string
    {
        $blocks = [];
        foreach ($messages as $message) {
            foreach ('user' === $message['role'] && \is_array($message['content']) ? $message['content'] : [] as $block) {
                $fileId = $block['source']['file_id'] ?? $block['file_id'] ?? null;
                if (\is_string($fileId)) {
                    $blocks[] = $block['type'].':'.$fileId.(true === ($block['citations']['enabled'] ?? null) ? ':cited' : '');
                }
            }
        }

        return implode(',', $blocks);
    }

    /** @param list<array{role: string, content: mixed}> $messages */
    private static function documentOf(array $messages): ?string
    {
        foreach ($messages as $message) {
            foreach ('user' === $message['role'] && \is_array($message['content']) ? $message['content'] : [] as $block) {
                if ('document' === ($block['type'] ?? null)) {
                    return $block['source']['file_id'];
                }
            }
        }

        return null;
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
            $text = \is_array($message['content']) ? self::questionText($message['content']) : $message['content'];
            if ('user' === $message['role'] && \is_string($text) && ChatStream::GO_ON !== $text) {
                $lines = explode("\n", $text);

                return explode(' ', (string) end($lines), 2);
            }
        }

        return [''];
    }

    /**
     * The text of a question sent with files; null for tool results.
     *
     * @param list<mixed> $content
     */
    private static function questionText(array $content): ?string
    {
        $last = end($content);

        return \is_array($last) && 'text' === ($last['type'] ?? null) && 1 < \count($content) ? (string) $last['text'] : null;
    }

    /**
     * @param array{model: string}                                                                                                                                                       $body
     * @param list<array{0: 'text'|'thinking', 1: string}|array{0: 'tool'|'server', 1: string, 2: string, 3: array<mixed>|object}|array{0: 'block'|'citation', 1: array<string, mixed>}> $items
     * @param array{id: string, expires_at: string}|null                                                                                                                                 $container
     */
    private static function stream(array $body, array $items, string $stopReason = 'end_turn', int $pauseMicroseconds = 0, ?string $error = null, int $inputTokens = 100, ?array $container = null): ResponseInterface
    {
        $events = [['message_start', ['message' => [
            'id' => 'msg_scripted', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'], 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => 1],
        ]]]];
        $index = -1;
        $open = null;
        foreach ($items as $item) {
            if ('citation' === $item[0]) {
                $events[] = ['content_block_delta', ['index' => $index, 'delta' => ['type' => 'citations_delta', 'citation' => $item[1]]]];

                continue;
            }
            if ('server' === $item[0]) {
                // A server tool's call starts empty, its input following in deltas.
                if (null !== $open) {
                    $events = [...$events, ...self::blockStop($open, $index)];
                }
                $open = null;
                $json = json_encode($item[3], \JSON_THROW_ON_ERROR);
                $events[] = ['content_block_start', ['index' => ++$index, 'content_block' => ['type' => 'server_tool_use', 'id' => $item[1], 'name' => $item[2], 'input' => new \stdClass()]]];
                $events[] = ['content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '']]];
                foreach (str_split($json, 8) as $chunk) {
                    $events[] = ['content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $chunk]]];
                }
                $events[] = ['content_block_stop', ['index' => $index]];

                continue;
            }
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
            $events[] = ['message_delta', ['delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null, 'container' => $container], 'usage' => ['output_tokens' => 10]]];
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
