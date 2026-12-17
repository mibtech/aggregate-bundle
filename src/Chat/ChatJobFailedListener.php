<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Message\WriteAnswer;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final readonly class ChatJobFailedListener
{
    public function __construct(private LostAnswers $lostAnswers)
    {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $job = $event->getEnvelope()->getMessage();
        if ($job instanceof WriteAnswer && !$event->willRetry()) {
            $this->lostAnswers->abandon($job->answerId);
        }
    }
}
