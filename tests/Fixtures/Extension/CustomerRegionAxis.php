<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Extension;

use Doctrine\ORM\Mapping\ClassMetadata;
use Mibtech\AggregateBundle\Extension\GroupByExpanderInterface;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Customer;

final class CustomerRegionAxis implements GroupByExpanderInterface
{
    public function expand(ClassMetadata $metadata, array $groupBy): array
    {
        $position = array_search('customer', $groupBy, true);
        if (false === $position || !$metadata->hasAssociation('customer') || Customer::class !== $metadata->getAssociationTargetClass('customer')) {
            return $groupBy;
        }
        array_splice($groupBy, $position + 1, 0, ['customer.region']);

        return $groupBy;
    }
}
