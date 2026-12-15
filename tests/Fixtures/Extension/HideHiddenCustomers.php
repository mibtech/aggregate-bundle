<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Extension;

use Doctrine\ORM\QueryBuilder;
use Mibtech\AggregateBundle\Extension\RelatedRecordScoperInterface;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Customer;

final class HideHiddenCustomers implements RelatedRecordScoperInterface
{
    public function scope(QueryBuilder $queryBuilder, string $class): void
    {
        if (Customer::class === $class) {
            $queryBuilder->andWhere('o.hidden = false');
        }
    }
}
