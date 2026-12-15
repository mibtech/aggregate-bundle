<?php

namespace Mibtech\AggregateBundle\Aggregate;

use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;

final readonly class ServedFields
{
    public function __construct(private ClassMetadataFactoryInterface $metadata)
    {
    }

    /**
     * @param class-string $class
     * @param list<string> $groups every field when empty
     *
     * @return list<string>
     */
    public function of(string $class, array $groups): array
    {
        $served = [];
        foreach ($this->metadata->getMetadataFor($class)->getAttributesMetadata() as $attribute) {
            if ($attribute->isIgnored() || ([] !== $groups && [] === array_intersect($attribute->getGroups(), $groups))) {
                continue;
            }
            $served[] = $attribute->getSerializedName() ?? $attribute->getName();
        }

        return array_values(array_unique($served));
    }
}
