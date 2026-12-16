<?php

namespace Mibtech\FoundryBundle\Aggregate;

enum GroupKind: string
{
    case Scalar = 'scalar';
    case Date = 'date';
    case Relation = 'relation';
}
