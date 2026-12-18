<?php

namespace Mibtech\FoundryBundle\Chat\Scheduler;

use Anthropic\Core\Exceptions\NotFoundException;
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
        $kept = [];
        foreach ($this->files->anthropicFilesOfPurgeable($deletedBefore, $untouchedBefore) as $file) {
            try {
                $this->claude->delete($file['anthropicFileId']);
            } catch (NotFoundException) {
            } catch (\Throwable $failure) {
                $kept[$file['conversation']] = $file['conversation'];
                $this->logger->error('Chat file {file} could not be deleted at Anthropic; its conversation is erased on a later run: {error}', ['file' => $file['anthropicFileId'], 'error' => $failure->getMessage(), 'exception' => $failure]);
            }
        }
        $purged = $this->conversations->purge($deletedBefore, $untouchedBefore, array_values($kept));

        $this->events->purge($now->modify('-1 day'));

        if ($purged > 0) {
            $this->logger->info('Purged {count} chat conversation(s) past retention', ['count' => $purged]);
        }
    }
}
