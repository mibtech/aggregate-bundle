<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;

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

    /** @return list<string> */
    private function names(string $uri, string $user): array
    {
        $names = array_column(self::get($uri, $user)['member'], 'name');
        sort($names);

        return $names;
    }
}
