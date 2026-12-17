<?php

namespace Mibtech\FoundryBundle\Tests\Unit;

use Mibtech\FoundryBundle\Chat\ChatIdentity;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolError;
use Mibtech\FoundryBundle\Chat\Tool\ToolInterface;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ToolboxTest extends TestCase
{
    public function testAToolThatThrowsAnswersAnInternalErrorAndLogsTheCause(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array<mixed>> */
            public array $records = [];

            public function log(mixed $level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $tokens = new TokenStorage();
        $identity = new ChatIdentity($tokens);
        $person = new InMemoryUser('user', null, ['ROLE_USER']);
        $identity->actAsChat($person);
        $toolbox = new Toolbox([new class implements ToolInterface {
            public function name(): string
            {
                return 'broken';
            }

            public function description(): string
            {
                return 'Fails.';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
            }

            public function call(array $arguments, Conversation $conversation): ToolResult
            {
                throw new \RuntimeException('password=hunter2');
            }
        }], $tokens, $identity, new ToolError(), $logger);

        $result = $toolbox->call('broken', [], new Conversation($person, new \DateTimeImmutable()));

        self::assertTrue($result->isError);
        self::assertSame('internal', $result->meta['declined']['reason']);
        self::assertStringNotContainsString('hunter2', json_encode([$result->text, $result->structured, $result->meta], \JSON_THROW_ON_ERROR));
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame('broken', $logger->records[0][2]['tool']);
        self::assertInstanceOf(\RuntimeException::class, $logger->records[0][2]['exception']);
    }
}
