<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Customer;

final class ExcludeHiddenCustomers implements QueryCollectionExtensionInterface
{
    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Customer::class === $resourceClass) {
            $queryBuilder->andWhere(\sprintf('%s.hidden = false', $queryBuilder->getRootAliases()[0]));
        }
    }
}
