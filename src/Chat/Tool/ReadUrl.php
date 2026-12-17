<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

/** The API call a read made, without its paging, for the chat's page to link to. */
final class ReadUrl
{
    /** @param array<array-key, mixed> $params */
    public static function of(string $path, array $params = []): string
    {
        $pairs = self::pairs(array_diff_key($params, array_flip(ResourceCatalog::PAGING_PARAMS)));

        return [] === $pairs ? $path : $path.'?'.implode('&', $pairs);
    }

    /**
     * Keys keep readable brackets, the API's own grammar (groupBy[], visitedAt[gte]); values are
     * always encoded, brackets included.
     *
     * @param array<array-key, mixed> $params
     *
     * @return list<string>
     */
    private static function pairs(array $params, ?string $prefix = null): array
    {
        $pairs = [];
        foreach ($params as $key => $value) {
            $name = null === $prefix ? rawurlencode((string) $key) : $prefix.'['.(array_is_list($params) ? '' : rawurlencode((string) $key)).']';
            if (\is_array($value)) {
                $pairs = [...$pairs, ...self::pairs($value, $name)];
            } elseif (null !== $value) {
                $pairs[] = $name.'='.rawurlencode(\is_bool($value) ? (string) (int) $value : (string) $value);
            }
        }

        return $pairs;
    }
}
