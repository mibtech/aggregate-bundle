<?php

namespace Mibtech\FoundryBundle\Security;

use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyNameCollectionFactoryInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/** Decides whether the user may read a field over many records, by each `#[ApiProperty(security: ...)]` rule on its path. */
final readonly class FieldReadAccess
{
    public function __construct(
        private ManagerRegistry $doctrine,
        private PropertyMetadataFactoryInterface $propertyMetadata,
        private PropertyNameCollectionFactoryInterface $propertyNames,
        private ?ResourceAccessCheckerInterface $access = null,
    ) {
    }

    /**
     * A path such as `customer.address.city` is readable when each relation or embeddable on it and the final field are.
     *
     * @param class-string $class
     */
    public function mayRead(string $class, string $path): bool
    {
        if (null === $this->access) {
            return true;
        }
        $manager = $this->manager($class);
        $fields = explode('.', $path);
        $last = array_pop($fields);
        foreach ($fields as $field) {
            $next = $this->mayReadField($class, $field) ? $this->next($manager, $class, $field) : null;
            if (null === $next) {
                return false;
            }
            $class = $next;
        }

        return $this->mayReadField($class, $last);
    }

    /**
     * One property's own rule, with no path to walk: for a resource class that Doctrine does not manage.
     *
     * @param class-string $class
     */
    public function mayReadProperty(string $class, string $property): bool
    {
        return null === $this->access || $this->mayReadField($class, $property);
    }

    /**
     * Fails when the metadata is built, rather than on each request, for a path that does not lead to a mapped field.
     *
     * @param class-string $class
     */
    public function checkPath(string $class, string $path): void
    {
        $manager = $this->manager($class);
        $fields = explode('.', $path);
        $last = array_pop($fields);
        foreach ($fields as $field) {
            $class = $this->next($manager, $class, $field) ?? throw new \LogicException(\sprintf('"%s" on %s: "%s" is not a Doctrine relation or embeddable.', $path, $class, $field));
        }
        $metadata = $manager?->getClassMetadata($class);
        if (null === $metadata || (!$metadata->hasField($last) && !$metadata->hasAssociation($last))) {
            throw new \LogicException(\sprintf('"%s" on %s: "%s" is not a Doctrine field.', $path, $class, $last));
        }
    }

    /**
     * A resource read from an entity through `stateOptions` may rename its fields: a path that does not start with
     * one of the resource's own properties would skip that property's read rule.
     *
     * @param class-string $resourceClass
     */
    public function checkOwnProperty(string $resourceClass, string $path): void
    {
        $property = explode('.', $path)[0];
        if (!\in_array($property, iterator_to_array($this->propertyNames->create($resourceClass)), true)) {
            throw new \LogicException(\sprintf('"%s" on %s: a search path must start with one of the resource\'s own properties, not "%s".', $path, $resourceClass, $property));
        }
    }

    /**
     * The registry knows an entity's manager, not an embeddable's: the walk keeps the manager of the class it starts from.
     *
     * @param class-string $class
     */
    private function manager(string $class): ?EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass($class);

        return $manager instanceof EntityManagerInterface ? $manager : null;
    }

    /**
     * The class a relation or an embeddable leads to; a class Doctrine does not manage has neither.
     *
     * @param class-string $class
     *
     * @return class-string|null
     */
    private function next(?EntityManagerInterface $manager, string $class, string $field): ?string
    {
        if (null === $manager) {
            return null;
        }
        $metadata = $manager->getClassMetadata($class);
        if ($metadata->hasAssociation($field)) {
            return $metadata->getAssociationTargetClass($field);
        }

        /** @var class-string|null $embeddable */
        $embeddable = ($metadata->embeddedClasses[$field] ?? null)?->class;

        return $embeddable;
    }

    /** @param class-string $class */
    private function mayReadField(string $class, string $field): bool
    {
        \assert(null !== $this->access);
        $security = $this->propertyMetadata->create($class, $field)->getSecurity();
        if (null === $security) {
            return true;
        }
        try {
            return $this->access->isGranted($class, (string) $security, ['property' => $field, 'object' => null]);
        } catch (\RuntimeException|SyntaxError) {
            // A rule that needs the record (`object`) cannot be decided over many records.
            return false;
        }
    }
}
