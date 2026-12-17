<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Doctrine\DBAL\Connection;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Contact;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Region;
use Mibtech\FoundryBundle\Tests\Fixtures\Worker\ChatTurn;
use Mibtech\FoundryBundle\Tests\Fixtures\Worker\ChatTurnHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Messenger\MessageBusInterface;

final class ChatWorkerTest extends FoundryApiTestCase
{
    private Contact $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = new Contact('Ana', 'ana@example.com');
        self::persist($this->ana, new Region('North'));
        self::em()->clear();
        self::console(['command' => 'messenger:setup-transports']);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement('DELETE FROM messenger_messages');
        ChatTurnHandler::$turns = [];
    }

    public function testEveryToolCallOfATurnRunsAsTheChat(): void
    {
        $read = ['get_item', ['iri' => '/contacts/'.$this->ana->id]];
        $turns = $this->consumeInAFreshWorker(new ChatTurn('admin', [['query_collection', ['resource' => 'regions']], $read, $read]));

        self::assertSame(['North'], array_column(self::ok($turns[0][0])['items'], 'name'));
        $pseudonym = self::pseudonym('ana@example.com');
        self::assertSame($pseudonym, self::ok($turns[0][1])['email'], 'the first sub-request reads as the chat');
        self::assertSame($pseudonym, self::ok($turns[0][2])['email'], 'a later sub-request still does');
    }

    public function testEachTurnRunsAsItsOwnPersonAndNoTurnInheritsTheOneBefore(): void
    {
        $regions = ['query_collection', ['resource' => 'regions']];
        $turns = $this->consumeInAFreshWorker(new ChatTurn('admin', [$regions]), new ChatTurn('user', [$regions]), new ChatTurn(null, [$regions]));

        self::assertSame(['North'], array_column(self::ok($turns[0][0])['items'], 'name'));
        self::assertSame('unknown_resource', $turns[1][0]->meta['declined']['reason'] ?? null, 'the person after an admin reads with their own rights');
        self::assertSame('denied', $turns[2][0]->meta['declined']['reason'] ?? null, 'a turn that names no person runs as no one');
    }

    /** @return list<list<ToolResult>> */
    private function consumeInAFreshWorker(ChatTurn ...$turns): array
    {
        $bus = self::getContainer()->get('messenger.default_bus');
        \assert($bus instanceof MessageBusInterface);
        foreach ($turns as $turn) {
            $bus->dispatch($turn);
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $output = self::console(['command' => 'messenger:consume', 'receivers' => ['chat'], '--limit' => \count($turns), '--time-limit' => 20]);
        self::assertCount(\count($turns), ChatTurnHandler::$turns, $output);

        return ChatTurnHandler::$turns;
    }

    /** @param array<string, mixed> $input */
    private static function console(array $input): string
    {
        $kernel = self::$kernel;
        \assert(null !== $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $status = $application->run(new ArrayInput($input), $output);
        $text = $output->fetch();
        self::assertSame(0, $status, $text);

        return $text;
    }

    private static function pseudonym(string $value): string
    {
        $pseudonyms = self::getContainer()->get(PseudonymService::class);
        \assert($pseudonyms instanceof PseudonymService);

        return $pseudonyms->pseudonymize($value);
    }

    /** @return array<string, mixed> */
    private static function ok(ToolResult $result): array
    {
        self::assertFalse($result->isError, $result->text);
        self::assertNotNull($result->structured);

        return $result->structured;
    }
}
