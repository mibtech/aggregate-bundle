<?php

namespace Mibtech\FoundryBundle\Aggregate\Extension;

use Doctrine\ORM\Mapping\ClassMetadata;

/** The keys it adds go through the same checks as the declared ones. */
interface GroupByExpanderInterface
{
    public const string TAG = 'mibtech_foundry.aggregate.group_by_expander';

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $groupBy
     *
     * @return list<string>
     */
    public function expand(ClassMetadata $metadata, array $groupBy): array;
}
