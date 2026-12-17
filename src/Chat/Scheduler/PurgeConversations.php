<?php

namespace Mibtech\FoundryBundle\Chat\Scheduler;

use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class PurgeConversations
{
    public function __construct(
        private ConversationRepository $conversations,
        private ConversationMessageEventRepository $events,
        private ChatSettings $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $now = $this->clock->now();
        $purged = $this->conversations->purge(
            $now->modify(\sprintf('-%d days', $this->settings->purgeDays)),
            $now->modify(\sprintf('-%d days', $this->settings->retentionDays)),
        );

        $this->events->purge($now->modify('-1 day'));

        if ($purged > 0) {
            $this->logger->info('Purged {count} chat conversation(s) past retention', ['count' => $purged]);
        }
    }
}
