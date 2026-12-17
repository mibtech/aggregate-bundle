<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

/**
 * Rows without the JSON-LD bookkeeping the model cannot use: the type and context of every object,
 * and the generated identifier of an object that cannot be fetched. A real @id stays, since
 * get_item follows it.
 */
final class LeanRows
{
    private const string GENERATED_ID_PREFIX = '/.well-known/genid/';

    /**
     * @param array<array-key, mixed> $rows
     *
     * @return array<array-key, mixed>
     */
    public static function of(array $rows): array
    {
        $lean = [];
        foreach ($rows as $key => $value) {
            if ('@type' === $key || '@context' === $key || ('@id' === $key && (!\is_string($value) || str_starts_with($value, self::GENERATED_ID_PREFIX)))) {
                continue;
            }
            $lean[$key] = \is_array($value) ? self::of($value) : $value;
        }

        return $lean;
    }
}
