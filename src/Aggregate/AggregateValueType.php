<?php

namespace Mibtech\AggregateBundle\Aggregate;

enum AggregateValueType
{
    case Count;
    case Integer;
    case Decimal;
    case DateTime;
}
