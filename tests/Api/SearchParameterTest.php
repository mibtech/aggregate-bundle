<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Mibtech\FoundryBundle\Security\FieldReadAccess;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\CustomerView;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Order;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Region;

final class SearchParameterTest extends FoundryApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $acme = new Customer('Acme');
        $acme->segment = 'gold';
        self::persist($acme, new Customer('Gold Corp'), new Customer('Other'));
    }

    public function testLeavesOutAFieldTheUserCannotRead(): void
    {
        self::assertSame(['Gold Corp'], $this->names('/customers?q=gold', 'user'));
        self::assertResponseIsSuccessful();
    }

    public function testSearchesAFieldTheUserCanRead(): void
    {
        self::assertSame(['Acme', 'Gold Corp'], $this->names('/customers?q=gold', 'admin'));
    }

    public function testAlwaysSearchesAFieldWithNoReadRule(): void
    {
        self::assertSame(['Acme'], $this->names('/customers?q=acm', 'user'));
        self::assertSame(['Acme'], $this->names('/customers?q=acm', 'admin'));
    }

    public function testMatchesNothingWhenEveryFieldIsLeftOut(): void
    {
        self::assertSame([], $this->names('/customers?segmentQ=gold', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['Acme'], $this->names('/customers?segmentQ=gold', 'admin'));
    }

    public function testLeavesOutAFieldInsideAnEmbeddableWhoseRuleDeniesTheUser(): void
    {
        $customer = new Customer('Plain');
        $customer->address->city = 'Fez';
        self::persist($customer);

        self::assertSame([], $this->names('/customers?q=fez', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['Plain'], $this->names('/customers?q=fez', 'admin'));
    }

    public function testSearchesTheEntityOfAResourceReadThroughStateOptions(): void
    {
        self::assertSame(['Gold Corp'], $this->viewNames('gold', 'user'));
        self::assertSame(['Acme', 'Gold Corp'], $this->viewNames('gold', 'admin'));
    }

    public function testLeavesOutAFieldWhoseResourcePropertyRuleDeniesTheUser(): void
    {
        self::persist(new Customer('Plain', 'MA'));

        self::assertSame([], $this->viewNames('ma', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['Plain'], $this->viewNames('ma', 'admin'));
    }

    /** @return list<string> */
    private function viewNames(string $text, string $user): array
    {
        $names = array_column(self::client($user)->request('GET', '/customer_views?q='.$text, ['headers' => ['Accept' => 'application/json']])->toArray(), 'name');
        sort($names);

        return $names;
    }

    public function testSearchesARelatedFieldWithNoReadRule(): void
    {
        $this->persistOrders();

        self::assertSame(['by name'], $this->statuses('/orders?q=bolt', 'user'));
        self::assertSame(['by name'], $this->statuses('/orders?q=bolt', 'admin'));
    }

    public function testLeavesOutARelatedFieldWhoseRuleDeniesTheUser(): void
    {
        $this->persistOrders();

        self::assertSame([], $this->statuses('/orders?q=gold', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['by segment'], $this->statuses('/orders?q=gold', 'admin'));
    }

    public function testLeavesOutEveryFieldThroughARelationThatDeniesTheUser(): void
    {
        $this->persistOrders();

        self::assertSame([], $this->statuses('/orders?q=zinc', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['by partner'], $this->statuses('/orders?q=zinc', 'admin'));
    }

    public function testLeavesOutAFieldBehindADeniedMiddleRelation(): void
    {
        $north = new Region('North');
        $customer = new Customer('Plain');
        $customer->territory = $north;
        self::persist($north, $customer, new Order($customer, 'by territory'));

        self::assertSame([], $this->statuses('/orders?q=north', 'user'));
        self::assertResponseIsSuccessful();
        self::assertSame(['by territory'], $this->statuses('/orders?q=north', 'admin'));
    }

    public function testRefusesAPathThatIsNotMapped(): void
    {
        $readAccess = self::getContainer()->get(FieldReadAccess::class);
        \assert($readAccess instanceof FieldReadAccess);
        $readAccess->checkPath(Order::class, 'customer.address.city');

        foreach (['customer.nme', 'status.name'] as $path) {
            try {
                $readAccess->checkPath(Order::class, $path);
                self::fail($path.' is accepted');
            } catch (\LogicException $e) {
                self::assertStringContainsString($path, $e->getMessage());
            }
        }
    }

    public function testRefusesAStateOptionsPathThatSkipsTheResourceProperty(): void
    {
        $readAccess = self::getContainer()->get(FieldReadAccess::class);
        \assert($readAccess instanceof FieldReadAccess);
        $readAccess->checkOwnProperty(CustomerView::class, 'region.name');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must start with one of the resource\'s own properties, not "tier"');
        $readAccess->checkOwnProperty(CustomerView::class, 'tier');
    }

    private function persistOrders(): void
    {
        [$bolt, $plain, $zinc] = [new Customer('Bolt'), new Customer('Plain'), new Customer('Zinc')];
        $gold = new Customer('Mint');
        $gold->segment = 'gold';
        $byPartner = new Order($plain, 'by partner');
        $byPartner->partner = $zinc;
        self::persist($bolt, $plain, $zinc, $gold, new Order($bolt, 'by name'), new Order($gold, 'by segment'), $byPartner);
    }

    /** @return list<string> */
    private function statuses(string $uri, string $user): array
    {
        $statuses = array_column(self::get($uri, $user)['member'], 'status');
        sort($statuses);

        return $statuses;
    }

    /** @return list<string> */
    private function names(string $uri, string $user): array
    {
        $names = array_column(self::get($uri, $user)['member'], 'name');
        sort($names);

        return $names;
    }
}
