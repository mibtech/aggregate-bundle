<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Order;

/** Stands for an app's scoping: the aggregate must count only what the collection serves. */
final class ExcludeArchivedOrders implements QueryCollectionExtensionInterface
{
    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Order::class === $resourceClass) {
            $queryBuilder->andWhere(\sprintf('%s.archived = false', $queryBuilder->getRootAliases()[0]));
        }
    }
}
