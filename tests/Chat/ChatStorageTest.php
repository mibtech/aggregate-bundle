<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\SchemaTool;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessageEvent;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageRepository;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;

final class ChatStorageTest extends FoundryApiTestCase
{
    public function testAConversationBelongsToTheConfiguredUserAndStoresItsAgent(): void
    {
        $now = new \DateTimeImmutable('2026-12-17 10:00:00');
        $user = new User('person@example.com');
        $conversation = new Conversation($user, $now);
        $question = ConversationMessage::fromPerson($conversation, 'How many?', 'ref-1', ['locale' => 'en', 'timezone' => 'UTC'], $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        self::persist($user, $conversation, $question, $answer);
        self::em()->clear();

        $stored = self::em()->find(Conversation::class, $conversation->getId());
        self::assertInstanceOf(Conversation::class, $stored);
        self::assertSame('person@example.com', $stored->getUser()->getUserIdentifier());
        self::assertSame('default', $stored->getAgent());
        self::assertSame(['How many?', ''], array_map(static fn (ConversationMessage $message): string => $message->getText(), $stored->getThread()));

        $messages = self::getContainer()->get(ConversationMessageRepository::class);
        \assert($messages instanceof ConversationMessageRepository);
        self::assertSame($question->getId(), $messages->sentBy($stored->getUser(), 'ref-1')?->getId());

        $events = self::getContainer()->get(ConversationMessageEventRepository::class);
        \assert($events instanceof ConversationMessageEventRepository);
        $events->append((int) $answer->getId(), 'data: {}', $now);
        self::assertSame(['data: {}'], array_column($events->after((int) $answer->getId(), 0), 'data'));
        self::assertCount(1, self::em()->getRepository(ConversationMessageEvent::class)->findAll());
    }

    public function testTheSchemaHoldsTheWriteProposalTableThatOnlyDbalWrites(): void
    {
        $schema = new SchemaTool(self::em())->getSchemaFromMetadata(self::em()->getMetadataFactory()->getAllMetadata());
        $table = $schema->getTable('write_proposal');

        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[$column->getObjectName()->toString()] = [Types::class => $column->getType()::class, 'notNull' => $column->getNotnull()];
        }
        self::assertSame(
            ['id', 'reference', 'user_id', 'operation', 'target', 'payload', 'fingerprint', 'status', 'outcome', 'created_at', 'expires_at'],
            array_keys($columns),
        );
        self::assertFalse($columns['target']['notNull']);
        self::assertTrue($columns['payload']['notNull']);
        self::assertSame($schema->getTable('app_user')->getColumn('id')->getType()::class, $columns['user_id'][Types::class], 'user_id follows the user identifier');
        self::assertTrue($table->getColumn('id')->getAutoincrement());

        $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $indexes[$index->getObjectName()->toString()] = [$index->getType(), array_map(static fn ($column): string => $column->getColumnName()->toString(), $index->getIndexedColumns())];
        }
        self::assertSame([IndexType::UNIQUE, ['reference']], $indexes['uniq_write_proposal_reference']);
        self::assertSame([IndexType::REGULAR, ['expires_at']], $indexes['idx_write_proposal_expires_at']);
        self::assertEquals([UnqualifiedName::unquoted('id')], $table->getPrimaryKeyConstraint()?->getColumnNames());

        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM write_proposal'), 'the table exists in the database');
    }
}
