<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use ApiPlatform\Metadata\HttpOperation;

/**
 * One write the API offers, as the chat names and describes it: derived from the operation's
 * metadata, never declared by hand.
 */
final readonly class WriteOperation
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string ACTION = 'action';
    public const string DELETE = 'delete';

    /**
     * @param class-string $class
     * @param list<string> $pathFields
     */
    public function __construct(
        public string $name,
        public string $resource,
        public string $operation,
        public string $kind,
        public string $class,
        public HttpOperation $http,
        public string $uriTemplate,
        public array $pathFields,
    ) {
    }

    public function purpose(): ?string
    {
        return $this->http->getDescription();
    }

    /** The whole record is sent, so a field the record needs must be in the payload. */
    public function sendsWholeRecord(): bool
    {
        return self::UPDATE !== $this->kind;
    }
}
