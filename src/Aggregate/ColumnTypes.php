<?php

namespace Mibtech\AggregateBundle\Aggregate;

use Doctrine\DBAL\Types\Types;

final class ColumnTypes
{
    public const array NUMERIC = [Types::INTEGER, Types::SMALLINT, Types::BIGINT, Types::DECIMAL, Types::FLOAT];
    public const array FRACTIONAL = [Types::DECIMAL, Types::FLOAT];
    public const array DATE = [Types::DATE_MUTABLE, Types::DATE_IMMUTABLE];
    public const array ANY_DATE = [Types::DATETIME_MUTABLE, Types::DATETIME_IMMUTABLE, Types::DATETIMETZ_MUTABLE, Types::DATETIMETZ_IMMUTABLE, Types::DATE_MUTABLE, Types::DATE_IMMUTABLE];
}
