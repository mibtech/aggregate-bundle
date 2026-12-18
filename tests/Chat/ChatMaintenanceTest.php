<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Scheduler\PurgeConversations;
use Mibtech\FoundryBundle\Chat\Scheduler\ReapLostAnswers;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Chat\ScriptedAnthropic;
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

    public function testThePurgeDeletesTheFilesAtAnthropicFirstAndKeepsAConversationWhoseFileCouldNotBeDeleted(): void
    {
        $user = new User('ana@example.com');
        $old = (new \DateTimeImmutable())->modify('-181 days');
        $gone = new Conversation($user, $old);
        $stuck = new Conversation($user, $old);
        self::persist($user, $gone, $stuck, new ConversationFile($gone, 'a.pdf', 'application/pdf', 'a', 'file_gone', $old), new ConversationFile($stuck, 'b.pdf', 'application/pdf', 'b', ScriptedAnthropic::STUCK_FILE, $old));

        self::service(PurgeConversations::class)();

        self::assertSame([$stuck->getId()], array_map(intval(...), self::em()->getConnection()->fetchFirstColumn('SELECT id FROM conversation')), 'a file the API no longer has counts as deleted; a failed deletion is tried again on the next run');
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
        $sent = self::service(ConversationMessageEventRepository::class);
        foreach ([
            ['type' => 'start-step'],
            ['type' => 'tool-input-start', 'toolCallId' => 'call_read', 'toolName' => 'get_item', 'dynamic' => true],
            ['type' => 'tool-input-available', 'toolCallId' => 'call_read', 'toolName' => 'get_item', 'input' => ['iri' => '/contacts/1'], 'dynamic' => true],
        ] as $part) {
            $sent->append((int) $answer->getId(), json_encode($part, \JSON_THROW_ON_ERROR), $now);
        }

        self::service(ReapLostAnswers::class)();

        self::em()->refresh($answer);
        self::assertSame('failed', $answer->getStatus()?->value);
        self::assertSame('chat.worker_lost', $answer->getErrorCode());
        $events = array_map(static fn (string $data): mixed => json_decode($data, true), array_slice(array_column($sent->after((int) $answer->getId(), 0), 'data'), 3));
        self::assertSame(
            ['type' => 'tool-output-error', 'toolCallId' => 'call_read', 'errorText' => 'Non terminé : la réponse s’est arrêtée avant.', 'dynamic' => true],
            $events[0],
            'a step its worker never ended ends for the client following the answer too',
        );
        self::assertSame('La réponse a été interrompue sur le serveur. Reposez la question.', $events[1]['errorText'], 'in the language of the question');
        self::assertSame(['output-error', 'Non terminé : la réponse s’est arrêtée avant.'], [$answer->getParts()[1]['state'], $answer->getParts()[1]['errorText']]);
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
