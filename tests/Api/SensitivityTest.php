<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Contact;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SensitivityTest extends FoundryApiTestCase
{
    private Contact $lead;

    private Contact $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = new Contact('Lead', 'lead@example.com', '0600000001');
        $this->lead->note = 'met in March';
        $this->member = new Contact('Member', 'member@example.com', '0600000002', manager: $this->lead);
        self::persist($this->lead, $this->member);
        self::em()->clear();
    }

    public function testADirectCallerReadsTheRealValues(): void
    {
        $member = self::get('/contacts/'.$this->member->id, 'admin');

        self::assertSame('member@example.com', $member['email']);
        self::assertSame('0600000002', $member['mobile']);
        self::assertSame('lead@example.com', $member['manager']['email']);
        self::assertSame('met in March', $member['manager']['note']);
    }

    public function testTheChatGetsEveryTreatmentOnTheRecordAndItsNestedRecords(): void
    {
        $member = $this->asChat('/contacts/'.$this->member->id, 'admin');

        self::assertSame($this->pseudonym('member@example.com'), $member['email']);
        self::assertArrayNotHasKey('mobile', $member, 'a hidden field is matched by its serialized name');
        self::assertSame('Member', $member['name'], 'an unmarked field reaches the chat');
        self::assertSame($this->pseudonym('lead@example.com'), $member['manager']['email']);
        self::assertArrayNotHasKey('mobile', $member['manager']);
        self::assertSame($this->pseudonym('met in March'), $member['manager']['note']);
    }

    public function testTheChatGetsTheTreatmentsOnEveryItemOfACollection(): void
    {
        $contacts = $this->asChat('/contacts', 'admin')['member'];

        self::assertSame([$this->pseudonym('lead@example.com'), $this->pseudonym('member@example.com')], array_column($contacts, 'email'));
        self::assertSame([], array_column($contacts, 'mobile'));
        self::assertSame($this->pseudonym('lead@example.com'), $contacts[1]['manager']['email']);
    }

    public function testAFieldUnderApiPropertySecurityStaysDeniedWhateverTheCaller(): void
    {
        self::assertArrayNotHasKey('note', self::get('/contacts/'.$this->lead->id));
        self::assertArrayNotHasKey('note', $this->asChat('/contacts/'.$this->lead->id, 'user'));
        self::assertSame($this->pseudonym('met in March'), $this->asChat('/contacts/'.$this->lead->id, 'admin')['note']);
    }

    public function testACallerTheContextDoesNotNameGetsTheTreatments(): void
    {
        $normalizer = self::getContainer()->get('serializer');
        \assert($normalizer instanceof NormalizerInterface);
        $member = $normalizer->normalize(self::em()->find(Contact::class, $this->member->id), 'jsonld', ['groups' => ['contact:read']]);
        \assert(\is_array($member));

        self::assertSame($this->pseudonym('member@example.com'), $member['email']);
        self::assertArrayNotHasKey('mobile', $member);
    }

    public function testADirectCallerFiltersOnTheRealValue(): void
    {
        self::assertSame(['Member'], array_column(self::get('/contacts?email=member@example.com')['member'], 'name'));
    }

    public function testTheChatFiltersOnThePseudonymItWasServed(): void
    {
        $served = $this->asChat('/contacts?email='.$this->pseudonym('member@example.com'), 'user');

        self::assertSame(['Member'], array_column($served['member'], 'name'));
        self::assertSame([], $this->asChat('/contacts?email=psu_unknown', 'user')['member']);
    }

    public function testTheChatCannotConfirmAGuessedRealValue(): void
    {
        $response = $this->chatRequest('/contacts?email=member@example.com', 'user');

        self::assertSame(422, $response['status']);
        self::assertSame('filter.pseudonym_expected', $response['body']['detail'], 'the app translates the key in its errors domain');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        \assert($translator instanceof TranslatorInterface);
        foreach (['en', 'fr', 'ar'] as $locale) {
            self::assertNotSame('filter.pseudonym_expected', $translator->trans('filter.pseudonym_expected', [], 'errors', $locale));
        }
    }

    private function pseudonym(string $value): string
    {
        $pseudonyms = self::getContainer()->get(PseudonymService::class);
        \assert($pseudonyms instanceof PseudonymService);

        return $pseudonyms->pseudonymize($value);
    }

    /** @return array<string, mixed> */
    private function asChat(string $uri, string $user): array
    {
        $response = $this->chatRequest($uri, $user);
        self::assertSame(200, $response['status'], json_encode($response['body'], \JSON_THROW_ON_ERROR));

        return $response['body'];
    }

    /**
     * The chat reads in process, as the person, through a sub-request: the firewall leaves it alone.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function chatRequest(string $uri, string $user): array
    {
        $kernel = self::$kernel;
        \assert($kernel instanceof Kernel);
        // The first boot after a request resets the services, the token included.
        $kernel->boot();

        $roles = 'admin' === $user ? ['ROLE_ADMIN'] : ['ROLE_USER'];
        $identity = self::getContainer()->get(ChatIdentityInterface::class);
        \assert($identity instanceof ChatIdentityInterface);
        $identity->actAsChat(new InMemoryUser($user, null, $roles));

        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push(Request::create('/'));
        $response = $kernel->handle(Request::create($uri, server: ['HTTP_ACCEPT' => 'application/ld+json']), HttpKernelInterface::SUB_REQUEST);
        $requestStack->pop();

        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($body));

        return ['status' => $response->getStatusCode(), 'body' => $body];
    }
}
