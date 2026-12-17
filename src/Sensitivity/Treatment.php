<?php

namespace Mibtech\FoundryBundle\Sensitivity;

enum Treatment: string
{
    case Hidden = 'hidden';
    case Pseudonymize = 'pseudonymize';
}
