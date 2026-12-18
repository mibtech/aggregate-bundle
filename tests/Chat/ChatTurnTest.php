<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Fixtures\Chat\ScriptedAnthropic;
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

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lina = new Contact('Lina', 'lina@example.com', '+212600000000');
        $this->ana = new User(self::ANA, ['ROLE_USER', 'ROLE_TICKETS'], 'Ana Benali');
        self::persist($this->ana, $this->lina);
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

        self::assertSame(ScriptedAnthropic::TITLE, $this->eventually(fn (): mixed => $this->read($start['conversation'])['title']), 'the worker titles the conversation after its first answer');
        $answer = $this->read($start['message']);
        self::assertSame('complete', $answer['status']);
        self::assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'Hello there.', 'state' => 'done']], $answer['parts']);
        self::assertSame(['model' => ScriptedAnthropic::CHAT_MODEL, 'input' => 200, 'output' => 20, 'cached' => 0], $answer['tokenUsage'], 'the answer and its title');
        self::assertSame($start['userMessage'], $answer['parent']);
    }

    public function testTheModelIsToldWhoIsAskingByTheirRecordAndTheirNameAsTheChatReadsIt(): void
    {
        $events = $this->reader($this->send('asker'))->read();
        $system = self::text(self::visible(SseReader::parts($events)));

        self::assertStringContainsString('The person asking is the record /users/'.$this->ana->id.', named "'.self::pseudonym('Ana Benali').'".', $system);
        self::assertStringNotContainsString('Ana Benali', implode("\n", array_column($events, 'data')), 'a pseudonymized name stays pseudonymized');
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
        $iri = '/contacts/'.$this->lina->id;
        self::assertSame([
            ['type' => 'tool-input-start', 'toolCallId' => 'call_read', 'toolName' => 'get_item', 'dynamic' => true],
            ['type' => 'tool-input-available', 'toolCallId' => 'call_read', 'toolName' => 'get_item', 'input' => ['iri' => $iri], 'dynamic' => true],
            ['type' => 'tool-output-available', 'toolCallId' => 'call_read', 'output' => ['resource' => 'contacts', 'url' => $iri], 'dynamic' => true],
        ], self::toolChunks($parts), 'a step streams as the standard tool chunks; a read\'s output is the API call it made');

        $answerId = (int) basename($parts[0]['messageMetadata']['message']);
        $stored = (string) self::em()->getConnection()->fetchOne('SELECT turn_record::text || parts::text FROM conversation_message WHERE id = ?', [$answerId]);
        self::assertStringContainsString($pseudonym, $stored);
        self::assertStringNotContainsString('lina@example.com', $stored);
        $answer = $this->read('/conversation_messages/'.$answerId);
        self::assertArrayNotHasKey('reads', $answer);
        self::assertSame(
            ['type' => 'dynamic-tool', 'toolCallId' => 'call_read', 'toolName' => 'get_item', 'state' => 'output-available', 'input' => ['iri' => $iri], 'output' => ['resource' => 'contacts', 'url' => $iri]],
            $answer['parts'][1],
            'the stored answer holds the step as the AI SDK builds it from the stream',
        );
    }

    public function testAFailedStepAndAStepThatReadsNothingAreKeptInTheAnswer(): void
    {
        $failed = SseReader::parts($this->reader($this->send('filter lina@example.com', 'fr'))->read())[0]['messageMetadata']['message'];
        $listed = SseReader::parts($this->reader($this->send('steps'))->read())[0]['messageMetadata']['message'];

        $step = self::tools($this->read($failed)['parts'])[0];
        self::assertSame(['query_collection', 'output-error'], [$step['toolName'], $step['state']]);
        self::assertStringContainsString('Ce filtre prend le pseudonyme', $step['errorText'], 'the error is in the answer\'s language');
        self::assertSame(
            [['type' => 'dynamic-tool', 'toolCallId' => 'call_list', 'toolName' => 'list_resources', 'state' => 'output-available', 'input' => [], 'output' => null]],
            self::tools($this->read($listed)['parts']),
        );
    }

    public function testRejoiningAnAnswerReplaysItsSteps(): void
    {
        $reader = $this->reader($this->send('steps'));
        $seen = $reader->read(self::afterDeltas(1));
        $conversation = SseReader::parts($seen)[0]['messageMetadata']['conversation'];

        $rejoined = SseReader::parts($this->reader($this->request('GET', $conversation.'/stream', self::ANA))->read());
        $reader->read();

        self::assertSame(['tool-input-start', 'tool-input-available', 'tool-output-available'], array_column(self::toolChunks($rejoined), 'type'));
        self::assertSame(['call_list'], array_values(array_unique(array_column(self::toolChunks($rejoined), 'toolCallId'))));
    }

    public function testTheModelsReasoningStreamsAndIsKeptWithTheAnswer(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('think'))->read()));

        self::assertSame(['start', 'start-step', 'reasoning-start', 'reasoning-delta', 'reasoning-delta', 'reasoning-end', 'text-start', 'text-delta', 'text-end', 'finish-step', 'message-metadata', 'finish'], array_column($parts, 'type'), 'the chat asks for the reasoning as a summary');
        self::assertSame('Done.', self::text($parts));
        self::assertSame(
            [['type' => 'step-start'], ['type' => 'reasoning', 'id' => 'r0', 'text' => 'Looking at it.', 'state' => 'done'], ['type' => 'text', 'text' => 'Done.', 'state' => 'done']],
            $this->read($parts[0]['messageMetadata']['message'])['parts'],
        );
    }

    public function testAnAnswerThatAlreadyStreamedReasoningIsNotRetried(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('busy'))->read()));

        self::assertSame(['status' => 'failed', 'errorCode' => 'chat.provider_failed'], array_intersect_key(end($parts)['messageMetadata'], ['status' => 0, 'errorCode' => 0]));
        $stored = $this->read($parts[0]['messageMetadata']['message'])['parts'];
        self::assertCount(1, array_keys(array_column($stored, 'type'), 'reasoning'), 'a retry would stream the reasoning twice');
    }

    public function testACutAfterReasoningOnlyStillCountsAsProgress(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('thinkcut'))->read()));

        self::assertSame('Done.', self::text($parts));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);
    }

    public function testAProposalStreamsAsACardThatOnlyThePersonApplies(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('propose Printer jam'))->read()));

        $requests = array_values(array_filter($parts, static fn (array $part): bool => 'tool-approval-request' === $part['type']));
        self::assertCount(1, $requests);
        [$request] = $requests;
        self::assertSame(['tool-input-start', 'tool-input-available', 'tool-approval-request'], array_column(self::toolChunks($parts), 'type'), 'the proposed change awaits the person, with no output');
        self::assertSame('call_propose', $request['toolCallId']);
        $descriptor = $request['approvalDescriptor'];
        self::assertSame(['tickets.create', 'create', null], [$descriptor['operation'], $descriptor['kind'], $descriptor['target']]);
        self::assertSame('Printer jam', $descriptor['preview']['after']['title']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $descriptor['expiresAt']));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);
        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM ticket'), 'the model proposes, it never writes');

        $answer = $parts[0]['messageMetadata']['message'];
        $stored = self::tools($this->read($answer)['parts']);
        self::assertSame(
            [['type' => 'dynamic-tool', 'toolCallId' => 'call_propose', 'toolName' => 'propose', 'state' => 'approval-requested', 'input' => ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']], 'approval' => ['id' => $request['approvalId'], 'descriptor' => $descriptor]]],
            $stored,
            'the stored answer awaits approval as streamed',
        );

        $applied = $this->request('POST', $answer.'/apply', self::ANA, ['proposal' => $request['approvalId']], ['Accept' => 'application/ld+json'])->toArray();
        self::assertSame(['output-available', true], [$applied['state'], $applied['approval']['approved']]);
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

    public function testAServerToolCallCutAtTheOutputLimitFailsAndTheClientsCallStillResumes(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('cutrun', clientTools: [self::PICK_COLOR]))->read()));

        self::assertContains(['type' => 'tool-output-error', 'toolCallId' => 'srvtoolu_cut', 'errorText' => 'Not finished: the answer ended first.', 'providerExecuted' => true, 'dynamic' => true], $parts);
        self::assertSame(['status' => 'awaiting_client'], end($parts)['messageMetadata']);
        $start = $parts[0]['messageMetadata'];
        self::assertSame(['output-error', 'input-available'], array_column(self::tools($this->read($start['message'])['parts']), 'state'));

        $resumed = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $start['conversation'],
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
            'clientTools' => [self::PICK_COLOR],
            'toolOutputs' => [['toolCallId' => 'call_pick', 'output' => ['colour' => 'teal']]],
        ]))->read()));
        self::assertSame(['status' => 'complete'], end($resumed)['messageMetadata'], 'only the client\'s own call awaits its output');
    }

    public function testALongClientToolDescriptionAndALargeOutputAreAccepted(): void
    {
        $tool = ['description' => str_repeat('d', 1500)] + self::PICK_COLOR;
        $start = self::visible(SseReader::parts($this->reader($this->send('pick', clientTools: [$tool]))->read()))[0]['messageMetadata'];

        $resumed = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $start['conversation'],
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
            'clientTools' => [$tool],
            'toolOutputs' => [['toolCallId' => 'call_pick', 'output' => ['colour' => str_repeat('t', 100 * 1024)]]],
        ]))->read()));

        self::assertSame(['status' => 'complete'], end($resumed)['messageMetadata']);
    }

    public function testTheLocaleOfTheRequestReachesTheWorker(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('filter lina@example.com', 'fr'))->read()));

        self::assertStringContainsString('Ce filtre prend le pseudonyme', self::text($parts), 'a tool refusal is translated for the request');
    }

    public function testAnAnswerCutAtTheOutputLimitGoesOnInTheSameStep(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('cut'))->read()));

        self::assertSame('The start and the end.', self::text($parts));
        self::assertCount(1, array_keys(array_column($parts, 'type'), 'start-step'));
        self::assertSame(['status' => 'complete'], end($parts)['messageMetadata']);
    }

    public function testThinkingBlocksGoBackUnchangedAfterAToolCallAndOnTheNextTurn(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('signed'))->read()));
        self::assertSame('Listing.', implode('', array_column(array_filter($parts, static fn (array $part): bool => 'reasoning-delta' === $part['type']), 'delta')));
        self::assertSame('kept', self::text($parts), 'the signed thinking block and the tool input, an empty object in it, go back with the tool result');

        $next = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $parts[0]['messageMetadata']['conversation'],
            'clientReference' => uniqid('ref-', true),
            'text' => 'replayed',
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
        ]))->read()));
        self::assertSame('kept', self::text($next), 'the stored turn replays them unchanged');
    }

    public function testAWebSearchStreamsThePagesItFoundAsSources(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('search opening hours'))->read()));

        $sources = array_values(array_filter($parts, static fn (array $part): bool => 'source-url' === $part['type']));
        self::assertSame([
            ['type' => 'source-url', 'sourceId' => 's0', 'url' => 'https://example.com/a', 'title' => 'Page A'],
            ['type' => 'source-url', 'sourceId' => 's1', 'url' => 'https://example.com/b', 'title' => 'Page B'],
        ], $sources);
        self::assertSame('Found.', self::text($parts));
        self::assertSame($sources, array_values(array_filter($this->read($parts[0]['messageMetadata']['message'])['parts'], static fn (array $part): bool => 'source-url' === $part['type'])), 'the answer keeps its sources');
    }

    public function testAWebSearchStreamsAndKeepsAProviderExecutedToolPartBesideItsSources(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('search opening hours'))->read()));

        $output = [
            ['url' => 'https://example.com/a', 'title' => 'Page A', 'pageAge' => null, 'type' => 'web_search_result'],
            ['url' => 'https://example.com/b', 'title' => 'Page B', 'pageAge' => null, 'type' => 'web_search_result'],
        ];
        self::assertSame([
            ['type' => 'tool-input-start', 'toolCallId' => 'srvtoolu_1', 'toolName' => 'web_search', 'providerExecuted' => true, 'dynamic' => true],
            ['type' => 'tool-input-available', 'toolCallId' => 'srvtoolu_1', 'toolName' => 'web_search', 'input' => ['query' => 'opening hours'], 'providerExecuted' => true, 'dynamic' => true],
            ['type' => 'tool-output-available', 'toolCallId' => 'srvtoolu_1', 'output' => $output, 'providerExecuted' => true, 'dynamic' => true],
        ], self::toolChunks($parts));
        self::assertSame(['tool-output-available', 'source-url', 'source-url'], array_column(\array_slice($parts, array_search('tool-output-available', array_column($parts, 'type'), true), 3), 'type'), 'the sources follow the result, as the AI SDK sends them');

        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame(['step-start', 'dynamic-tool', 'source-url', 'source-url', 'text'], array_column($answer['parts'], 'type'));
        self::assertSame(['type' => 'dynamic-tool', 'toolCallId' => 'srvtoolu_1', 'toolName' => 'web_search', 'state' => 'output-available', 'input' => ['query' => 'opening hours'], 'providerExecuted' => true, 'output' => $output], $answer['parts'][1], 'no encryptedContent: no client uses it, and the model gets it back from the turn record');
    }

    public function testAWebFetchKeepsThePageItReadWithoutItsText(): void
    {
        $events = $this->reader($this->send('fetch'))->read();
        $parts = self::visible(SseReader::parts($events));

        self::assertSame([
            'type' => 'web_fetch_result',
            'url' => 'https://example.com/hours',
            'retrievedAt' => '2026-12-18T10:00:00Z',
            'content' => ['type' => 'document', 'title' => 'Hours', 'citations' => null, 'source' => ['type' => 'text', 'mediaType' => 'text/plain']],
        ], self::toolChunks($parts)[2]['output']);
        self::assertStringNotContainsString('Open from 9 to 5.', implode("\n", array_column($events, 'data')), 'the page\'s text is not streamed');
        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame(self::toolChunks($parts)[2]['output'], $answer['parts'][1]['output'], 'nor kept in the answer');
        self::assertSame(['step-start', 'dynamic-tool', 'source-url', 'text'], array_column($answer['parts'], 'type'));
    }

    public function testAClearedWebSearchGoesBackAsAnErrorWithoutItsPages(): void
    {
        $answer = (int) basename(SseReader::parts($this->reader($this->send('search opening hours'))->read())[0]['messageMetadata']['message']);
        $conversation = (int) self::em()->getConnection()->fetchOne('SELECT conversation_id FROM conversation_message WHERE id = ?', [$answer]);
        self::em()->getConnection()->executeStatement('UPDATE conversation SET cleared_up_to_message_id = ? WHERE id = ?', [$answer, $conversation]);

        $next = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => '/conversations/'.$conversation,
            'clientReference' => uniqid('ref-', true),
            'text' => 'cleared',
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
        ]))->read()));
        self::assertSame('cleared', self::text($next));
    }

    public function testAGoOnIsNotKeptInTheTurnAndTheCutTextJoinsItsContinuation(): void
    {
        $answer = (int) basename(SseReader::parts($this->reader($this->send('cut'))->read())[0]['messageMetadata']['message']);

        $record = json_decode((string) self::em()->getConnection()->fetchOne('SELECT turn_record FROM conversation_message WHERE id = ?', [$answer]), true);
        self::assertSame([['role' => 'assistant', 'content' => '[{"type":"text","text":"The start and the end."}]']], $record);
    }

    public function testServerToolPausesAreCapped(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('paused'))->read()));

        self::assertSame(['status' => 'failed', 'errorCode' => 'chat.truncated'], array_intersect_key(end($parts)['messageMetadata'], ['status' => 0, 'errorCode' => 0]));
        self::assertCount(ChatStream::MAX_PAUSES + 1, array_keys(array_column($parts, 'type'), 'start-step'));
    }

    public function testAnAnswerAwaitingTheClientFromBeforeTheSdkCannotResume(): void
    {
        $start = self::visible(SseReader::parts($this->reader($this->send('pick', clientTools: [self::PICK_COLOR]))->read()))[0]['messageMetadata'];
        self::em()->getConnection()->executeStatement('UPDATE conversation_message SET turn_record = ? WHERE id = ?', [json_encode([['id' => 'x', 'type' => 'Symfony\AI\Platform\Message\AssistantMessage', 'content' => '']]), (int) basename($start['message'])]);

        $resumed = self::visible(SseReader::parts($this->reader($this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $start['conversation'],
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
            'clientTools' => [self::PICK_COLOR],
            'toolOutputs' => [['toolCallId' => 'call_pick', 'output' => ['colour' => 'teal']]],
        ]))->read()));

        self::assertSame(['status' => 'failed', 'errorCode' => 'chat.not_resumable'], array_intersect_key(end($resumed)['messageMetadata'], ['status' => 0, 'errorCode' => 0]));
    }

    public function testAContextOverTheThresholdIsTrimmedAndTheNextRequestIsSmaller(): void
    {
        $contexts = $this->contextsOf($this->converse(['long', 'long', 'long', 'long']));

        self::assertGreaterThan(3000, $contexts[2], 'the third answer takes the context over the threshold');
        self::assertLessThan($contexts[2], $contexts[3], 'the next request is smaller');
        self::assertSame(['A summary.', $this->idOfAnswer(2)], self::em()->getConnection()->fetchNumeric('SELECT summary, summary_up_to_message_id FROM conversation'), 'the turns before the kept one are summarized');
    }

    public function testATrimmingWhoseSummaryFailsStillClearsTheTrimmedResults(): void
    {
        $this->converse(['long unsummarized', 'long unsummarized', 'long unsummarized']);

        $trimmed = $this->eventually(static fn (): ?array => self::em()->getConnection()->fetchNumeric('SELECT summary, cleared_up_to_message_id FROM conversation WHERE cleared_up_to_message_id IS NOT NULL') ?: null);
        self::assertSame([null, $this->idOfAnswer(2)], $trimmed, 'the trimming after the third answer ran after its stream ended');
    }

    public function testNoTrimmingIsPaidForWhenWhatItKeepsIsAlreadyOverTheThreshold(): void
    {
        // The worker takes the third question once it is done with the second answer, trimming included.
        $contexts = $this->contextsOf($this->converse(['long', str_repeat("Background line.\n", 440).'long', 'hello']));

        self::assertGreaterThan(3000, $contexts[1], 'the second question, which a trimming keeps, takes the context over the threshold');
        self::assertSame([null, null, null], self::em()->getConnection()->fetchNumeric('SELECT summary, summary_up_to_message_id, cleared_up_to_message_id FROM conversation'));
        self::assertSame($contexts[1], (int) self::em()->getConnection()->fetchOne('SELECT usage_input FROM conversation_message WHERE id = ?', [$this->idOfAnswer(2)]), 'no summary call was charged to the answer');
    }

    /**
     * @param non-empty-list<string> $questions
     *
     * @return string the conversation's IRI
     */
    private function converse(array $questions): string
    {
        $conversation = SseReader::parts($this->reader($this->send(array_shift($questions)))->read())[0]['messageMetadata']['conversation'];
        foreach ($questions as $question) {
            $this->reader($this->request('POST', '/conversation_messages', self::ANA, [
                'conversation' => $conversation,
                'clientReference' => uniqid('ref-', true),
                'text' => $question,
                'context' => ['locale' => 'en', 'timezone' => 'UTC'],
            ]))->read();
        }

        return $conversation;
    }

    /** @return list<int> the context of each answer, oldest first, once the worker is done with the last */
    private function contextsOf(string $conversation): array
    {
        $sql = 'SELECT usage_context FROM conversation_message WHERE conversation_id = ? AND role = \'assistant\' ORDER BY id';

        return array_map(intval(...), self::em()->getConnection()->fetchFirstColumn($sql, [(int) basename($conversation)]));
    }

    private function idOfAnswer(int $nth): int
    {
        return (int) self::em()->getConnection()->fetchOne('SELECT id FROM conversation_message WHERE role = \'assistant\' ORDER BY id OFFSET ?', [$nth - 1]);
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
    private static function toolChunks(array $parts): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => str_starts_with($part['type'], 'tool-')));
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function tools(array $parts): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => 'dynamic-tool' === $part['type']));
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
