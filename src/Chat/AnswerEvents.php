<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ServerEvent;

final readonly class AnswerEvents
{
    public const string DONE = '[DONE]';

    private const int HEARTBEAT_SECONDS = 15;

    private const int STALE_AFTER_SECONDS = 300;

    public function __construct(
        private ConversationMessageEventRepository $events,
        private ConversationMessageRepository $messages,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return \Closure(ServerEvent): void
     */
    public function writerFor(int $answerId): \Closure
    {
        $beatAt = $this->clock->now()->modify(\sprintf('+%d seconds', self::HEARTBEAT_SECONDS));

        return function (ServerEvent $event) use ($answerId, &$beatAt): void {
            $now = $this->clock->now();
            $data = $event->getData();
            if (\is_string($data) && '' !== $data) {
                $this->events->append($answerId, $data, $now);
            }
            if ($now >= $beatAt) {
                $this->messages->beat($answerId, $now);
                $beatAt = $now->modify(\sprintf('+%d seconds', self::HEARTBEAT_SECONDS));
            }
        };
    }

    public function staleBefore(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d seconds', self::STALE_AFTER_SECONDS));
    }
}
