<?php

namespace Mibtech\FoundryBundle\Chat\Serializer;

use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Shows each proposal card of a message with what became of it, read now. */
final class ConversationMessageNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const string SKIP = 'mibtech_foundry.conversation_message_skip';

    public function __construct(
        private readonly ChatProposals $proposals,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $context[self::SKIP] = spl_object_id($data);
        $normalized = $this->normalizer->normalize($data, $format, $context);
        if (\is_array($normalized) && \is_array($normalized['parts'] ?? null)) {
            $normalized['parts'] = $this->proposals->withStatus(array_values($normalized['parts']));
        }

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ConversationMessage && ($context[self::SKIP] ?? null) !== spl_object_id($data);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [ConversationMessage::class => false];
    }
}
