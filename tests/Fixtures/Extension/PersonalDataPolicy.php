<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Extension;

use Mibtech\AggregateBundle\Extension\FieldPolicyInterface;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Customer;

final class PersonalDataPolicy implements FieldPolicyInterface
{
    public function refusedFields(string $class): array
    {
        return Customer::class === $class ? ['email'] : [];
    }

    public function refusesTarget(string $class): bool
    {
        return false;
    }

    public function derives(string $class, string $field): bool
    {
        return !(Customer::class === $class && 'hidden' === $field);
    }
}
