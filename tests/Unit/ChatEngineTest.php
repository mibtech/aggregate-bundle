<?php

namespace Mibtech\FoundryBundle\Tests\Unit;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use ApiPlatform\Metadata\IriConverterInterface;
use Mibtech\FoundryBundle\Chat\AnswerFailure;
use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\ChatSettings;
use Mibtech\FoundryBundle\Chat\ContextBuilder;
use Mibtech\FoundryBundle\Chat\CostWeights;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\TurnRecord;
use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Sensitivity\SensitivityApplier;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\User\UserInterface;

final class ChatEngineTest extends TestCase
{
    public function testARateLimitWaitsWhatItAsksUpToTenSecondsAndTheOverloadDelayWhenItAsksNothing(): void
    {
        self::assertSame(5, AnswerFailure::retryAfterSeconds(self::failure(429, 'rate_limit_error', ['retry-after' => '5'])));
        self::assertNull(AnswerFailure::retryAfterSeconds(self::failure(429, 'rate_limit_error', ['retry-after' => '30'])));
        self::assertSame(2, AnswerFailure::retryAfterSeconds(self::failure(200, 'rate_limit_error')), 'a rate limit in the middle of a stream says no wait');
        self::assertSame(2, AnswerFailure::retryAfterSeconds(self::failure(200, 'overloaded_error')));
        self::assertNull(AnswerFailure::retryAfterSeconds(self::failure(400, 'invalid_request_error')));
    }

    public function testAFilenameKeepsNeitherAPathNorControlOrBidiCharacters(): void
    {
        self::assertSame('invoicefdp.exe', ChatFiles::cleanFilename("..\\..\\etc/invoice\u{202E}fdp.exe\n"));
        self::assertSame('file', ChatFiles::cleanFilename('../..'));
    }

    public function testATurnRecordKeepsEveryObjectAnObject(): void
    {
        $records = new TurnRecord();
        $content = json_decode('[{"type":"tool_use","id":"t","name":"n","input":{"empty":{},"indexed":{"0":"a","1":"b"},"list":[1,2]}}]');

        $replayed = $records->messages($records->record([['role' => 'assistant', 'content' => TurnRecord::wire($content)]]));

        self::assertSame(json_encode($content), json_encode($replayed[0]['content']));
    }

    public function testAWebSearchWeighsInTheBudget(): void
    {
        $accumulator = MessageAccumulator::forBetaMessages();
        foreach ([
            ['type' => 'message_start', 'message' => ['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 100, 'output_tokens' => 1]]],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 10, 'server_tool_use' => ['web_search_requests' => 2, 'web_fetch_requests' => 1]]],
            ['type' => 'message_stop'],
        ] as $event) {
            $accumulator->accumulate($event);
        }
        $message = $accumulator->message();
        \assert($message instanceof BetaMessage);

        $spend = TokenSpend::of($message);

        self::assertSame(2, $spend->webSearches);
        self::assertSame(100 + 10 * 5 + 2 * 2500, new CostWeights(1.0, 1.25, 0.1, 5.0, 2500.0)->costOf($spend));
    }

    public function testTheAskerIsNamedAsTheChatReadsTheirName(): void
    {
        $named = new class implements UserInterface {
            public string $displayName = 'Ana Benali';

            public function getRoles(): array
            {
                return [];
            }

            public function getUserIdentifier(): string
            {
                return 'ana';
            }
        };
        $hidden = new class implements UserInterface {
            #[Sensitive(Treatment::Hidden)]
            public string $displayName = 'Ana Benali';

            public function getRoles(): array
            {
                return [];
            }

            public function getUserIdentifier(): string
            {
                return 'ana';
            }
        };

        self::assertStringEndsWith("\n\nThe person asking is the record /users/1, named \"Ana Benali\". \"I\", \"me\", \"my\" and \"mine\" in their messages mean this record.", self::systemFor($named));
        self::assertStringEndsWith("\n\nThe person asking is the record /users/1. \"I\", \"me\", \"my\" and \"mine\" in their messages mean this record.", self::systemFor($hidden), 'a hidden name is left out');
    }

    private static function systemFor(UserInterface $person): string
    {
        $iris = self::createStub(IriConverterInterface::class);
        $iris->method('getIriFromResource')->willReturn('/users/1');
        $settings = new ChatSettings('m', 'm', 'medium', false, false, 1, true, 'You answer.', ['en' => 'English'], 1, 1, 1, 1, 's', 1, 1, 1, 1, new CostWeights(1.0, 1.0, 1.0, 1.0, 1.0), null);
        $builder = new ContextBuilder(new TurnRecord(), $settings, new MockClock(), $iris, PropertyAccess::createPropertyAccessor(), new SensitiveFieldResolver(), new SensitivityApplier(new PseudonymService('k')));

        return $builder->system(new Conversation($person, new \DateTimeImmutable()));
    }

    /** @param array<string, string> $headers */
    private static function failure(int $status, string $type, array $headers = []): APIStatusException
    {
        return APIStatusException::from(new Request('POST', 'https://api.anthropic.com/v1/messages'), new Response($status, $headers), body: ['type' => 'error', 'error' => ['type' => $type, 'message' => 'Scripted.']]);
    }
}
