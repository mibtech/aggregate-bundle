<?php

namespace Mibtech\AggregateBundle\Aggregate;

/** Values are Postgres's date_trunc units. */
enum Interval: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
