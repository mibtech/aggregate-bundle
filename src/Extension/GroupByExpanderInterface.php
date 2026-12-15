<?php

namespace Mibtech\AggregateBundle\Extension;

use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Adds group keys an entity's declaration implies, such as the parents of a relation it groups by.
 * The added paths go through the same checks as the declared ones.
 */
interface GroupByExpanderInterface
{
    public const string TAG = 'mibtech_aggregate.group_by_expander';

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $groupBy
     *
     * @return list<string>
     */
    public function expand(ClassMetadata $metadata, array $groupBy): array;
}
