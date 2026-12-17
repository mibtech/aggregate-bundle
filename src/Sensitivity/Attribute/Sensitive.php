<?php

namespace Mibtech\FoundryBundle\Sensitivity\Attribute;

use Mibtech\FoundryBundle\Sensitivity\Treatment;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final readonly class Sensitive
{
    public function __construct(
        public Treatment $treatment,
    ) {
    }
}
