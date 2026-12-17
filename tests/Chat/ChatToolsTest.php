<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Extension\ChatIdentityInterface;
use Mibtech\FoundryBundle\Chat\Tool\Toolbox;
use Mibtech\FoundryBundle\Chat\Tool\ToolResult;
use Mibtech\FoundryBundle\Sensitivity\PseudonymService;
use Mibtech\FoundryBundle\Tests\Api\FoundryApiTestCase;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Contact;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Order;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Region;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Visit;
use Mibtech\FoundryBundle\Tests\Fixtures\Extension\OutageProvider;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChatToolsTest extends FoundryApiTestCase
{
    private Contact $ana;

    private Visit $visit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = new Contact('Ana', 'ana@example.com', '0600000001');
        $this->visit = new Visit($this->ana, 'done', 'back pain', 'B12', new \DateTimeImmutable('2026-11-02'), '40.00');
        self::persist($this->ana, $this->visit);
        self::em()->clear();
    }

    public function testListResourcesNamesOnlyTheListsThePersonMayRead(): void
    {
        $asUser = array_column(self::ok($this->call('user', 'list_resources'))['resources'], null, 'resource');
        $asAdmin = array_column(self::ok($this->call('admin', 'list_resources'))['resources'], 'resource');

        self::assertArrayNotHasKey('regions', $asUser);
        self::assertContains('regions', $asAdmin);
        self::assertSame(['resource' => 'visits', 'purpose' => "A contact's visits.", 'aggregate' => true], $asUser['visits']);
        self::assertFalse($asUser['contacts']['aggregate']);
        self::assertArrayNotHasKey('orders/aggregate', $asUser, 'an aggregate is reached through its list');
    }

    public function testListResourcesDescribesAListWithoutWhatTheChatMayNotUse(): void
    {
        $visits = self::ok($this->call('user', 'list_resources', ['resource' => 'visits']));

        self::assertSame([['name' => 'status', 'description' => 'The visit status.'], ['name' => 'reason']], $visits['filters'], 'a hidden field is no filter');
        self::assertSame(['visitedAt'], $visits['sort'], 'a treated field is no sort key');
        $fields = array_column($visits['fields'], null, 'name');
        self::assertArrayNotHasKey('room', $fields);
        self::assertSame(['name' => 'contact', 'type' => 'relation', 'to' => 'contacts'], $fields['contact']);
        self::assertSame('pseudonymized: a stable stand-in, not the real value; filter with it', $fields['reason']['note']);
        self::assertSame('decimal', $fields['cost']['type']);
        self::assertSame('date', $fields['visitedAt']['type']);
        self::assertTrue($visits['item']);
        self::assertSame(['contact', 'status', 'visitedAt'], self::sorted($visits['aggregate']['groupBy']), 'a sensitive field is never an aggregate key');
        self::assertSame(['cost'], $visits['aggregate']['measures']);

        $contacts = array_column(self::ok($this->call('user', 'list_resources', ['resource' => 'contacts']))['fields'], null, 'name');
        self::assertArrayNotHasKey('mobile', $contacts, 'a hidden field is matched by its serialized name');
    }

    public function testListResourcesDoesNotDescribeAListThePersonMayNotRead(): void
    {
        self::assertDeclined('unknown_resource', $this->call('user', 'list_resources', ['resource' => 'regions']));
        self::assertSame('regions', self::ok($this->call('admin', 'list_resources', ['resource' => 'regions']))['resource']);
    }

    public function testGetItemServesTheRecordWithEveryTreatment(): void
    {
        $visit = self::ok($this->call('user', 'get_item', ['iri' => '/visits/'.$this->visit->id]));

        self::assertSame($this->pseudonym('back pain'), $visit['reason']);
        self::assertArrayNotHasKey('room', $visit);
        self::assertSame($this->pseudonym('ana@example.com'), $visit['contact']['email']);
        self::assertArrayNotHasKey('mobile', $visit['contact']);
        self::assertArrayNotHasKey('@type', $visit);
        self::assertSame('/visits/'.$this->visit->id, $visit['@id']);
    }

    public function testGetItemReadsWithThePersonsRights(): void
    {
        $region = new Region('North');
        $customer = new Customer('Acme');
        $customer->segment = 'gold';
        self::persist($region, $customer);

        self::assertDeclined('not_found', $this->call('user', 'get_item', ['iri' => '/regions/'.$region->id]));
        self::assertSame('North', self::ok($this->call('admin', 'get_item', ['iri' => '/regions/'.$region->id]))['name']);
        self::assertArrayNotHasKey('segment', self::ok($this->call('user', 'get_item', ['iri' => '/customers/'.$customer->id])));
        self::assertSame('gold', self::ok($this->call('admin', 'get_item', ['iri' => '/customers/'.$customer->id]))['segment']);
    }

    public function testGetItemFollowsOnlyARecordLink(): void
    {
        self::assertDeclined('iri_out_of_boundary', $this->call('user', 'get_item', ['iri' => '/visits']));
        self::assertDeclined('iri_out_of_boundary', $this->call('user', 'get_item', ['iri' => '/nowhere/1']));
        self::assertDeclined('not_found', $this->call('user', 'get_item', ['iri' => '/visits/999999']));
    }

    public function testQueryCollectionServesTheItemsWithEveryTreatment(): void
    {
        $page = self::ok($this->call('user', 'query_collection', ['resource' => 'visits']));

        self::assertSame('visits', $page['resource']);
        self::assertSame(1, $page['totalItems']);
        self::assertSame($this->pseudonym('back pain'), $page['items'][0]['reason']);
        self::assertArrayNotHasKey('room', $page['items'][0]);
        self::assertSame($this->pseudonym('ana@example.com'), $page['items'][0]['contact']['email']);
        self::assertArrayNotHasKey('mobile', $page['items'][0]['contact']);
        self::assertSame(['returned' => 1, 'total' => 1, 'page' => 1, 'pagesRemaining' => 0, 'lastPage' => true, 'overBound' => false], $page['coverage']);
        self::assertNull($page['guidance']);
    }

    public function testQueryCollectionReadsWithThePersonsRightsAndTheDoctrineExtensions(): void
    {
        $shown = new Customer('Shown');
        $shown->segment = 'gold';
        self::persist(new Region('North'), $shown, new Customer('Hidden', hidden: true));

        self::assertDeclined('unknown_resource', $this->call('user', 'query_collection', ['resource' => 'regions']));
        self::assertSame(['North'], array_column(self::ok($this->call('admin', 'query_collection', ['resource' => 'regions']))['items'], 'name'));

        $customers = self::ok($this->call('user', 'query_collection', ['resource' => 'customers']))['items'];
        self::assertSame(['Shown'], array_column($customers, 'name'));
        self::assertArrayNotHasKey('segment', $customers[0]);
        self::assertSame(['gold'], array_column(self::ok($this->call('admin', 'query_collection', ['resource' => 'customers']))['items'], 'segment'));
    }

    public function testQueryCollectionRefusesATreatedFieldAsAFilterOrASortKey(): void
    {
        self::assertDeclined('withheld_filter', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['room' => 'B12']]));
        self::assertDeclined('pseudonymized_filter', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['order' => ['reason' => 'asc']]]));
        self::assertDeclined('pseudonymized_filter', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['reason' => ['back pain', 'flu']]]));
        self::assertDeclined('refused_by_resource', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['reason' => 'back pain']]), 'the API refuses a guessed real value');
        self::assertDeclined('invalid_value', $this->call('user', 'query_collection', ['resource' => 'visits', 'fields' => 'status,room']));
    }

    public function testQueryCollectionFiltersOnThePseudonymItServed(): void
    {
        $served = self::ok($this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['reason' => $this->pseudonym('back pain'), 'order' => ['visitedAt' => 'desc']], 'fields' => 'status']));

        self::assertSame([['@id' => '/visits/'.$this->visit->id, 'status' => 'done']], $served['items']);
        self::assertSame('/visits?reason='.$this->pseudonym('back pain').'&order[visitedAt]=desc', $served['url']);
    }

    public function testQueryCollectionTakesOnlyTheListsOwnParameters(): void
    {
        self::assertDeclined('undeclared_parameter', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['pagination' => 'false']]));
        self::assertDeclined('undeclared_parameter', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['cost' => '40.00']]));
        self::assertDeclined('invalid_value', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => ['itemsPerPage' => '500']]));
        self::assertDeclined('invalid_value', $this->call('user', 'query_collection', ['resource' => 'visits', 'params' => 'status=done']));
    }

    public function testQueryCollectionAboveTheReadingBoundIsCutAndFlagged(): void
    {
        self::persist(new Contact('Bea'), new Contact('Cid'), new Contact('Dan'));

        $page = self::ok($this->call('user', 'query_collection', ['resource' => 'contacts']));

        self::assertSame(4, $page['totalItems']);
        self::assertCount(3, $page['items'], 'never more rows than the bound in one result');
        self::assertTrue($page['coverage']['overBound']);
        self::assertStringContainsString('4 records exceed the 3-record reading bound', $page['guidance']);
        self::assertStringContainsString('Narrow with filters (email)', $page['guidance']);
    }

    public function testAggregateServesARelationKeyWithEveryTreatment(): void
    {
        $result = self::ok($this->call('user', 'aggregate', ['resource' => 'visits', 'groupBy' => ['contact'], 'sum' => ['cost']]));

        self::assertCount(1, $result['rows']);
        $contact = $result['rows'][0]['contact'];
        self::assertSame('Ana', $contact['name']);
        self::assertSame($this->pseudonym('ana@example.com'), $contact['email']);
        self::assertArrayNotHasKey('mobile', $contact);
        self::assertSame(['count' => 1, 'cost' => ['sum' => '40.00']], $result['totals']);
        self::assertSame('/visits/aggregate?groupBy[]=contact&sum[]=cost', $result['url']);
    }

    public function testAggregateRefusesATreatedFieldAsAKeyOrAFilter(): void
    {
        self::assertDeclined('refused_by_resource', $this->call('user', 'aggregate', ['resource' => 'visits', 'groupBy' => ['reason']]));
        self::assertDeclined('refused_by_resource', $this->call('user', 'aggregate', ['resource' => 'visits', 'groupBy' => ['room']]));
        self::assertDeclined('refused_by_resource', $this->call('user', 'aggregate', ['resource' => 'visits', 'distinct' => ['reason']]));
        self::assertDeclined('withheld_filter', $this->call('user', 'aggregate', ['resource' => 'visits', 'params' => ['room' => 'B12']]));
        self::assertSame(1, self::ok($this->call('user', 'aggregate', ['resource' => 'visits', 'params' => ['reason' => $this->pseudonym('back pain')]]))['rows'][0]['count']);
    }

    public function testAggregateReadsWithThePersonsRights(): void
    {
        $customer = new Customer('Acme');
        $customer->segment = 'gold';
        self::persist($customer, new Order($customer));

        self::assertDeclined('refused_by_resource', $this->call('user', 'aggregate', ['resource' => 'orders', 'groupBy' => ['customer.segment']]));
        self::assertSame('gold', self::ok($this->call('admin', 'aggregate', ['resource' => 'orders', 'groupBy' => ['customer.segment']]))['rows'][0]['customer.segment']);
        self::assertDeclined('unknown_resource', $this->call('user', 'aggregate', ['resource' => 'regions']));
        self::assertDeclined('not_aggregatable', $this->call('user', 'aggregate', ['resource' => 'contacts']));
    }

    public function testAggregateAboveTheReadingBoundIsCutAndFlagged(): void
    {
        self::persist(new Visit(status: 'open'), new Visit(status: 'booked'), new Visit(status: 'missed'));

        $result = self::ok($this->call('user', 'aggregate', ['resource' => 'visits', 'groupBy' => ['status']]));

        self::assertSame(4, $result['totalGroups']);
        self::assertCount(3, $result['rows']);
        self::assertTrue($result['overBound']);
        self::assertStringContainsString('4 groups exceed the 3-row reading bound', $result['guidance']);
    }

    public function testAnInternalFailureReachesTheChatWithoutItsDetail(): void
    {
        $result = $this->call('user', 'query_collection', ['resource' => 'outages']);

        self::assertDeclined('internal', $result);
        $everything = json_encode([$result->text, $result->structured, $result->meta], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SQLSTATE', $everything);
        self::assertStringNotContainsString('db-internal', $everything);
        self::assertStringNotContainsString(OutageProvider::INTERNAL, $everything);
    }

    public function testACallTheToolboxCannotRunIsDeclinedInTermsTheModelCanUse(): void
    {
        self::assertDeclined('unknown_tool', $this->call('user', 'write_anything'));
        $unknown = $this->call('user', 'query_collection', ['resource' => 'visits', 'limit' => 5]);
        self::assertDeclined('unknown_argument', $unknown);
        self::assertSame("query_collection takes no argument 'limit'. Accepted arguments: resource, params, fields.", $unknown->text);
        $typo = $this->call('user', 'query_collection', ['resource' => 'visit']);
        self::assertDeclined('unknown_resource', $typo);
        self::assertStringContainsString('Did you mean visits?', $typo->text);
    }

    public function testOnlyTheChatRunsTheTools(): void
    {
        $tokens = self::getContainer()->get('security.token_storage');
        \assert($tokens instanceof TokenStorageInterface);
        $admin = new InMemoryUser('admin', null, ['ROLE_ADMIN']);
        $conversation = new Conversation($admin, new \DateTimeImmutable());
        $tokens->setToken(new UsernamePasswordToken($admin, 'main', ['ROLE_ADMIN']));
        self::assertDeclined('denied', $this->toolbox()->call('get_item', ['iri' => '/visits/'.$this->visit->id], $conversation), 'a person reads the real values, which never go to the model');

        $tokens->setToken(null);
        self::assertDeclined('denied', $this->toolbox()->call('get_item', ['iri' => '/visits/'.$this->visit->id], $conversation));
    }

    public function testTheToolsDescribeThemselvesForTheModel(): void
    {
        $tools = [];
        foreach ($this->toolbox()->tools() as $tool) {
            $tools[$tool->name()] = $tool;
        }

        self::assertSame(['aggregate', 'get_item', 'list_resources', 'propose', 'query_collection'], self::sorted(array_keys($tools)));
        foreach ($tools as $tool) {
            self::assertNotSame('', $tool->description());
            self::assertSame('object', $tool->inputSchema()['type']);
            self::assertFalse($tool->inputSchema()['additionalProperties']);
        }
        self::assertSame(['iri'], $tools['get_item']->inputSchema()['required']);
    }

    /** @param array<string, mixed> $arguments */
    private function call(string $user, string $tool, array $arguments = []): ToolResult
    {
        $identity = self::getContainer()->get(ChatIdentityInterface::class);
        \assert($identity instanceof ChatIdentityInterface);
        $person = new InMemoryUser($user, null, 'admin' === $user ? ['ROLE_ADMIN'] : ['ROLE_USER']);
        $identity->actAsChat($person);

        return $this->toolbox()->call($tool, $arguments, new Conversation($person, new \DateTimeImmutable()));
    }

    private function toolbox(): Toolbox
    {
        $toolbox = self::getContainer()->get(Toolbox::class);
        \assert($toolbox instanceof Toolbox);

        return $toolbox;
    }

    private function pseudonym(string $value): string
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
        self::assertSame(json_encode($result->structured, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), $result->text, 'the model reads what the structured result holds');

        return $result->structured;
    }

    private static function assertDeclined(string $reason, ToolResult $result, string $message = ''): void
    {
        self::assertTrue($result->isError, '' === $message ? $result->text : $message);
        self::assertSame($reason, $result->meta['declined']['reason'] ?? null, '' === $message ? $result->text : $message);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
