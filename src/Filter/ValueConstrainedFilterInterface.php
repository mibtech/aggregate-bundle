<?php

namespace Mibtech\FoundryBundle\Filter;

use Symfony\Component\Validator\Constraint;

interface ValueConstrainedFilterInterface
{
    /** @return list<Constraint> */
    public static function getValueConstraints(): array;
}
