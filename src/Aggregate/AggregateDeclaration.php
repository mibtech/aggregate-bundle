<?php

namespace Mibtech\AggregateBundle\Aggregate;

use ApiPlatform\Metadata\Operation;

/** Carried on the operation's extra properties so the provider and the app read the same lists. */
final readonly class AggregateDeclaration
{
    public const string EXTRA_PROPERTY = 'aggregate';

    /**
     * @param class-string                                   $entity
     * @param array<string, GroupKind>                       $groupBy
     * @param array<string, class-string>                    $relationTargets group-by field → related class
     * @param array<string, array{type: string, scale: int}> $measures
     * @param list<string>                                   $shownByRef      relation keys the list shows in their :ref group, the others as an IRI
     * @param list<string>                                   $dateTimes       date keys that hold a time of day
     */
    public function __construct(
        public string $entity,
        public string $route,
        public array $groupBy,
        public array $relationTargets,
        public array $measures,
        public ?int $dayWindow = null,
        public array $shownByRef = [],
        public array $dateTimes = [],
    ) {
    }

    public static function fromOperation(Operation $operation): ?self
    {
        $data = $operation->getExtraProperties()[self::EXTRA_PROPERTY] ?? null;

        return \is_array($data) ? self::fromArray($data) : null;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['entity'],
            $data['route'],
            array_map(GroupKind::from(...), $data['groupBy']),
            $data['relationTargets'],
            $data['measures'],
            $data['dayWindow'] ?? null,
            $data['shownByRef'] ?? [],
            $data['dateTimes'] ?? [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'entity' => $this->entity,
            'route' => $this->route,
            'groupBy' => array_map(static fn (GroupKind $kind): string => $kind->value, $this->groupBy),
            'relationTargets' => $this->relationTargets,
            'measures' => $this->measures,
            'dayWindow' => $this->dayWindow,
            'shownByRef' => $this->shownByRef,
            'dateTimes' => $this->dateTimes,
        ];
    }

    /** @param list<string> $fields */
    public function without(array $fields): self
    {
        $kept = static fn (array $byField): array => array_diff_key($byField, array_flip($fields));

        $listed = static fn (array $list): array => array_values(array_diff($list, $fields));

        return new self($this->entity, $this->route, $kept($this->groupBy), $kept($this->relationTargets), $kept($this->measures), $this->dayWindow, $listed($this->shownByRef), $listed($this->dateTimes));
    }

    /** @return list<string> */
    public function groupByFields(): array
    {
        return array_keys($this->groupBy);
    }

    public function isShownByRef(string $field): bool
    {
        return \in_array($field, $this->shownByRef, true);
    }

    public function holdsTime(string $field): bool
    {
        return \in_array($field, $this->dateTimes, true);
    }

    public function kindOf(string $field): ?GroupKind
    {
        return $this->groupBy[$field] ?? null;
    }

    /** @return list<string> */
    public function dates(): array
    {
        return array_keys(array_filter($this->groupBy, static fn (GroupKind $kind): bool => GroupKind::Date === $kind));
    }

    /** @return list<string> */
    public function measureFields(): array
    {
        return array_keys($this->measures);
    }

    /** @return list<string> */
    public function acceptedFor(AggregateFunction $function): array
    {
        return match ($function) {
            AggregateFunction::Sum, AggregateFunction::Avg => $this->measureFields(),
            AggregateFunction::Min, AggregateFunction::Max => [...$this->measureFields(), ...$this->dates()],
            AggregateFunction::Distinct => array_values(array_diff($this->groupByFields(), $this->dates())),
            AggregateFunction::Count => [],
        };
    }

    public function valueType(AggregateFunction $function, string $field): AggregateValueType
    {
        return match (true) {
            AggregateFunction::Distinct === $function => AggregateValueType::Count,
            GroupKind::Date === $this->kindOf($field) => AggregateValueType::DateTime,
            AggregateFunction::Avg === $function, $this->isFractional($field) => AggregateValueType::Decimal,
            default => AggregateValueType::Integer,
        };
    }

    /** A decimal or float result is served as a string, the money convention; an integer stays one. */
    public function isFractional(string $field): bool
    {
        return \in_array($this->measures[$field]['type'] ?? null, ColumnTypes::FRACTIONAL, true);
    }

    public function scaleOf(string $field): int
    {
        return $this->measures[$field]['scale'] ?? 0;
    }
}
