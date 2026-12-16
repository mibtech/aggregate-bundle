<?php

namespace Mibtech\FoundryBundle\Aggregate\Serializer;

use Mibtech\FoundryBundle\Aggregate\AggregatePage;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** The framework writes member, totalItems and view; this adds the totals of a grouped call. */
final class AggregatePageNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const string ALREADY_CALLED = self::class;

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        \assert($data instanceof AggregatePage);
        $context[self::ALREADY_CALLED] = true;

        $normalized = $this->normalizer->normalize($data, $format, $context);
        if (null === $data->totals || !\is_array($normalized)) {
            return $normalized;
        }
        $totals = $this->normalizer->normalize($data->totals, $format, $context);
        if (\is_array($totals)) {
            unset($totals['@type']);
            $normalized['totals'] = $totals;
        }

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return !isset($context[self::ALREADY_CALLED]) && $data instanceof AggregatePage;
    }

    /** @return array<class-string|'*'|'object'|string, bool|null> */
    public function getSupportedTypes(?string $format): array
    {
        return [AggregatePage::class => false];
    }
}
