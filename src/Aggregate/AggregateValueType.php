<?php

namespace Mibtech\FoundryBundle\Aggregate;

enum AggregateValueType
{
    case Count;
    case Integer;
    case Decimal;
    case DateTime;
}
