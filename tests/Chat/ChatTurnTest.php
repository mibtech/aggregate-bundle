<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Fixtures\Chat\ScriptedPlatform;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Contact;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ChatTurnTest extends ChatServerTestCase
{
    private const string ANA = 'ana@example.com';

    private const array PICK_COLOR = [
        'name' => 'pick_color',
        'description' => 'Ask the person to pick a colour on their screen.',
        'inputSchema' => ['type' => 'object', 'properties' => ['palette' => ['type' => 'object']]],
    ];

    private Contact $lina;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lina = new Contact('Lina', 'lina@example.com', '+212600000000');
        self::persist(new User(self::ANA, ['ROLE_USER', 'ROLE_TICKETS']), $this->lina);
    }

    public function testATurnStreamsTheUiMessageStreamFromTheWorkerAndKeepsTheAnswer(): void
    {
        $response = $this->send('hello');
        $parts = self::visible(SseReader::parts($this->reader($response)->read()));

        self::assertSame('v1', $response->getHeaders()['x-vercel-ai-ui-message-stream'][0]);
        self::assertStringStartsWith('text/event-stream', $response->getHeaders()['content-type'][0]);
        self::assertSame(['start', 'start-step', 'text-start', 'text-delta', 'text-delta', 'text-end', 'finish-step', 'message-metadata', 'finish'], array_column($parts, 'type'));
        $start = $parts[0]['messageMetadata'];
        self::assertSame(['conversation', 'message', 'userMessage'], array_keys($start));
        self::assertSame('Hello there.', self::text($parts));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);

        self::assertSame(ScriptedPlatform::TITLE, $this->eventually(fn (): mixed => $this->read($start['conversation'])['title']), 'the worker titles the conversation after its first answer');
        $answer = $this->read($start['message']);
        self::assertSame('complete', $answer['status']);
        self::assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'Hello there.']], $answer['parts']);
        self::assertSame(['model' => ScriptedPlatform::CHAT_MODEL, 'input' => 200, 'output' => 20, 'cached' => 0], $answer['tokenUsage'], 'the answer and its title');
        self::assertSame($start['userMessage'], $answer['parent']);
    }

    public function testToolCallsRunAsTheChatAndOnlyTreatedValuesReachTheStreamAndTheStoredTurn(): void
    {
        $reader = $this->reader($this->send('read /contacts/'.$this->lina->id));
        $events = $reader->read();
        $parts = self::visible(SseReader::parts($events));
        $pseudonym = self::pseudonym('lina@example.com');

        $raw = implode("\n", array_column($events, 'data'));
        self::assertStringContainsString($pseudonym, self::text($parts));
        self::assertStringNotContainsString('lina@example.com', $raw);
        self::assertStringNotContainsString('+212600000000', $raw);
        $activity = array_values(array_filter($parts, static fn (array $part): bool => 'data-tool-activity' === $part['type']));
        self::assertSame(['running', 'done'], array_column(array_column($activity, 'data'), 'state'));
        self::assertSame(['call_read', 'call_read'], array_column($activity, 'id'), 'the step ends under the id it started with');
        self::assertSame('Opening a record', $activity[0]['data']['label']);
        self::assertSame('/contacts/'.$this->lina->id, $activity[1]['data']['url']);
        self::assertArrayNotHasKey('transient', $activity[0], 'a step stays in the answer');

        $answerId = (int) basename($parts[0]['messageMetadata']['message']);
        $stored = (string) self::em()->getConnection()->fetchOne('SELECT turn_record::text || parts::text FROM conversation_message WHERE id = ?', [$answerId]);
        self::assertStringContainsString($pseudonym, $stored);
        self::assertStringNotContainsString('lina@example.com', $stored);
        $answer = $this->read('/conversation_messages/'.$answerId);
        self::assertSame([['tool' => 'get_item', 'resource' => 'contacts', 'url' => '/contacts/'.$this->lina->id]], $answer['reads']);
        self::assertSame(
            ['type' => 'data-tool-activity', 'id' => 'call_read', 'data' => ['tool' => 'get_item', 'resource' => 'contacts', 'label' => 'Opening a record', 'state' => 'done', 'url' => '/contacts/'.$this->lina->id]],
            $answer['parts'][1],
        );
    }

    public function testAFailedStepAndAStepThatReadsNothingAreKeptInTheAnswer(): void
    {
        $failed = SseReader::parts($this->reader($this->send('filter lina@example.com', 'fr'))->read())[0]['messageMetadata']['message'];
        $listed = SseReader::parts($this->reader($this->send('steps'))->read())[0]['messageMetadata']['message'];

        self::assertSame(
            [['tool' => 'query_collection', 'resource' => 'contacts', 'label' => 'Lecture des enregistrements', 'state' => 'failed']],
            self::steps($this->read($failed)['parts']),
            'the label is in the answer\'s language',
        );
        self::assertSame([], $this->read($failed)['reads']);
        self::assertSame([['tool' => 'list_resources', 'resource' => null, 'label' => 'Looking at what you can read', 'state' => 'done']], self::steps($this->read($listed)['parts']));
    }

    public function testRejoiningAnAnswerReplaysItsSteps(): void
    {
        $reader = $this->reader($this->send('steps'));
        $seen = $reader->read(self::afterDeltas(1));
        $conversation = SseReader::parts($seen)[0]['messageMetadata']['conversation'];

        $rejoined = SseReader::parts($this->reader($this->request('GET', $conversation.'/stream', self::ANA))->read());
        $reader->read();

        $activity = array_values(array_filter($rejoined, static fn (array $part): bool => 'data-tool-activity' === $part['type']));
        self::assertSame(['running', 'done'], array_column(array_column($activity, 'data'), 'state'));
        self::assertSame(['call_list', 'call_list'], array_column($activity, 'id'));
        self::assertSame([], array_filter(array_column($activity, 'transient')), 'a client keeps the replayed steps in the answer');
    }

    public function testTheModelsReasoningStreamsAndIsKeptWithTheAnswer(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('think'))->read()));

        self::assertSame(['start', 'start-step', 'reasoning-start', 'reasoning-delta', 'reasoning-delta', 'reasoning-end', 'text-start', 'text-delta', 'text-end', 'finish-step', 'message-metadata', 'finish'], array_column($parts, 'type'), 'the chat asks for the reasoning as a summary');
        self::assertSame('Done.', self::text($parts));
        self::assertSame(
            [['type' => 'step-start'], ['type' => 'reasoning', 'text' => 'Looking at it.'], ['type' => 'text', 'text' => 'Done.']],
            $this->read($parts[0]['messageMetadata']['message'])['parts'],
        );
    }

    public function testAProposalStreamsAsACardThatOnlyThePersonApplies(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('propose Printer jam'))->read()));

        $cards = array_values(array_filter($parts, static fn (array $part): bool => 'data-proposal' === $part['type']));
        self::assertCount(1, $cards);
        [$card] = $cards;
        self::assertSame($card['id'], $card['data']['proposal']);
        self::assertSame(['tickets.create', 'create', null, 'pending', null], [$card['data']['operation'], $card['data']['kind'], $card['data']['target'], $card['data']['status'], $card['data']['outcome']]);
        self::assertSame('Printer jam', $card['data']['preview']['after']['title']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $card['data']['expiresAt']));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);
        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM ticket'), 'the model proposes, it never writes');

        $answer = $parts[0]['messageMetadata']['message'];
        $stored = array_values(array_filter($this->read($answer)['parts'], static fn (array $part): bool => 'data-proposal' === $part['type']));
        self::assertSame([$card], $stored, 'the stored answer shows the card as streamed');

        $applied = $this->request('POST', $answer.'/apply', self::ANA, ['proposal' => $card['id']], ['Accept' => 'application/ld+json'])->toArray();
        self::assertSame('applied', $applied['data']['status']);
        self::assertSame(['Printer jam', self::ANA], self::em()->getConnection()->fetchNumeric('SELECT title, opened_by FROM ticket'));
    }

    public function testAFollowerResumesAfterTheLastEventIdItSaw(): void
    {
        $reader = $this->reader($this->send('slow'));
        $seen = $reader->read(self::afterDeltas(3));
        $conversation = SseReader::parts($seen)[0]['messageMetadata']['conversation'];

        $follower = $this->reader($this->request('GET', $conversation.'/stream', self::ANA, headers: ['Last-Event-ID' => (string) end($seen)['id']]));
        $followed = self::withIds($follower->read());
        $rest = self::withIds($reader->read());

        self::assertSame($rest, $followed);
        self::assertSame(SseReader::DONE, end($followed)['data']);
        self::assertSame(range(1, 40), array_map(static fn (string $word): int => (int) substr($word, 1), explode(' ', trim(self::text(SseReader::parts([...$seen, ...$rest]))))));
    }

    public function testStopEndsTheAnswerBeingWrittenAsInterrupted(): void
    {
        $reader = $this->reader($this->send('slow'));
        $seen = $reader->read(self::afterDeltas(1));
        $answer = SseReader::parts($seen)[0]['messageMetadata']['message'];

        self::assertSame(200, $this->request('POST', $answer.'/stop', self::ANA, headers: ['Accept' => 'application/ld+json'])->getStatusCode());
        $rest = $reader->read();
        $parts = self::visible(SseReader::parts($rest));

        self::assertContains('abort', array_column($parts, 'type'));
        self::assertSame(['status' => 'interrupted'], end($parts)['messageMetadata']);
        self::assertLessThan(40, \count(array_keys(array_column(SseReader::parts([...$seen, ...$rest]), 'type'), 'text-delta')), 'the answer ends before its last word');
        self::assertSame('interrupted', $this->read($answer)['status']);
    }

    public function testRegenerateAnswersTheQuestionAgainAndShowsTheNewVersion(): void
    {
        $first = SseReader::parts($this->reader($this->send('hello'))->read())[0]['messageMetadata'];

        $again = SseReader::parts($this->reader($this->request('POST', $first['userMessage'].'/regenerate', self::ANA, []))->read());

        $start = $again[0]['messageMetadata'];
        self::assertSame($first['message'], $start['replaces']);
        self::assertSame('Hello there.', self::text($again));
        self::assertSame([$first['message'], $start['message']], $this->read($start['message'])['versions']);
        self::assertSame([$first['userMessage'], $start['message']], array_column($this->read($first['conversation'])['messages'], '@id'));
    }

    public function testAClientToolPausesTheTurnAndItsOutputsResumeTheSameAnswer(): void
    {
        $events = $this->reader($this->send('pick', clientTools: [self::PICK_COLOR]))->read();
        $parts = self::visible(SseReader::parts($events));

        self::assertSame(['tool-input-start', 'tool-input-available'], array_values(array_intersect(array_column($parts, 'type'), ['tool-input-start', 'tool-input-available'])));
        self::assertStringContainsString('"input":{"palette":{}}', implode("\n", array_column($events, 'data')), 'an empty object stays an object');
        self::assertSame(['status' => 'awaiting_client'], end($parts)['messageMetadata']);
        $start = $parts[0]['messageMetadata'];

        $resumed = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $start['conversation'],
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
            'clientTools' => [self::PICK_COLOR],
            'toolOutputs' => [['toolCallId' => 'call_pick', 'output' => ['colour' => 'teal']]],
        ]))->read()));

        self::assertSame($start['message'], $resumed[0]['messageMetadata']['message'], 'the same answer resumes');
        self::assertSame('pick: {"output":{"colour":"teal"}}', self::text($resumed));
        self::assertSame(['status' => 'complete'], end($resumed)['messageMetadata']);
        $tool = $this->read($start['message'])['parts'][1];
        self::assertSame(['dynamic-tool', 'output-available', ['colour' => 'teal']], [$tool['type'], $tool['state'], $tool['output']]);
    }

    public function testTheLocaleOfTheRequestReachesTheWorker(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('filter lina@example.com', 'fr'))->read()));

        self::assertStringContainsString('Ce filtre prend le pseudonyme', self::text($parts), 'a tool refusal is translated for the request');
        $activity = array_values(array_filter($parts, static fn (array $part): bool => 'data-tool-activity' === $part['type']));
        self::assertSame('Lecture des enregistrements', $activity[0]['data']['label']);
    }

    public function testAnAnswerCutAtTheOutputLimitGoesOnInTheSameStep(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('cut'))->read()));

        self::assertSame('The start and the end.', self::text($parts));
        self::assertCount(1, array_keys(array_column($parts, 'type'), 'start-step'));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);
    }

    /** @param list<array<string, mixed>> $clientTools */
    private function send(string $text, string $locale = 'en', array $clientTools = []): ResponseInterface
    {
        return $this->request('POST', '/conversation_messages', self::ANA, [
            'clientReference' => uniqid('ref-', true),
            'text' => $text,
            'context' => ['locale' => $locale, 'timezone' => 'UTC'],
            'clientTools' => $clientTools,
        ], ['Accept-Language' => $locale]);
    }

    /** @return array<string, mixed> */
    private function read(string $iri): array
    {
        return $this->request('GET', $iri, self::ANA, headers: ['Accept' => 'application/ld+json'])->toArray();
    }

    private function eventually(\Closure $read): mixed
    {
        for ($try = 0; $try < 50; ++$try) {
            $value = $read();
            if (null !== $value) {
                return $value;
            }
            usleep(100_000);
        }

        return null;
    }

    /** @return \Closure(array{id: ?string, data: string}): bool */
    private static function afterDeltas(int $count): \Closure
    {
        $seen = 0;

        return static function (array $event) use (&$seen, $count): bool {
            return str_contains($event['data'], '"type":"text-delta"') && ++$seen >= $count;
        };
    }

    /**
     * @param list<array{id: ?string, data: string}> $events
     *
     * @return list<array{id: ?string, data: string}>
     */
    private static function withIds(array $events): array
    {
        return array_values(array_filter($events, static fn (array $event): bool => null !== $event['id']));
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function visible(array $parts): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => 'data-status' !== $part['type']));
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function steps(array $parts): array
    {
        return array_column(array_values(array_filter($parts, static fn (array $part): bool => 'data-tool-activity' === $part['type'])), 'data');
    }

    /** @param list<array<string, mixed>> $parts */
    private static function text(array $parts): string
    {
        return implode('', array_column(array_filter($parts, static fn (array $part): bool => 'text-delta' === $part['type']), 'delta'));
    }

    private static function pseudonym(string $value): string
    {
        $pseudonyms = self::getContainer()->get(PseudonymService::class);
        \assert($pseudonyms instanceof PseudonymService);

        return $pseudonyms->pseudonymize($value);
    }
}
