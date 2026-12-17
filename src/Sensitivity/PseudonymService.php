<?php

namespace Mibtech\FoundryBundle\Sensitivity;

final readonly class PseudonymService
{
    public const string PREFIX = 'psu_';

    private const int HMAC_BLOCK_SIZE = 64;

    public function __construct(
        private ?string $key,
    ) {
    }

    public function pseudonymize(string $value): string
    {
        $hash = hash_hmac('sha256', $value, $this->key(), binary: true);
        $token = rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');

        return self::PREFIX.substr($token, 0, 12);
    }

    /**
     * The same pseudonym computed by Postgres, so a filter can match the value a caller was served.
     * HMAC-SHA256 unrolled onto the built-in sha256(): the two padded keys travel as bytea parameters
     * and the column is matched without any extension.
     *
     * @return array{sql: string, parameters: array{string, string}} the expression over $column and the
     *                                                               values of :$innerKeyParam and :$outerKeyParam
     */
    public function sqlPseudonym(string $column, string $innerKeyParam, string $outerKeyParam): array
    {
        $key = \strlen($this->key()) > self::HMAC_BLOCK_SIZE ? hash('sha256', $this->key(), binary: true) : $this->key();
        $key = str_pad($key, self::HMAC_BLOCK_SIZE, "\0");
        $inner = $key ^ str_repeat("\x36", self::HMAC_BLOCK_SIZE);
        $outer = $key ^ str_repeat("\x5c", self::HMAC_BLOCK_SIZE);

        return [
            'sql' => \sprintf(
                "'%s' || left(translate(encode(sha256(:%s::bytea || sha256(:%s::bytea || convert_to(%s, 'UTF8'))), 'base64'), '+/', '-_'), 12)",
                self::PREFIX,
                $outerKeyParam,
                $innerKeyParam,
                $column,
            ),
            'parameters' => [$inner, $outer],
        ];
    }

    /** Checked on use, not at construction: a cache warmup runs without the real key. */
    private function key(): string
    {
        if (null === $this->key || '' === $this->key) {
            throw new \RuntimeException('FOUNDRY_PSEUDONYM_KEY (mibtech_foundry.pseudonym_key) must be set (generate one with `openssl rand -hex 32`). Changing it changes every pseudonym.');
        }

        return $this->key;
    }
}
