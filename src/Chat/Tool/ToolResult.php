<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

/** What the model reads is the text; the structured result and the metadata are for the chat's own record and its page. */
final readonly class ToolResult
{
    public const string READ_META = 'read';

    public const string DECLINED_META = 'declined';

    public const string PROPOSAL_META = 'proposal';

    /**
     * @param array<string, mixed>|null $structured
     * @param array<string, mixed>      $meta
     */
    private function __construct(
        public string $text,
        public bool $isError,
        public ?array $structured,
        public array $meta,
    ) {
    }

    /** @param array<string, mixed> $structured */
    public static function of(array $structured): self
    {
        return new self(self::text($structured), false, $structured, []);
    }

    /**
     * A data read, which says in its metadata which API call it made, so a page links to it
     * without guessing from the payload.
     *
     * @param array<string, mixed> $structured
     */
    public static function read(array $structured, string $resource, string $url): self
    {
        return new self(self::text($structured), false, $structured, [self::READ_META => ['resource' => $resource, 'url' => $url]]);
    }

    /**
     * A proposed write, which carries in its metadata the card the chat's page shows for the person to apply.
     *
     * @param array<string, mixed> $structured
     * @param array<string, mixed> $card
     */
    public static function proposed(array $structured, array $card): self
    {
        return new self(self::text($structured), false, $structured, [self::PROPOSAL_META => $card]);
    }

    /** @param array<string, string> $context */
    public static function declined(string $message, string $reason, array $context = []): self
    {
        return new self($message, true, null, [self::DECLINED_META => ['reason' => $reason] + $context]);
    }

    /** @param array<string, mixed> $structured */
    private static function text(array $structured): string
    {
        return json_encode($structured, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }
}
