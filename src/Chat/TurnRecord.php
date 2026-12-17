<?php

namespace Mibtech\FoundryBundle\Chat;

use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Serializer\MessageNormalizer;
use Symfony\Component\Serializer\Serializer;

final class TurnRecord
{
    private readonly Serializer $serializer;

    public function __construct()
    {
        $this->serializer = new Serializer([new MessageNormalizer()]);
    }

    /**
     * @param list<MessageInterface> $messages
     *
     * @return list<array<string, mixed>>
     */
    public function record(array $messages): array
    {
        return array_map(function (MessageInterface $message): array {
            $normalized = $this->serializer->normalize($message);
            \assert(\is_array($normalized));

            return $normalized;
        }, $messages);
    }

    /**
     * @param list<array<string, mixed>> $record
     *
     * @return list<MessageInterface>
     */
    public function messages(array $record): array
    {
        return array_map(fn (array $message): MessageInterface => $this->serializer->denormalize($message, MessageInterface::class), $record);
    }
}
