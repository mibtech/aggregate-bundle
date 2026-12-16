<?php

namespace Mibtech\FoundryBundle\Aggregate\Attribute;

/** Adds GET /{resource}/aggregate beside the entity's collection; see the README for each argument. */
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
