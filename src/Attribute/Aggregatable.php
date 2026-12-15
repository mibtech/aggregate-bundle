<?php

namespace Mibtech\AggregateBundle\Attribute;

/**
 * Opts an entity into GET /{resource}/aggregate: `groupBy` lists the fields safe to show as a key
 * (derived from the served fields when null, never with a relation path), `measures` the fields
 * meaningful as a number. `dayWindow` caps a day-grained group to a date window of that many days,
 * both bounds required.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Aggregatable
{
    /**
     * @param list<string>|null $groupBy
     * @param list<string>      $measures
     */
    public function __construct(
        public ?array $groupBy = null,
        public array $measures = [],
        public ?int $dayWindow = null,
    ) {
    }
}
