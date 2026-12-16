<?php

namespace Mibtech\FoundryBundle\Aggregate\Serializer;

use Mibtech\FoundryBundle\Aggregate\AggregateRow;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\String\UnicodeString;

final class AggregateRowNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const array OUTER_ONLY = ['groups', 'resource_class', 'operation', 'operation_name', 'root_operation', 'root_operation_name', 'iri', 'item_uri_template'];

    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        \assert($data instanceof AggregateRow);

        $normalized = ['@type' => 'Aggregate'];
        foreach ($data->keys as $field => $value) {
            $normalized[$field] = \is_object($value) ? $this->reference($value, $format, $context) : $value;
        }
        $normalized['count'] = $data->count;

        return $normalized + $data->functions;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AggregateRow;
    }

    /** @return array<class-string|'*'|'object'|string, bool|null> */
    public function getSupportedTypes(?string $format): array
    {
        return [AggregateRow::class => true];
    }

    /**
     * The serialization group a related record is shown with, `customer_group:ref` for CustomerGroup.
     *
     * @param class-string $class
     */
    public static function referenceGroup(string $class): string
    {
        return new UnicodeString(new \ReflectionClass($class)->getShortName())->snake()->toString().':ref';
    }

    /** @param array<string, mixed> $context */
    private function reference(object $entity, ?string $format, array $context): mixed
    {
        return $this->normalizer->normalize($entity, $format, ['groups' => [self::referenceGroup($entity::class)]] + array_diff_key($context, array_flip(self::OUTER_ONLY)));
    }
}
