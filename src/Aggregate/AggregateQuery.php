<?php

namespace Mibtech\AggregateBundle\Aggregate;

final readonly class AggregateQuery
{
    /**
     * @param list<string>                               $groupBy
     * @param array<string, Interval>                    $intervals date key → unit
     * @param list<array{AggregateFunction, string}>     $asked     in the default-sort precedence
     * @param array{key: string, direction: string}|null $order
     */
    public function __construct(
        public array $groupBy,
        public array $intervals,
        public array $asked,
        public ?array $order,
    ) {
    }

    /** @return list<string> */
    public function fields(): array
    {
        return array_values(array_unique([...$this->groupBy, ...array_column($this->asked, 1)]));
    }

    public function isGrouped(): bool
    {
        return [] !== $this->groupBy;
    }

    public function asks(AggregateFunction $function): bool
    {
        return [] !== array_filter($this->asked, static fn (array $pair): bool => $function === $pair[0]);
    }
}
