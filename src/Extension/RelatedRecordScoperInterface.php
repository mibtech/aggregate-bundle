<?php

namespace Mibtech\AggregateBundle\Extension;

use Doctrine\ORM\QueryBuilder;

/**
 * Restricts the query that loads the records named by a relation key (alias `o`). A record it
 * leaves out is served as its IRI alone, so a key never shows fields the caller may not read.
 */
interface RelatedRecordScoperInterface
{
    public const string TAG = 'mibtech_aggregate.related_record_scoper';

    /** @param class-string $class */
    public function scope(QueryBuilder $queryBuilder, string $class): void;
}
