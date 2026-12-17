<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SseReader
{
    public const string DONE = '[DONE]';

    private string $buffer = '';

    public function __construct(
        private readonly HttpClientInterface $http,
        public readonly ResponseInterface $response,
    ) {
    }

    /**
     * @param (\Closure(array{id: ?string, data: string}): bool)|null $stop
     *
     * @return list<array{id: ?string, data: string}> the events read by this call, up to [DONE] or the first that stops it
     */
    public function read(?\Closure $stop = null): array
    {
        $read = [];
        foreach ($this->http->stream($this->response, 30) as $chunk) {
            if ($chunk->isTimeout()) {
                throw new \RuntimeException('The stream stalled.');
            }
            $this->buffer .= $chunk->getContent();
            while (false !== $end = strpos($this->buffer, "\n\n")) {
                $event = self::parse(substr($this->buffer, 0, $end));
                $this->buffer = substr($this->buffer, $end + 2);
                if (null === $event) {
                    continue;
                }
                $read[] = $event;
                if (self::DONE === $event['data'] || (null !== $stop && $stop($event))) {
                    return $read;
                }
            }
        }

        return $read;
    }

    /**
     * @param list<array{id: ?string, data: string}> $events
     *
     * @return list<array<string, mixed>>
     */
    public static function parts(array $events): array
    {
        $parts = [];
        foreach ($events as $event) {
            if (self::DONE !== $event['data']) {
                $part = json_decode($event['data'], true, flags: \JSON_THROW_ON_ERROR);
                \assert(\is_array($part));
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /** @return array{id: ?string, data: string}|null */
    private static function parse(string $block): ?array
    {
        $id = null;
        $data = null;
        foreach (explode("\n", $block) as $line) {
            if (str_starts_with($line, 'id: ')) {
                $id = substr($line, 4);
            } elseif (str_starts_with($line, 'data: ')) {
                $data = substr($line, 6);
            }
        }

        return null === $data ? null : ['id' => $id, 'data' => $data];
    }
}
