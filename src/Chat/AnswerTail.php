<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;

final readonly class AnswerTail
{
    private const float POLL_SECONDS = 0.25;

    private const int PING_SECONDS = 15;

    private const int FINAL_GRACE_SECONDS = 5;

    private const int QUEUED_AFTER_SECONDS = 2;

    private const int WATCHDOG_SECONDS = 300;

    public function __construct(
        private ConversationMessageEventRepository $events,
        private ConversationMessageRepository $messages,
        private ClockInterface $clock,
    ) {
    }

    public function response(int $answerId, int $afterEventId = 0): EventStreamResponse
    {
        return new EventStreamResponse(
            function (EventStreamResponse $response) use ($answerId, $afterEventId): void {
                $this->follow($answerId, $afterEventId, $response->sendEvent(...));
            },
            headers: [UiMessageStream::PROTOCOL_HEADER => UiMessageStream::PROTOCOL_VERSION],
        );
    }

    /**
     * @param \Closure(ServerEvent): mixed $send
     */
    private function follow(int $answerId, int $lastId, \Closure $send): void
    {
        $now = $this->clock->now();
        $queuedAt = $now->modify(\sprintf('+%d seconds', self::QUEUED_AFTER_SECONDS));
        $pingAt = $now->modify(\sprintf('+%d seconds', self::PING_SECONDS));
        $endedSince = null;
        $queued = false;

        set_time_limit(self::WATCHDOG_SECONDS);
        while (true) {
            $events = $this->events->after($answerId, $lastId);
            $state = $this->messages->stateOf($answerId);
            $ended = null === $state || null !== $state['status'];
            if ($queued && ($ended || $state['started'])) {
                $queued = false;
                $send(self::queueStatus(false));
            }

            foreach ($events as $event) {
                $send(new ServerEvent($event['data'], id: (string) $event['id']));
                $lastId = $event['id'];
                if (AnswerEvents::DONE === $event['data']) {
                    return;
                }
            }

            $now = $this->clock->now();
            if ($ended) {
                $endedSince ??= $now;
                if ($now >= $endedSince->modify(\sprintf('+%d seconds', self::FINAL_GRACE_SECONDS))) {
                    return;
                }
            } elseif (!$queued && !$state['started'] && $now >= $queuedAt) {
                $queued = true;
                $send(self::queueStatus(true));
            }

            if (connection_aborted()) {
                return;
            }
            if ($now >= $pingAt) {
                set_time_limit(self::WATCHDOG_SECONDS);
                $send(new ServerEvent('', comment: 'ping'));
                $pingAt = $now->modify(\sprintf('+%d seconds', self::PING_SECONDS));
            }
            $this->clock->sleep(self::POLL_SECONDS);
        }
    }

    private static function queueStatus(bool $queued): ServerEvent
    {
        return new ServerEvent(UiMessageStream::encode(['type' => 'data-status', 'id' => 'status', 'data' => ['queued' => $queued], 'transient' => true]));
    }
}
