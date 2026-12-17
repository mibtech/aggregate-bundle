<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Scheduler\PurgeConversations;
use Mibtech\FoundryBundle\Chat\Scheduler\ReapLostAnswers;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;

final class ChatMaintenanceTest extends FoundryApiTestCase
{
    public function testThePurgeErasesConversationsPastTheirRetention(): void
    {
        $user = new User('ana@example.com');
        $now = new \DateTimeImmutable();
        $untouched = new Conversation($user, $now->modify('-181 days'));
        $deleted = new Conversation($user, $now->modify('-40 days'));
        $deleted->delete($now->modify('-31 days'));
        $recentlyDeleted = new Conversation($user, $now->modify('-40 days'));
        $recentlyDeleted->delete($now->modify('-29 days'));
        $kept = new Conversation($user, $now->modify('-179 days'));
        self::persist($user, $untouched, $deleted, $recentlyDeleted, $kept);

        self::service(PurgeConversations::class)();

        self::assertSame(
            [$recentlyDeleted->getId(), $kept->getId()],
            array_map(intval(...), self::em()->getConnection()->fetchFirstColumn('SELECT id FROM conversation ORDER BY id')),
        );
    }

    public function testAnAnswerWhoseWorkerStoppedBeatingIsDeclaredLost(): void
    {
        $user = new User('ana@example.com');
        $now = new \DateTimeImmutable();
        $conversation = new Conversation($user, $now);
        $question = ConversationMessage::fromPerson($conversation, 'How many?', 'ref-1', ['locale' => 'fr', 'timezone' => 'UTC'], $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        self::persist($user, $conversation, $question, $answer);
        $conversation->startAnswer($answer, $now);
        $answer->start($now->modify('-10 minutes'));
        self::em()->flush();

        self::service(ReapLostAnswers::class)();

        self::em()->refresh($answer);
        self::assertSame('failed', $answer->getStatus()?->value);
        self::assertSame('chat.worker_lost', $answer->getErrorCode());
        $events = array_column(self::service(ConversationMessageEventRepository::class)->after((int) $answer->getId(), 0), 'data');
        self::assertSame('La réponse a été interrompue sur le serveur. Reposez la question.', json_decode($events[0], true)['errorText'], 'in the language of the question');
    }

    public function testBothTasksRunOnTheChatSchedule(): void
    {
        $schedule = self::console(['command' => 'debug:scheduler', 'schedule' => ['chat']]);

        self::assertStringContainsString('PurgeConversations', $schedule);
        self::assertStringContainsString('ReapLostAnswers', $schedule);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private static function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        \assert($service instanceof $id);

        return $service;
    }
}
