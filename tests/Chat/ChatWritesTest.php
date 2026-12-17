<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use ApiPlatform\Test\Client;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Entity\TokenSpend;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessageStatus;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Contact;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Ticket;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;
use Mibtech\FoundryBundle\Tests\Fixtures\Extension\NoTicketClosing;
use Mibtech\FoundryBundle\Tests\Fixtures\State\TicketMailbox;
use Mibtech\FoundryBundle\Tests\Fixtures\TestKernel;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ChatWritesTest extends FoundryApiTestCase
{
    private const string ANA = 'ana@example.com';

    private const array AGENT = ['ROLE_USER', 'ROLE_TICKETS'];

    private User $ana;

    private Conversation $conversation;

    private Contact $lina;

    private string $environment = 'test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = new User(self::ANA, self::AGENT);
        $this->lina = new Contact('Lina', 'lina@example.com', '+212600000000');
        $this->conversation = new Conversation($this->ana, new \DateTimeImmutable());
        self::persist($this->ana, $this->lina, $this->conversation);
    }

    public function testListResourcesDescribesTheWritesThePersonMayProposeWithTheirFields(): void
    {
        $tickets = self::ok($this->call('list_resources', ['resource' => 'tickets']));

        $writes = array_column($tickets['writes'], null, 'operation');
        self::assertSame(['create', 'update'], array_keys($writes), 'a delete needs a right the person lacks');
        self::assertSame(['kind' => 'create', 'purpose' => 'Open a ticket.'], array_intersect_key($writes['create'], ['kind' => 0, 'purpose' => 0]));
        $fields = array_column($writes['create']['fields'], null, 'name');
        self::assertSame(['title', 'contact'], array_keys($fields), 'a sensitive field is never offered for writing');
        self::assertSame(['name' => 'title', 'type' => 'string', 'required' => true], $fields['title']);
        self::assertSame(['name' => 'contact', 'type' => 'relation', 'to' => 'contacts'], $fields['contact']);
        self::assertSame([['operation' => 'close', 'reason' => NoTicketClosing::REASON]], $tickets['notOffered']);

        $asAdmin = self::ok($this->call('list_resources', ['resource' => 'tickets'], new User('boss@example.com', ['ROLE_ADMIN'])));
        self::assertContains('delete', array_column($asAdmin['writes'], 'operation'));
    }

    public function testAProposalDryRunsTheWriteAndLeavesNoDataAndNoSideEffect(): void
    {
        $proposed = self::ok($this->call('propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam', 'contact' => '/contacts/'.$this->lina->id]]));

        self::assertMatchesRegularExpression('/^prp_[0-9a-f]{16}$/', $proposed['proposal']);
        self::assertSame(['tickets.create', null, 600], [$proposed['operation'], $proposed['target'], $proposed['expiresIn']]);
        self::assertNull($proposed['preview']['before']);
        self::assertSame(['@id' => null, 'title' => 'Printer jam'], array_intersect_key($proposed['preview']['after'], ['@id' => 0, 'title' => 0]));
        self::assertStringContainsString('Apply', $proposed['next']);
        self::assertSame([], $this->mailbox()->sent, 'the operation\'s processor never ran');
        self::em()->flush();
        self::assertSame(0, self::tickets(), 'nothing a later flush could write');

        $row = self::em()->getConnection()->fetchAssociative('SELECT user_id, conversation_id, operation, status FROM write_proposal WHERE reference = ?', [$proposed['proposal']]);
        self::assertSame(['user_id' => $this->ana->id, 'conversation_id' => $this->conversation->getId(), 'operation' => 'tickets.create', 'status' => 'pending'], $row);
    }

    public function testAnUpdateProposalPreviewsTheRecordAndLeavesItAsItWas(): void
    {
        $ticket = $this->ticket('Old title');

        $proposed = self::ok($this->call('propose', ['resource' => 'tickets', 'operation' => 'update', 'target' => '/tickets/'.$ticket->id, 'payload' => ['title' => 'New title']]));

        self::assertSame(['Old title', 'New title'], [$proposed['preview']['before']['title'], $proposed['preview']['after']['title']]);
        self::assertSame(self::pseudonym('max@example.com'), $proposed['preview']['before']['requesterEmail'], 'the preview is read as the chat');
        self::assertStringNotContainsString('max@example.com', json_encode($proposed, \JSON_THROW_ON_ERROR));
        self::em()->flush();
        self::assertSame('Old title', self::em()->getConnection()->fetchOne('SELECT title FROM ticket'));
    }

    public function testAWriteThePersonMayNotMakeIsRefusedAtProposeAndKeepsNoProposal(): void
    {
        $reader = new User('reader@example.com');
        self::persist($reader);

        self::assertDeclined('unknown_operation', $this->call('propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'x']], $reader));
        self::assertDeclined('validation', $this->call('propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => '']]), 'the API\'s own rules run on a dry run');
        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM write_proposal'));
    }

    public function testAnExcludedOperationIsRefusedWithItsReason(): void
    {
        $ticket = $this->ticket('Open');

        $refused = $this->call('propose', ['resource' => 'tickets', 'operation' => 'close', 'target' => '/tickets/'.$ticket->id]);

        self::assertDeclined('operation_not_offered', $refused);
        self::assertStringContainsString(NoTicketClosing::REASON, $refused->text);
    }

    public function testASensitiveFieldCannotBeSetThroughAProposal(): void
    {
        foreach (['requesterEmail' => 'me@example.com', 'secretNote' => 'the code is 1234'] as $field => $value) {
            $refused = $this->call('propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'x', $field => $value]]);
            self::assertDeclined('not_writable_field', $refused, $field);
            self::assertStringNotContainsString($value, $refused->text);
        }
        self::assertDeclined('invalid_value', $this->call('propose', ['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'x', 'contact' => ['name' => 'New', 'email' => 'new@example.com']]]), 'a relation takes an @id, never a record written through it');
        self::assertSame(0, (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM write_proposal'));
    }

    public function testThePersonAppliesAProposalOnceAndTheRecordIsWrittenAsThem(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        $reference = $answer->getPartsAsSent()[1]['approval']['id'];

        $applied = $this->apply($answer, $reference);

        self::assertSame(200, $applied->getStatusCode());
        $part = $applied->toArray();
        self::assertSame(['dynamic-tool', 'propose', $reference, 'output-available', true], [$part['type'], $part['toolName'], $part['approval']['id'], $part['state'], $part['approval']['approved']]);
        self::assertSame('Printer jam', $part['output']['applied']['title']);
        self::assertSame(['Printer jam', self::ANA], self::em()->getConnection()->fetchNumeric('SELECT title, opened_by FROM ticket'));
        self::assertSame(['Printer jam'], $this->mailbox()->sent);

        $again = $this->apply($answer, $reference);
        self::assertSame([409, 'proposal.already_applied'], [$again->getStatusCode(), $again->toArray(false)['reason']]);
        self::assertSame(1, self::tickets(), 'a second apply writes nothing');

        $shown = $this->as(self::ANA)->request('GET', '/conversation_messages/'.$answer->getId())->toArray();
        self::assertSame(['output-available', 'Printer jam'], [$shown['parts'][1]['state'], $shown['parts'][1]['output']['applied']['title']], 'a stored proposal shows what became of it');

        $proposals = self::getContainer()->get(ChatProposals::class);
        \assert($proposals instanceof ChatProposals);
        $conversation = self::em()->find(Conversation::class, $this->conversation->getId());
        \assert($conversation instanceof Conversation);
        self::assertSame([\sprintf('Proposal %s (tickets.create new record): applied by the person.', $reference)], $proposals->outcomesOf($conversation), 'the next question tells the model');
    }

    public function testRightsRemovedAfterTheProposalAreCheckedAtApply(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        self::em()->getConnection()->executeStatement('UPDATE app_user SET roles = ? WHERE id = ?', ['["ROLE_USER"]', $this->ana->id]);

        $refused = $this->apply($answer, $answer->getPartsAsSent()[1]['approval']['id']);

        self::assertSame([403, 'proposal.denied'], [$refused->getStatusCode(), $refused->toArray(false)['reason']]);
        self::assertSame(['output-error', 'You are no longer allowed to make this change.'], [$refused->toArray(false)['proposal']['state'], $refused->toArray(false)['proposal']['errorText']]);
        self::assertSame(0, self::tickets());
    }

    public function testAnotherPersonCannotApplyAProposal(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        self::persist(new User('bob@example.com', self::AGENT));

        self::assertSame(404, $this->apply($answer, $answer->getPartsAsSent()[1]['approval']['id'], 'bob@example.com')->getStatusCode());
        self::assertSame(0, self::tickets());
    }

    public function testAProposalIsAppliedOnlyFromItsOwnConversation(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        $part = $answer->getPartsAsSent()[1];
        $other = new Conversation($answer->getConversation()->getUser(), new \DateTimeImmutable());
        $elsewhere = $this->answer($other, [$part]);

        $refused = $this->apply($elsewhere, $part['approval']['id']);

        self::assertSame([404, 'proposal.unknown_proposal'], [$refused->getStatusCode(), $refused->toArray(false)['reason']], 'the proposal is bound to its conversation, even with its card copied');
        self::assertSame(0, self::tickets());
    }

    public function testAnExpiredProposalIsRefused(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        self::em()->getConnection()->executeStatement("UPDATE write_proposal SET expires_at = now() - interval '1 second'");

        $refused = $this->apply($answer, $answer->getPartsAsSent()[1]['approval']['id'], locale: 'fr');

        self::assertSame([410, 'proposal.expired'], [$refused->getStatusCode(), $refused->toArray(false)['reason']]);
        self::assertSame('Cette proposition a expiré ; rien n’a été écrit. Demandez-la à nouveau.', $refused->toArray(false)['detail']);
        self::assertSame(['output-denied', false, 'Cette proposition a expiré ; rien n’a été écrit. Demandez-la à nouveau.'], [$refused->toArray(false)['proposal']['state'], $refused->toArray(false)['proposal']['approval']['approved'], $refused->toArray(false)['proposal']['approval']['reason']], 'an expired proposal is shown as denied');
        self::assertSame(0, self::tickets());
    }

    public function testTheKillSwitchTakesProposeAwayAndRefusesApply(): void
    {
        $answer = $this->proposed(['resource' => 'tickets', 'operation' => 'create', 'payload' => ['title' => 'Printer jam']]);
        $this->environment = TestKernel::WRITES_OFF;
        self::bootKernel(['environment' => $this->environment]);

        self::assertNotContains('propose', array_map(static fn ($tool): string => $tool->name(), self::toolbox()->tools()));
        self::assertArrayNotHasKey('writes', self::ok($this->call('list_resources', ['resource' => 'tickets'])));
        $refused = $this->apply($answer, $answer->getPartsAsSent()[1]['approval']['id']);
        self::assertSame([503, 'proposal.writes_disabled'], [$refused->getStatusCode(), $refused->toArray(false)['reason']]);
        self::assertSame(0, self::tickets());
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $tool, array $arguments, ?User $user = null): ToolResult
    {
        $user ??= $this->ana;
        $identity = self::getContainer()->get(ChatIdentityInterface::class);
        \assert($identity instanceof ChatIdentityInterface);
        $identity->actAsChat($user);

        return self::toolbox()->call($tool, $arguments, $user === $this->ana ? $this->conversation : new Conversation($user, new \DateTimeImmutable()));
    }

    /** @param array<string, mixed> $arguments */
    private function proposed(array $arguments): ConversationMessage
    {
        $result = $this->call('propose', $arguments);
        self::ok($result);
        $approval = $result->meta[ToolResult::PROPOSAL_META];
        \assert(\is_array($approval));
        $conversation = self::em()->find(Conversation::class, $this->conversation->getId());
        \assert($conversation instanceof Conversation);

        return $this->answer($conversation, [['type' => 'dynamic-tool', 'toolCallId' => 'call_propose', 'toolName' => 'propose', 'state' => 'approval-requested', 'input' => $arguments, 'approval' => $approval]]);
    }

    /** @param list<array<string, mixed>> $parts */
    private function answer(Conversation $conversation, array $parts): ConversationMessage
    {
        $now = new \DateTimeImmutable();
        $question = ConversationMessage::fromPerson($conversation, 'Open a ticket', uniqid('ref-', true), ['locale' => 'en', 'timezone' => 'UTC'], $now);
        $answer = ConversationMessage::answerTo($conversation, $now);
        $answer->finish(ConversationMessageStatus::Complete, null, [['type' => 'step-start'], ...$parts], [], new TokenSpend());
        self::persist($conversation, $question, $answer);

        return $answer;
    }

    private function apply(ConversationMessage $answer, string $reference, string $user = self::ANA, string $locale = 'en'): ResponseInterface
    {
        return $this->as($user)->request('POST', '/conversation_messages/'.$answer->getId().'/apply', [
            'json' => ['proposal' => $reference],
            'headers' => ['Accept-Language' => $locale],
        ]);
    }

    private function ticket(string $title): Ticket
    {
        $ticket = new Ticket();
        $ticket->title = $title;
        $ticket->requesterEmail = 'max@example.com';
        self::persist($ticket);

        return $ticket;
    }

    private function mailbox(): TicketMailbox
    {
        $mailbox = self::getContainer()->get(TicketMailbox::class);
        \assert($mailbox instanceof TicketMailbox);

        return $mailbox;
    }

    private static function toolbox(): Toolbox
    {
        $toolbox = self::getContainer()->get(Toolbox::class);
        \assert($toolbox instanceof Toolbox);

        return $toolbox;
    }

    private static function tickets(): int
    {
        return (int) self::em()->getConnection()->fetchOne('SELECT count(*) FROM ticket');
    }

    private function as(string $email): Client
    {
        return self::createClient(['environment' => $this->environment], defaultOptions: ['headers' => ['X-User' => $email, 'Accept' => 'application/ld+json']]);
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

    private static function assertDeclined(string $reason, ToolResult $result, string $message = ''): void
    {
        self::assertTrue($result->isError, $message.' '.$result->text);
        self::assertSame($reason, $result->meta['declined']['reason'] ?? null, $message.' '.$result->text);
    }
}
