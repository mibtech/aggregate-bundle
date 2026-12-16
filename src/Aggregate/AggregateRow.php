<?php

namespace Mibtech\AggregateBundle\Aggregate;

final readonly class AggregateRow
{
    /**
     * @param array<string, mixed>                          $keys      field → scalar, 'Y-m-d' period, related entity, IRI of a related record outside the scope, or null
     * @param array<string, array<string, int|string|null>> $functions field → function → value
     */
    public function __construct(
        public array $keys,
        public int $count,
        public array $functions,
    ) {
    }
}
