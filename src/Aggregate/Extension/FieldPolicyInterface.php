<?php

namespace Mibtech\FoundryBundle\Aggregate\Extension;

/** What any one policy refuses is refused. */
interface FieldPolicyInterface
{
    public const string TAG = 'mibtech_foundry.aggregate.field_policy';

    /**
     * Fields never a key, a measure or a path hop.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    public function refusedFields(string $class): array;

    /**
     * A class never crossed or reached by a path; a direct key to it stays allowed.
     *
     * @param class-string $class
     */
    public function refusesTarget(string $class): bool;

    /**
     * Whether a field joins a derived groupBy (`groupBy: null`).
     *
     * @param class-string $class
     */
    public function derives(string $class, string $field): bool;
}
