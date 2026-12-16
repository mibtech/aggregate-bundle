<?php

namespace Mibtech\AggregateBundle\Aggregate;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ParameterNotFound;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class AggregateQueryParser
{
    public const string DOMAIN = 'aggregate';

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function parse(AggregateDeclaration $declaration, Operation $operation): AggregateQuery
    {
        $groupBy = [];
        foreach (self::list($operation, 'groupBy') as $field) {
            if (null === $declaration->kindOf($field)) {
                $this->refuse('aggregate.group_by.unknown', ['received' => $field, 'resource' => $declaration->route, 'accepted' => self::words($declaration->groupByFields())]);
            }
            $groupBy[$field] = $field;
        }
        $groupBy = array_values($groupBy);

        $intervals = [];
        foreach (self::map($operation, 'interval') as $field => $unit) {
            if (!\in_array($field, $groupBy, true)) {
                $this->refuse('aggregate.interval.not_grouped', ['field' => $field]);
            }
            if (GroupKind::Date !== $declaration->kindOf($field)) {
                $this->refuse('aggregate.interval.not_date', ['field' => $field, 'accepted' => self::words($declaration->dates())]);
            }
            $intervals[$field] = \in_array($unit, Interval::values(), true) ? Interval::from($unit) : $this->refuse('aggregate.interval.unit', ['received' => $unit, 'accepted' => self::words(Interval::values())]);
        }
        foreach ($groupBy as $field) {
            if (GroupKind::Date === $declaration->kindOf($field)) {
                $intervals[$field] ??= Interval::Day;
            }
        }
        if (null !== $declaration->dayWindow) {
            foreach (array_keys($intervals, Interval::Day, true) as $field) {
                $this->refuseALongerDayWindow($operation, $field, $declaration->dayWindow, $declaration->holdsTime($field));
            }
        }

        $asked = [];
        foreach (AggregateFunction::ASKABLE as $function) {
            $declared = $declaration->acceptedFor($function);
            $accepted = array_values(array_diff($declared, $groupBy));
            foreach (self::list($operation, $function->value) as $field) {
                if ([] === $declared) {
                    $this->refuse('aggregate.function.none', ['resource' => $declaration->route, 'function' => $function->value]);
                }
                if (!\in_array($field, $accepted, true)) {
                    $this->refuse('aggregate.function.unknown_field', ['function' => $function->value, 'accepted' => self::words($accepted), 'received' => $field]);
                }
                $asked[$function->value.'.'.$field] = [$function, $field];
            }
        }

        return new AggregateQuery($groupBy, $intervals, array_values($asked), $this->order($operation, $groupBy, array_values($asked)));
    }

    /** On a column with a time of day, `gt` keeps the rest of its day, and `lt` past midnight keeps the start of its day. */
    private function refuseALongerDayWindow(Operation $operation, string $field, int $days, bool $holdsTime): void
    {
        $bounds = self::raw($operation, $field);
        $after = self::day($bounds['gt'] ?? null);
        $before = self::day($bounds['lt'] ?? null);
        $from = self::day($bounds['gte'] ?? null) ?? ($holdsTime ? $after : $after?->modify('+1 day'));
        $to = self::day($bounds['lte'] ?? null) ?? ($holdsTime && !self::isMidnight($bounds['lt'] ?? null) ? $before : $before?->modify('-1 day'));
        if (null === $from || null === $to || $from > $to || $from->diff($to)->days + 1 > $days) {
            $this->refuse('aggregate.interval.day_window', ['field' => $field, 'days' => $days]);
        }
    }

    private static function isMidnight(mixed $bound): bool
    {
        return \is_string($bound) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]00:00(?::00(?:\.0+)?)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $bound);
    }

    private static function day(mixed $bound): ?\DateTimeImmutable
    {
        if (!\is_string($bound) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}/', $bound, $match)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('!Y-m-d', $match[0]) ?: null;
    }

    /**
     * @param list<string>                           $groupBy
     * @param list<array{AggregateFunction, string}> $asked
     *
     * @return array{key: string, direction: string}|null
     */
    private function order(Operation $operation, array $groupBy, array $asked): ?array
    {
        $order = self::map($operation, 'order');
        if ([] === $order) {
            return null;
        }
        $accepted = [...$groupBy, ...array_map(static fn (array $pair): string => $pair[1].'.'.$pair[0]->value, $asked), AggregateFunction::Count->value];
        $keys = array_keys($order);
        if (1 !== \count($keys) || !\in_array($keys[0], $accepted, true)) {
            $this->refuse('aggregate.order.unknown', ['accepted' => self::words($accepted), 'received' => implode(', ', $keys)]);
        }
        $direction = strtolower($order[$keys[0]]);
        if (!\in_array($direction, ['asc', 'desc'], true)) {
            $this->refuse('aggregate.order.direction', ['key' => $keys[0], 'received' => $order[$keys[0]]]);
        }

        return ['key' => $keys[0], 'direction' => $direction];
    }

    /**
     * A nested bracket (`groupBy[a][b]=x`) is not a name; it reaches the validation as `[]` and is refused there.
     *
     * @return list<string>
     */
    private static function list(Operation $operation, string $key): array
    {
        $values = array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '[]', self::raw($operation, $key));

        return array_values(array_filter($values, static fn (string $value): bool => '' !== $value));
    }

    /** @return array<string, string> */
    private static function map(Operation $operation, string $key): array
    {
        $map = [];
        foreach (self::raw($operation, $key) as $field => $value) {
            $map[(string) $field] = \is_array($value) ? '' : (string) $value;
        }

        return $map;
    }

    /** @return array<array-key, mixed> */
    private static function raw(Operation $operation, string $key): array
    {
        $value = $operation->getParameters()?->get($key)?->getValue();
        if (null === $value || $value instanceof ParameterNotFound) {
            return [];
        }

        return \is_array($value) ? $value : [$value];
    }

    /** @param list<string> $names */
    private static function words(array $names): string
    {
        return [] === $names ? 'none' : implode(', ', $names);
    }

    /** @param array<string, string|int> $parameters */
    private function refuse(string $key, array $parameters): never
    {
        $message = new TranslatableMessage($key, $parameters, self::DOMAIN);

        throw new AggregateRefusedException($message, $message->trans($this->translator));
    }
}
