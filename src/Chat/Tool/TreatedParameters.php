<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Filter\PseudonymExactFilter;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\Treatment;

/** Which query parameters would read a field the chat is not served as it is. */
final readonly class TreatedParameters
{
    public function __construct(
        private SensitiveFieldResolver $sensitivity,
        private ManagerRegistry $doctrine,
    ) {
    }

    /**
     * A pseudonymized field still answers an exact match on one value, in the vocabulary the chat
     * is served, and whether it is present, which every served row shows; every other read of a
     * treated field would reveal what the treatment withholds.
     *
     * @param class-string $class
     *
     * @return string|null the refused field
     */
    public function refusedField(string $class, Operation $collection, string $key, mixed $value = null): ?string
    {
        $fields = array_values(array_filter(
            self::propertiesTouchedBy($collection, $key, $value),
            fn (string $property): bool => null !== $this->treatmentOf($class, $property),
        ));
        if ([] === $fields) {
            return null;
        }
        foreach ($fields as $field) {
            if (!$this->isPseudonymized($class, $field)) {
                return $field;
            }
        }

        return self::matchesOneValue($collection, $key, $value) || self::testsPresence($collection, $key) ? null : $fields[0];
    }

    /** @param class-string $class */
    public function isTreated(string $class, string $property): bool
    {
        return null !== $this->treatmentOf($class, $property);
    }

    /** @param class-string $class */
    public function isPseudonymized(string $class, string $property): bool
    {
        return Treatment::Pseudonymize === $this->treatmentOf($class, $property);
    }

    /**
     * A dotted path such as `contact.email` is judged by the field at its end: the treatment of a
     * related record's field is not lifted by reading it through a relation.
     *
     * @param class-string $class
     */
    private function treatmentOf(string $class, string $property): ?Treatment
    {
        $segments = explode('.', $property);
        $field = array_pop($segments);
        foreach ($segments as $association) {
            $metadata = $this->doctrine->getManagerForClass($class)?->getClassMetadata($class);
            if (!$metadata instanceof ClassMetadata || !$metadata->hasAssociation($association)) {
                return null;
            }
            $class = $metadata->getAssociationTargetClass($association);
        }

        return $this->sensitivity->forClass($class)[$field] ?? null;
    }

    /** @return list<string> */
    private static function propertiesTouchedBy(Operation $collection, string $key, mixed $value): array
    {
        $base = self::baseOf($key);
        if ('order' === $base) {
            return \is_array($value) ? array_map(strval(...), array_keys($value)) : [trim(substr($key, \strlen($base)), '[]')];
        }

        $parameter = self::parameterOf($collection, $key);
        $properties = $parameter?->getProperties() ?? [];
        $properties[] = $parameter?->getProperty() ?? $base;

        return array_values($properties);
    }

    private static function parameterOf(Operation $collection, string $key): ?Parameter
    {
        return $collection->getParameters()?->get(self::baseOf($key));
    }

    private static function baseOf(string $key): string
    {
        return substr($key, 0, strcspn($key, '['));
    }

    private static function testsPresence(Operation $collection, string $key): bool
    {
        return self::baseOf($key) === $key && self::parameterOf($collection, $key)?->getFilter() instanceof ExistsFilter;
    }

    /** A bracketed key or a list of values would test many candidates in one call. */
    private static function matchesOneValue(Operation $collection, string $key, mixed $value): bool
    {
        $filter = self::parameterOf($collection, $key)?->getFilter();

        return self::baseOf($key) === $key
            && ($filter instanceof PseudonymExactFilter || PseudonymExactFilter::class === $filter)
            && (null === $value || \is_string($value));
    }
}
