<?php

namespace Mibtech\AggregateBundle\Aggregate;

enum GroupKind: string
{
    case Scalar = 'scalar';
    case Date = 'date';
    case Relation = 'relation';
}
