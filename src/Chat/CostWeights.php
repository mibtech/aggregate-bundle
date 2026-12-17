<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;

/** What a token of each kind weighs against an input token, in a budget. */
final readonly class CostWeights
{
    public function __construct(
        public float $input,
        public float $cacheWrite,
        public float $cacheRead,
        public float $output,
        public float $webSearch,
    ) {
    }

    public function costOf(TokenSpend $spend): int
    {
        return (int) round($spend->input * $this->input + $spend->cacheWritten * $this->cacheWrite + $spend->cached * $this->cacheRead + $spend->output * $this->output + $spend->webSearches * $this->webSearch);
    }
}
