<?php

namespace Mibtech\AggregateBundle\Extension;

/** The app's rules on which fields an aggregate may show; a field or class any policy refuses is refused. */
interface FieldPolicyInterface
{
    public const string TAG = 'mibtech_aggregate.field_policy';

    /**
     * Fields never a group key, a measure or a path hop, such as personal data.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    public function refusedFields(string $class): array;

    /**
     * Never a hop of a path nor a key reached through one, such as the platform's user account; a direct key stays allowed.
     *
     * @param class-string $class
     */
    public function refusesTarget(string $class): bool;

    /**
     * Whether a field may be a key when the declaration lists none (`groupBy: null`); a declared key is not asked.
     *
     * @param class-string $class
     */
    public function derives(string $class, string $field): bool;
}
