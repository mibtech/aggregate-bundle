<?php

namespace Mibtech\FoundryBundle\Security;

use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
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
        private ?ResourceAccessCheckerInterface $access = null,
    ) {
    }

    /**
     * A path such as `customer.country` is readable when each relation on it and the final field are.
     *
     * @param class-string $class
     */
    public function mayRead(string $class, string $path): bool
    {
        if (null === $this->access) {
            return true;
        }
        foreach (explode('.', $path) as $field) {
            if (!$this->mayReadField($class, $field)) {
                return false;
            }
            $manager = $this->doctrine->getManagerForClass($class);
            \assert($manager instanceof EntityManagerInterface);
            $metadata = $manager->getClassMetadata($class);
            if ($metadata->hasAssociation($field)) {
                $class = $metadata->getAssociationTargetClass($field);
            }
        }

        return true;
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
