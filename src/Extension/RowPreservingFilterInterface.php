<?php

namespace Mibtech\AggregateBundle\Extension;

/**
 * Marks a filter that never multiplies the rows (it selects them in a subquery, for example), so a
 * path crossing a to-many relation is accepted on an aggregatable collection.
 */
interface RowPreservingFilterInterface
{
}
