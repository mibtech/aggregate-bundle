<?php

namespace Mibtech\FoundryBundle\Sensitivity;

use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;

/** A group key or a measure is served raw, outside the record the treatments apply to. */
final readonly class SensitiveFieldPolicy implements FieldPolicyInterface
{
    public function __construct(
        private SensitiveFieldResolver $resolver,
    ) {
    }

    public function refusedFields(string $class): array
    {
        return array_keys($this->resolver->forClass($class));
    }

    public function refusesTarget(string $class): bool
    {
        return false;
    }

    public function derives(string $class, string $field): bool
    {
        return true;
    }
}
