<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\Operation;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * What a served field holds, in the terms the model needs to read a row or write a filter: its
 * kind, the list a relation points to, the values of an enum, and the treatment it carries.
 */
final readonly class FieldDescriber
{
    private const array NOTES = [
        Treatment::Pseudonymize->value => 'pseudonymized: a stable stand-in, not the real value; filter with it',
    ];

    public function __construct(
        private ClassMetadataFactoryInterface $serializerMetadata,
        private PropertyTypeExtractorInterface $types,
        private SensitiveFieldResolver $sensitivity,
        private ResourceCatalog $catalog,
        private ManagerRegistry $doctrine,
    ) {
    }

    /**
     * @param class-string $class
     *
     * @return array<string, array{name: string, type: string, to?: string, values?: list<int|string>, note?: string}> the fields the operation serves, by served name
     */
    public function of(string $class, Operation $operation): array
    {
        $groups = array_map(strval(...), (array) ($operation->getNormalizationContext()['groups'] ?? []));
        $treatments = $this->sensitivity->forClass($class);

        $fields = [];
        foreach ($this->serializerMetadata->getMetadataFor($class)->getAttributesMetadata() as $attribute) {
            $treatment = $treatments[$attribute->getName()] ?? null;
            if ($attribute->isIgnored() || Treatment::Hidden === $treatment || ([] !== $groups && [] === array_intersect($attribute->getGroups(), $groups))) {
                continue;
            }

            $name = $attribute->getSerializedName() ?? $attribute->getName();
            $fields[$name] = ['name' => $name] + $this->kind($class, $attribute->getName());
            if (null !== $treatment) {
                $fields[$name]['note'] = self::NOTES[$treatment->value];
            }
        }

        return $fields;
    }

    /**
     * @param class-string $class
     *
     * @return array{type: string, to?: string, values?: list<int|string>}
     */
    private function kind(string $class, string $property): array
    {
        $type = $this->types->getType($class, $property);
        $many = false;
        while ($type instanceof NullableType || $type instanceof CollectionType) {
            if ($type instanceof CollectionType && $type->getCollectionKeyType()->isIdentifiedBy(TypeIdentifier::STRING)) {
                return ['type' => 'object'];
            }
            $many = $many || $type instanceof CollectionType;
            $type = $type instanceof NullableType ? $type->getWrappedType() : $type->getCollectionValueType();
        }

        if ($type instanceof ObjectType) {
            return $this->objectKind($type->getClassName(), $many);
        }
        if ($many) {
            return ['type' => 'list'];
        }
        if ($this->isDecimal($class, $property)) {
            return ['type' => 'decimal'];
        }

        return ['type' => $type instanceof BuiltinType ? self::scalarKind($type->getTypeIdentifier()) : 'string'];
    }

    /**
     * @param class-string $target
     *
     * @return array{type: string, to?: string, values?: list<int|string>}
     */
    private function objectKind(string $target, bool $many): array
    {
        if (is_a($target, \DateTimeInterface::class, true)) {
            return ['type' => 'date'];
        }
        if (is_a($target, \BackedEnum::class, true)) {
            return ['type' => 'enum', 'values' => array_column($target::cases(), 'value')];
        }

        $route = $this->catalog->routeForClass($target);
        if (null === $route) {
            return ['type' => $many ? 'list' : 'object'];
        }

        return ['type' => $many ? 'relations' : 'relation', 'to' => $route];
    }

    private static function scalarKind(TypeIdentifier $identifier): string
    {
        return match ($identifier) {
            TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE => 'boolean',
            TypeIdentifier::INT, TypeIdentifier::FLOAT => 'number',
            TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE => 'list',
            default => 'string',
        };
    }

    /** @param class-string $class */
    private function isDecimal(string $class, string $property): bool
    {
        $manager = $this->doctrine->getManagerForClass($class);
        if (!$manager instanceof EntityManagerInterface) {
            return false;
        }
        $metadata = $manager->getClassMetadata($class);

        return $metadata->hasField($property) && Types::DECIMAL === $metadata->getFieldMapping($property)->type;
    }
}
