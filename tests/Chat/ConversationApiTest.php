<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use ApiPlatform\Test\Client;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;

final class ConversationApiTest extends FoundryApiTestCase
{
    private const string SSE = 'text/event-stream';

    private const string JSONLD = 'application/ld+json';

    private User $ana;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = new User('ana@example.com');
        $this->bob = new User('bob@example.com');
        self::persist($this->ana, $this->bob);
    }

    public function testEachPersonListsAndReadsOnlyTheirOwnConversations(): void
    {
        [$conversation, $question, $answer] = $this->answered($this->ana, 'How many?');
        $this->answered($this->bob, 'And mine?');

        $listed = self::as('ana@example.com')->request('GET', '/conversations')->toArray();
        self::assertSame(['/conversations/'.$conversation->getId()], array_column($listed['member'], '@id'));

        $read = self::as('ana@example.com')->request('GET', '/conversations/'.$conversation->getId())->toArray();
        self::assertSame(['/conversation_messages/'.$question->getId(), '/conversation_messages/'.$answer->getId()], array_column($read['messages'], '@id'));
        self::assertSame('How many?', $read['messages'][0]['parts'][0]['text']);
    }

    public function testAnotherPersonCannotReachAConversation(): void
    {
        [$conversation, $question, $answer] = $this->answered($this->ana, 'How many?');
        $bob = self::as('bob@example.com');

        foreach ([
            ['GET', '/conversations/'.$conversation->getId(), self::JSONLD],
            ['GET', '/conversations/'.$conversation->getId().'/stream', self::SSE],
            ['PATCH', '/conversations/'.$conversation->getId(), self::JSONLD],
            ['DELETE', '/conversations/'.$conversation->getId(), self::JSONLD],
            ['GET', '/conversation_messages/'.$answer->getId(), self::JSONLD],
            ['POST', '/conversation_messages/'.$answer->getId().'/stop', self::JSONLD],
            ['POST', '/conversation_messages/'.$question->getId().'/regenerate', self::SSE],
            ['POST', '/conversation_messages/'.$answer->getId().'/select', self::JSONLD],
        ] as [$method, $uri, $accept]) {
            $bob->request($method, $uri, ['json' => 'PATCH' === $method ? ['title' => 'Mine'] : [], 'headers' => ['Accept' => $accept, 'Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json']]);
            self::assertResponseStatusCodeSame(404, $method.' '.$uri);
        }

        $bob->request('POST', '/conversation_messages', ['json' => self::message($conversation, 'Let me in'), 'headers' => ['Accept' => self::SSE]]);
        self::assertResponseStatusCodeSame(400, 'another person\'s conversation is not an IRI bob can send to');
    }

    public function testThePersonRenamesAndDeletesTheirConversation(): void
    {
        [$conversation] = $this->answered($this->ana, 'How many?');
        $uri = '/conversations/'.$conversation->getId();

        $renamed = self::as('ana@example.com')->request('PATCH', $uri, ['json' => ['title' => '  Counts  '], 'headers' => ['Content-Type' => 'application/merge-patch+json']])->toArray();
        self::assertSame('Counts', $renamed['title']);

        self::as('ana@example.com')->request('DELETE', $uri);
        self::assertResponseStatusCodeSame(204);
        self::as('ana@example.com')->request('GET', $uri);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::as('ana@example.com')->request('GET', '/conversations')->toArray()['member']);
    }

    public function testTheStreamOfAConversationWithNoAnswerBeingWrittenIsEmpty(): void
    {
        [$conversation] = $this->answered($this->ana, 'How many?');

        self::as('ana@example.com')->request('GET', '/conversations/'.$conversation->getId().'/stream', ['headers' => ['Accept' => self::SSE]]);

        self::assertResponseStatusCodeSame(204);
    }

    public function testStoppingAQueuedAnswerEndsItAtOnce(): void
    {
        $now = new \DateTimeImmutable();
        $conversation = new Conversation($this->ana, $now);
        $question = ConversationMessage::fromPerson($conversation, 'How many?', 'ref-1', ['locale' => 'en', 'timezone' => 'UTC'], $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        self::persist($conversation, $question, $answer);
        $conversation->startAnswer($answer, $now);
        self::em()->flush();

        $stopped = self::as('ana@example.com')->request('POST', '/conversation_messages/'.$answer->getId().'/stop', ['json' => []])->toArray();

        self::assertSame('interrupted', $stopped['status']);
        $events = self::getContainer()->get(ConversationMessageEventRepository::class);
        \assert($events instanceof ConversationMessageEventRepository);
        self::assertSame(['abort', 'finish', '[DONE]'], array_map(static fn (string $data): string => json_decode($data, true)['type'] ?? $data, array_column($events->after((int) $answer->getId(), 0), 'data')));
    }

    public function testASpentBudgetRefusesTheMessageWithATranslatedProblem(): void
    {
        $now = new \DateTimeImmutable();
        $conversation = new Conversation($this->ana, $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        $answer->finish(ConversationMessageStatus::Complete, null, [], [], new TokenSpend('test-chat', 100_000));
        self::persist($conversation, $answer);

        $response = self::as('ana@example.com')->request('POST', '/conversation_messages', ['json' => self::message(null, 'How many?', 'fr'), 'headers' => ['Accept' => self::SSE, 'Accept-Language' => 'fr']]);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        $problem = $response->toArray(false);
        self::assertSame('chat.personal_budget_exhausted', $problem['reason']);
        self::assertSame('Vous avez atteint votre quota mensuel du chat. Il se renouvelle le mois prochain.', $problem['detail']);
    }

    public function testAMessageIsValidatedBeforeAnythingIsWritten(): void
    {
        $tool = ['name' => 'get_item', 'description' => 'Mine', 'inputSchema' => ['type' => 'object']];
        $body = ['clientTools' => [$tool]] + self::message(null, 'How many?', 'de');

        $violations = self::as('ana@example.com')->request('POST', '/conversation_messages', ['json' => $body, 'headers' => ['Accept' => self::SSE]])->toArray(false)['violations'];

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['context.locale', 'clientTools[0].name'], array_column($violations, 'propertyPath'));
        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM conversation'));
    }

    public function testTheChatNeitherListsNorReadsTheChatItself(): void
    {
        [$conversation] = $this->answered($this->ana, 'How many?');
        $identity = self::getContainer()->get(ChatIdentityInterface::class);
        \assert($identity instanceof ChatIdentityInterface);
        $identity->actAsChat($this->ana);
        $toolbox = self::getContainer()->get(Toolbox::class);
        \assert($toolbox instanceof Toolbox);

        self::assertStringNotContainsString('conversation', $toolbox->call('list_resources', [], $conversation)->text);
        self::assertSame('unknown_resource', $toolbox->call('query_collection', ['resource' => 'conversations'], $conversation)->meta['declined']['reason'] ?? null);
    }

    /** @return array{Conversation, ConversationMessage, ConversationMessage} */
    private function answered(User $user, string $text): array
    {
        $now = new \DateTimeImmutable();
        $conversation = new Conversation($user, $now);
        $question = ConversationMessage::fromPerson($conversation, $text, uniqid('ref-', true), ['locale' => 'en', 'timezone' => 'UTC'], $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        $answer->finish(ConversationMessageStatus::Complete, null, [['type' => 'text', 'text' => 'Three.']], [], new TokenSpend());
        self::persist($conversation, $question, $answer);

        return [$conversation, $question, $answer];
    }

    /** @return array<string, mixed> */
    private static function message(?Conversation $conversation, string $text, string $locale = 'en'): array
    {
        return [
            'conversation' => null === $conversation ? null : '/conversations/'.$conversation->getId(),
            'clientReference' => uniqid('ref-', true),
            'text' => $text,
            'context' => ['locale' => $locale, 'timezone' => 'UTC'],
        ];
    }

    private static function as(string $email): Client
    {
        return self::createClient(defaultOptions: ['headers' => ['X-User' => $email, 'Accept' => 'application/ld+json']]);
    }
}
