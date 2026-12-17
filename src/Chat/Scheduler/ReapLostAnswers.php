<?php

namespace Mibtech\FoundryBundle\Chat\Scheduler;

use Mibtech\FoundryBundle\Chat\LostAnswers;

final readonly class ReapLostAnswers
{
    public function __construct(private LostAnswers $lostAnswers)
    {
    }

    public function __invoke(): void
    {
        $this->lostAnswers->reap();
    }
}
