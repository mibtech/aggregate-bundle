<?php

namespace Mibtech\FoundryBundle\Sensitivity\Serializer;

use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\SensitivityApplier;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class SensitivityNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /** Set only for a person reading through the API; any other context gets the treatments. */
    public const string DIRECT_CALLER = 'mibtech_foundry.direct_caller';

    private const string SKIP = 'mibtech_foundry.sensitivity_skip';

    public function __construct(
        private readonly SensitivityApplier $applier,
        private readonly SensitiveFieldResolver $resolver,
        private readonly ?NameConverterInterface $nameConverter = null,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): \ArrayObject|array|string|int|float|bool|null
    {
        $context[self::SKIP] = spl_object_id($data);
        $normalized = $this->normalizer->normalize($data, $format, $context);

        if (!\is_array($normalized) || !\is_object($data)) {
            return $normalized;
        }

        foreach ($this->resolver->forClass($data::class) as $property => $treatment) {
            $key = $this->nameConverter?->normalize($property, $data::class, $format, $context) ?? $property;
            if (!\array_key_exists($key, $normalized)) {
                continue;
            }

            if (Treatment::Hidden === $treatment) {
                unset($normalized[$key]);
                continue;
            }

            $normalized[$key] = $this->applier->apply($normalized[$key], $treatment);
        }

        return $normalized;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        // Only the object being treated is skipped: a nested object must still get its own treatment.
        return \is_object($data)
            && ($context[self::SKIP] ?? null) !== spl_object_id($data)
            && true !== ($context[self::DIRECT_CALLER] ?? false)
            && [] !== $this->resolver->forClass($data::class);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }
}
