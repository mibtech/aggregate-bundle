<?php

namespace Mibtech\FoundryBundle\Chat\Scheduler;

use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\Claude;
use Mibtech\FoundryBundle\Chat\Repository\ConversationFileRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class PurgeConversations
{
    public function __construct(
        private ConversationRepository $conversations,
        private ConversationMessageEventRepository $events,
        private ConversationFileRepository $files,
        private Claude $claude,
        private ChatSettings $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $now = $this->clock->now();
        $deletedBefore = $now->modify(\sprintf('-%d days', $this->settings->purgeDays));
        $untouchedBefore = $now->modify(\sprintf('-%d days', $this->settings->retentionDays));
        $anthropicFiles = $this->files->anthropicFileIdsOfPurgeable($deletedBefore, $untouchedBefore);
        $purged = $this->conversations->purge($deletedBefore, $untouchedBefore);
        foreach ($anthropicFiles as $fileId) {
            try {
                $this->claude->delete($fileId);
            } catch (\Throwable $failure) {
                $this->logger->error('Chat file {file} of an erased conversation is still at Anthropic: {error}', ['file' => $fileId, 'error' => $failure->getMessage(), 'exception' => $failure]);
            }
        }

        $this->events->purge($now->modify('-1 day'));

        if ($purged > 0) {
            $this->logger->info('Purged {count} chat conversation(s) past retention', ['count' => $purged]);
        }
    }
}
