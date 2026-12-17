<?php

namespace Mibtech\FoundryBundle\Chat;

/**
 * Each content is kept as its JSON text: decoded by the column, an empty tool input would come back
 * as a list, and the replayed turn would differ from the one its thinking blocks were signed for.
 */
final class TurnRecord
{
    /**
     * @param list<array{role: string, content: mixed}> $messages
     *
     * @return list<array{role: string, content: string}>
     */
    public function record(array $messages): array
    {
        return array_map(static fn (array $message): array => [
            'role' => $message['role'],
            'content' => json_encode($message['content'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR),
        ], $messages);
    }

    /**
     * @param list<array<string, mixed>> $record
     *
     * @return list<array{role: string, content: mixed}> none for a record of another shape
     */
    public function messages(array $record): array
    {
        $messages = [];
        foreach ($record as $message) {
            if (!\is_string($message['role'] ?? null) || !\is_string($message['content'] ?? null)) {
                return [];
            }
            $messages[] = ['role' => $message['role'], 'content' => self::decode($message['content'])];
        }

        return $messages;
    }

    public static function wire(mixed $value): mixed
    {
        return self::decode(json_encode($value, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
    }

    private static function decode(string $json): mixed
    {
        return self::arrays(json_decode($json, flags: \JSON_THROW_ON_ERROR));
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = (array) $value;
            if ([] === $properties || array_is_list($properties)) {
                return $value;
            }
            $value = $properties;
        }

        return \is_array($value) ? array_map(self::arrays(...), $value) : $value;
    }
}
