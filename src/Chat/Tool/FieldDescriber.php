<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Metadata\HttpOperation;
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
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;

/**
 * What a served field holds, in the terms the model needs to read a row, write a filter or
 * propose a write: its kind, the list a relation points to, the values of an enum, and the
 * treatment it carries.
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
        private MetadataFactoryInterface $validation,
    ) {
    }

    /**
     * @param class-string $class
     *
     * @return array<string, array{name: string, type: string, to?: string, values?: list<int|string>, note?: string}> the fields the operation serves, by served name
     */
    public function of(string $class, Operation $operation): array
    {
        $treatments = $this->sensitivity->forClass($class);

        $fields = [];
        foreach ($this->attributes($class, $operation->getNormalizationContext()) as $property => $name) {
            $treatment = $treatments[$property] ?? null;
            if (Treatment::Hidden === $treatment) {
                continue;
            }
            $fields[$name] = ['name' => $name] + $this->kind($class, $property);
            if (null !== $treatment) {
                $fields[$name]['note'] = self::NOTES[$treatment->value];
            }
        }

        return $fields;
    }

    /**
     * The fields a write takes, never a sensitive one: the chat would set it with a value the
     * person never saw, or read back what it holds through the preview.
     *
     * @param class-string $class
     *
     * @return array<string, array{name: string, type: string, required?: true, to?: string, values?: list<int|string>}> by served name
     */
    public function writable(string $class, HttpOperation $operation, bool $sendsWholeRecord): array
    {
        if (false === $operation->canDeserialize()) {
            return [];
        }
        $input = $operation->getInput()['class'] ?? null;
        $inputClass = \is_string($input) && class_exists($input) ? $input : $class;
        $treated = $this->sensitivity->forClass($class) + $this->sensitivity->forClass($inputClass);
        $validation = $this->validation->getMetadataFor($inputClass);

        $fields = [];
        foreach ($this->attributes($inputClass, $operation->getDenormalizationContext()) as $property => $name) {
            if (isset($treated[$property])) {
                continue;
            }
            $fields[$name] = ['name' => $name] + $this->kind($inputClass, $property);
            if ($sendsWholeRecord && $validation instanceof ClassMetadataInterface && self::isRequired($validation, $property)) {
                $fields[$name]['required'] = true;
            }
        }

        return $fields;
    }

    /**
     * @param class-string              $class
     * @param array<string, mixed>|null $context
     *
     * @return array<string, string> the served name of each property the context's groups reach
     */
    private function attributes(string $class, ?array $context): array
    {
        $groups = array_map(strval(...), (array) ($context['groups'] ?? []));
        $attributes = [];
        foreach ($this->serializerMetadata->getMetadataFor($class)->getAttributesMetadata() as $attribute) {
            if ($attribute->isIgnored() || ([] !== $groups && [] === array_intersect($attribute->getGroups(), $groups))) {
                continue;
            }
            $attributes[$attribute->getName()] = $attribute->getSerializedName() ?? $attribute->getName();
        }

        return $attributes;
    }

    private static function isRequired(ClassMetadataInterface $metadata, string $property): bool
    {
        foreach ($metadata->getPropertyMetadata($property) as $member) {
            foreach ($member->getConstraints() as $constraint) {
                if ($constraint instanceof NotBlank || $constraint instanceof NotNull) {
                    return true;
                }
            }
        }

        return false;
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
