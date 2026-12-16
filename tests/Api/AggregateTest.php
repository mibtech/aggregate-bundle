<?php

namespace Mibtech\AggregateBundle\Tests\Api;

use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Mibtech\AggregateBundle\Aggregate\AggregateQueryParser;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Order;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Product;
use Mibtech\AggregateBundle\Tests\Fixtures\Entity\Region;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AggregateTest extends AggregateApiTestCase
{
    private const string PATH = '/orders/aggregate';
    private const string EVERY_FUNCTION_BUT_DISTINCT = 'groupBy[]=customer&sum[]=amount&avg[]=amount&min[]=amount&max[]=amount&min[]=orderedAt&max[]=orderedAt';

    public function testRootIsOneRowWithTheCountAndNoTotals(): void
    {
        self::persist(new Order(), new Order(), new Order());

        $body = self::get(self::PATH);

        self::assertSame('Collection', $body['@type']);
        self::assertSame(self::PATH, $body['@id']);
        self::assertSame([['@type' => 'Aggregate', 'count' => 3]], $body['member']);
        self::assertSame(1, $body['totalItems']);
        self::assertArrayNotHasKey('totals', $body);
    }

    public function testRootCountsZeroWhenTheFiltersKeepNothing(): void
    {
        self::persist(new Order(status: 'closed'), new Order(status: 'closed'));

        self::assertSame(0, self::get(self::PATH.'?status=open')['member'][0]['count']);
    }

    public function testGroupsByStatusWithTheNullGroupSortedByCount(): void
    {
        self::persist(self::orders(4, status: 'closed'), self::orders(2, status: 'open'), new Order());

        $body = self::get(self::PATH.'?groupBy[]=status');

        self::assertSame([['closed', 4], ['open', 2], [null, 1]], array_map(static fn (array $row): array => [$row['status'], $row['count']], $body['member']));
        self::assertSame('Aggregate', $body['member'][0]['@type']);
        self::assertSame(3, $body['totalItems']);
        self::assertSame(['count' => 7], $body['totals']);
        self::assertArrayNotHasKey('next', $body['view']);
    }

    public function testFiltersApplyBeforeGrouping(): void
    {
        self::persist(self::orders(3, status: 'closed', orderedAt: '2026-09-10'), self::orders(2, status: 'closed', orderedAt: '2026-08-10'));

        $body = self::get(self::PATH.'?groupBy[]=status&orderedAt[gte]=2026-09-01');

        self::assertSame(3, $body['member'][0]['count']);
        self::assertSame(3, $body['totals']['count']);
    }

    public function testTheCollectionQueryExtensionsApplyLikeOnTheCollection(): void
    {
        self::persist(new Order(status: 'open'), new Order(status: 'open', archived: true));

        $body = self::get(self::PATH.'?groupBy[]=status');

        self::assertSame(1, $body['member'][0]['count']);
        self::assertSame(['count' => 1], $body['totals']);
    }

    public function testTheCollectionSecurityApplies(): void
    {
        self::createClient()->request('GET', self::PATH, ['headers' => ['Accept' => 'application/ld+json']]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAMeasureUnderPropertySecurityIsAcceptedOnlyForWhoMayReadIt(): void
    {
        self::persist(new Order(secret: 2), new Order(secret: 3));

        $denied = self::client()->request('GET', self::PATH.'?sum[]=secret')->toArray(false);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('sum accepts: amount, quantity, rate (received: secret).', $denied['detail']);

        self::assertSame(['sum' => 5], self::get(self::PATH.'?sum[]=secret', 'admin')['member'][0]['secret']);
    }

    public function testARelationKeyIsItsReferenceShape(): void
    {
        $customer = new Customer('Acme', country: 'MA');
        self::persist($customer, self::orders(2, customer: $customer), new Order());

        $body = self::get(self::PATH.'?groupBy[]=customer');

        self::assertSame(['@id' => '/customers/'.$customer->id, '@type' => 'Customer', 'name' => 'Acme', 'country' => 'MA', 'region' => null], $body['member'][0]['customer']);
        self::assertNull($body['member'][1]['customer']);
    }

    public function testADateGroupsPerDayByDefaultAndPerMonthOnRequest(): void
    {
        self::persist(
            self::orders(2, orderedAt: '2026-03-14 09:12:33'),
            self::orders(1, orderedAt: '2026-03-15 17:45:10'),
            self::orders(1, orderedAt: '2026-02-01 08:00:00'),
            new Order(),
        );

        $days = self::get(self::PATH.'?groupBy[]=orderedAt&order[orderedAt]=asc');
        self::assertSame(['2026-02-01', '2026-03-14', '2026-03-15', null], array_column($days['member'], 'orderedAt'));

        $months = self::get(self::PATH.'?groupBy[]=orderedAt&interval[orderedAt]=month&order[orderedAt]=asc');
        self::assertSame([['2026-02-01', 1], ['2026-03-01', 3], [null, 1]], array_map(static fn (array $row): array => [$row['orderedAt'], $row['count']], $months['member']));
    }

    public function testTwoDimensionsGiveOneRowPerCombination(): void
    {
        $customer = new Customer('Acme');
        self::persist($customer, self::orders(2, customer: $customer, status: 'open'), self::orders(1, customer: $customer, status: 'closed'));

        $body = self::get(self::PATH.'?groupBy[]=customer&groupBy[]=status');

        self::assertSame(2, $body['totalItems']);
        self::assertSame(['open', 2], [$body['member'][0]['status'], $body['member'][0]['count']]);
        self::assertSame(3, $body['totals']['count']);
    }

    public function testDistinctCountsDifferentKeysNotRows(): void
    {
        $customer = new Customer('Acme');
        $other = new Customer('Other');
        self::persist($customer, $other, self::orders(3, customer: $customer, status: 'open'), self::orders(1, customer: $other, status: 'open'));

        $body = self::get(self::PATH.'?groupBy[]=status&distinct[]=customer');

        self::assertSame(['count' => 4, 'customer' => ['distinct' => 2]], array_diff_key($body['member'][0], ['@type' => 1, 'status' => 1]));
        self::assertSame(['count' => 4, 'customer' => ['distinct' => 2]], $body['totals']);
    }

    public function testMinAndMaxOnADateThatIsNotGrouped(): void
    {
        self::persist(new Order(status: 'open', orderedAt: new \DateTimeImmutable('2026-01-05 10:00:00')), new Order(status: 'open', orderedAt: new \DateTimeImmutable('2026-03-20 10:00:00')));

        $body = self::get(self::PATH.'?groupBy[]=status&min[]=orderedAt&max[]=orderedAt');

        self::assertSame(['min' => '2026-01-05T10:00:00+00:00', 'max' => '2026-03-20T10:00:00+00:00'], $body['member'][0]['orderedAt']);
    }

    public function testRankingPagesTheLargestGroupsFirstAndKeepsTheTrueGroupCount(): void
    {
        foreach (range(1, 5) as $i) {
            self::persist(self::orders($i, status: 'status-'.$i));
        }

        $top = self::get(self::PATH.'?groupBy[]=status&itemsPerPage=2');
        self::assertSame([5, 4], array_column($top['member'], 'count'));
        self::assertSame(5, $top['totalItems']);
        self::assertSame(15, $top['totals']['count']);
        self::assertStringContainsString('page=2', $top['view']['next']);

        $past = self::get(self::PATH.'?groupBy[]=status&itemsPerPage=2&page=9');
        self::assertSame([], $past['member']);
        self::assertSame(5, $past['totalItems']);

        self::assertSame([1, 2, 3, 4, 5], array_column(self::get(self::PATH.'?groupBy[]=status&order[count]=asc')['member'], 'count'));
    }

    public function testAPageHoldsAtMostAHundredGroups(): void
    {
        self::persist(...array_map(static fn (int $i): Order => new Order(status: 'status-'.$i), range(1, 101)));

        $body = self::get(self::PATH.'?groupBy[]=status&itemsPerPage=500');

        self::assertCount(100, $body['member']);
        self::assertSame(101, $body['totalItems']);
    }

    public function testSumAndAverageOfADeclaredMeasureAsDecimalStrings(): void
    {
        self::persist(
            new Order(status: 'comp', amount: '100.50'),
            new Order(status: 'comp', amount: '200.00'),
            new Order(status: 'ambu', amount: '10.00'),
            new Order(status: 'ambu'),
        );

        $body = self::get(self::PATH.'?groupBy[]=status&sum[]=amount&avg[]=amount');
        self::assertSame(['comp', 2, ['sum' => '300.50', 'avg' => '150.25']], [$body['member'][0]['status'], $body['member'][0]['count'], $body['member'][0]['amount']]);
        self::assertSame(['ambu', 2, ['sum' => '10.00', 'avg' => '10.00']], [$body['member'][1]['status'], $body['member'][1]['count'], $body['member'][1]['amount']]);
        self::assertSame(['count' => 4, 'amount' => ['sum' => '310.50', 'avg' => '103.50']], $body['totals']);

        $root = self::get(self::PATH.'?sum[]=amount');
        self::assertSame([['@type' => 'Aggregate', 'count' => 4, 'amount' => ['sum' => '310.50']]], $root['member']);
        self::assertArrayNotHasKey('totals', $root);

        $refused = self::client()->request('GET', self::PATH.'?sum[]=note')->toArray(false);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('sum accepts: amount, quantity, rate (received: note).', $refused['detail']);
    }

    public function testASumIsServedAtTheMeasureScale(): void
    {
        self::persist(new Order(status: 'a', rate: '100.003333'), new Order(status: 'a', rate: '100.003333'), new Order(status: 'a', rate: '100.005000'));

        $body = self::get(self::PATH.'?groupBy[]=status&sum[]=rate&min[]=rate&max[]=rate&avg[]=rate');

        self::assertSame(['sum' => '300.01', 'avg' => '100.00', 'min' => '100.00', 'max' => '100.01'], $body['member'][0]['rate']);
        self::assertSame('300.01', $body['totals']['rate']['sum']);
        self::assertSame('300.01', self::get(self::PATH.'?sum[]=rate')['member'][0]['rate']['sum']);
    }

    public function testAKeyThroughToOneRelationsAndTheNullKey(): void
    {
        $north = new Region('North');
        [$acme, $globex, $initech] = [new Customer('Acme', 'MA', $north), new Customer('Globex', 'FR', $north), new Customer('Initech', 'MA')];
        self::persist($north, $acme, $globex, $initech,
            new Order($acme, amount: '100.00'), new Order($acme, amount: '40.00'), new Order($globex, amount: '10.00'), new Order($initech, amount: '1.01'), new Order(amount: '7.00'));

        $byRegion = self::get(self::PATH.'?groupBy[]=customer.region&sum[]=amount');
        self::assertSame([['@id' => '/regions/'.$north->id, '@type' => 'Region', 'name' => 'North'], null], array_column($byRegion['member'], 'customer.region'), 'a key the expander added, read under the list\'s region:ref group');
        self::assertSame([3, 2], array_column($byRegion['member'], 'count'));
        self::assertSame(['150.00', '8.01'], array_column(array_column($byRegion['member'], 'amount'), 'sum'));

        $byCountry = self::get(self::PATH.'?groupBy[]=customer.country&sum[]=amount&customer.country=MA');
        self::assertSame(['MA'], array_column($byCountry['member'], 'customer.country'));
        self::assertSame(['count' => 3, 'amount' => ['sum' => '141.01']], $byCountry['totals']);
    }

    public function testAFilterThroughARelationReadsTheTableOnce(): void
    {
        [$acme, $globex] = [new Customer('Acme', 'MA'), new Customer('Globex', 'FR')];
        self::persist($acme, $globex, new Order($acme, amount: '10.00'), new Order($globex, amount: '99.00'));
        $client = self::client();
        $client->disableReboot();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        \assert($holder instanceof BacktraceDebugDataHolder);
        $holder->reset();

        $body = $client->request('GET', self::PATH.'?sum[]=amount&customer.country=MA')->toArray();

        self::assertSame(['count' => 1, 'amount' => ['sum' => '10.00']], array_diff_key($body['member'][0], ['@type' => 1]));
        $aggregates = array_filter(array_merge(...array_values($holder->getData())), static fn (array $query): bool => str_contains((string) $query['sql'], 'COUNT(o0_.id)'));
        self::assertNotEmpty($aggregates);
        foreach ($aggregates as $query) {
            self::assertSame(1, substr_count((string) $query['sql'], 'FROM orders '), (string) $query['sql']);
        }
    }

    public function testAKeyRecordTheTargetCollectionHidesIsNamedByItsIriAlone(): void
    {
        $hidden = new Customer('Hidden', hidden: true);
        $shown = new Customer('Shown');
        self::persist($hidden, $shown, new Order($hidden), new Order($hidden), new Order($shown));

        $body = self::get(self::PATH.'?groupBy[]=customer');

        self::assertSame('/customers/'.$hidden->id, $body['member'][0]['customer']);
        self::assertSame('Shown', $body['member'][1]['customer']['name']);
    }

    public function testAnUndeclaredGroupByNamesTheDerivedFieldsAndNothingElse(): void
    {
        $body = self::client()->request('GET', '/customers/aggregate?groupBy[]=nom')->toArray(false);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('nom is not a groupBy of customers. Accepted: name, country, region, createdAt, tier.', $body['detail'], 'the identifier, a refused field and a field the policy does not derive stay out');
    }

    public function testTheRefusalRendersInEveryLocale(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        \assert($translator instanceof TranslatorInterface);
        $parameters = ['received' => 'statut', 'resource' => 'orders', 'accepted' => 'status, customer'];

        self::assertSame("statut n'est pas un groupBy de orders. Acceptés : status, customer.", $translator->trans('aggregate.group_by.unknown', $parameters, AggregateQueryParser::DOMAIN, 'fr'));
        self::assertStringContainsString('statut', $translator->trans('aggregate.group_by.unknown', $parameters, AggregateQueryParser::DOMAIN, 'ar'));
    }

    public function testEveryOtherRefusalNamesWhatIsAccepted(): void
    {
        $client = self::client();
        $cases = [
            self::PATH.'?groupBy[]=status&interval[orderedAt]=month' => 'interval[orderedAt] needs orderedAt in groupBy.',
            self::PATH.'?groupBy[]=status&interval[status]=month' => 'status is not a date; interval applies to: orderedAt.',
            self::PATH.'?groupBy[]=orderedAt&interval[orderedAt]=months' => 'months is not an interval. Accepted: day, week, month, quarter, year.',
            '/customers/aggregate?sum[]=name' => 'customers declares no measure; sum takes none.',
            self::PATH.'?distinct[]=orderedAt' => 'distinct accepts: status, customer, customer.region, customer.country (received: orderedAt).',
            self::PATH.'?groupBy[]=status&order[customer]=asc' => 'order accepts: status, count (received: customer).',
            self::PATH.'?groupBy[]=status&order[count]=up' => 'order[count] must be asc or desc (received: up).',
            '/customers/aggregate?groupBy[]=createdAt' => 'Grouping createdAt by day needs a lower bound (createdAt[gte] or [gt]) and an upper bound (createdAt[lte] or [lt]), the lower first, at most 31 days apart; group a longer window by week or month.',
            '/customers/aggregate?groupBy[]=createdAt&createdAt[gte]=2026-01-01&createdAt[lte]=2026-02-01' => 'Grouping createdAt by day needs',
        ];

        foreach ($cases as $uri => $detail) {
            $body = $client->request('GET', $uri)->toArray(false);
            self::assertResponseStatusCodeSame(422, $uri);
            self::assertStringStartsWith($detail, $body['detail'], $uri);
        }

        $client->request('GET', '/customers/aggregate?groupBy[]=createdAt&createdAt[gte]=2026-01-01&createdAt[lte]=2026-01-31');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/customers/aggregate?groupBy[]=createdAt&interval[createdAt]=month');
        self::assertResponseIsSuccessful();

        $client->request('GET', self::PATH.'?groupBy[]=status&nope=1');
        self::assertResponseStatusCodeSame(400);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function functionSets(): iterable
    {
        yield 'totals over the grouped rows' => [self::EVERY_FUNCTION_BUT_DISTINCT, false];
        yield 'totals query, distinct asked' => [self::EVERY_FUNCTION_BUT_DISTINCT.'&distinct[]=status', true];
    }

    #[DataProvider('functionSets')]
    public function testEveryFunctionPerGroupAndInTheTotalsEqualsTheRowsReadAlone(string $functions, bool $withDistinct): void
    {
        [$a, $b] = $this->ordersOfTwoCustomers();

        $body = self::get(self::PATH.'?'.$functions);

        self::assertSame(['/customers/'.$a->id, '/customers/'.$b->id, null], array_map(static fn (array $row): ?string => $row['customer']['@id'] ?? null, $body['member']));
        self::assertSame([
            self::functions($withDistinct, 3, ['180.00', '60.00', '30.00', '100.00'], ['2026-03-01T10:00:00+00:00', '2026-04-02T10:00:00+00:00'], 2),
            self::functions($withDistinct, 2, ['30.00', '15.00', '10.00', '20.00'], ['2026-04-02T10:00:00+00:00', '2026-05-03T10:00:00+00:00'], 2),
            self::functions($withDistinct, 1, ['5.00', '5.00', '5.00', '5.00'], ['2026-05-03T10:00:00+00:00', '2026-05-03T10:00:00+00:00'], 1),
        ], array_map(static fn (array $row): array => array_diff_key($row, ['@type' => 1, 'customer' => 1]), $body['member']));
        self::assertSame(3, $body['totalItems']);
        self::assertSame(
            self::functions($withDistinct, 6, ['215.00', '35.83', '5.00', '100.00'], ['2026-03-01T10:00:00+00:00', '2026-05-03T10:00:00+00:00'], 3),
            $body['totals'],
            'the average is over the rows, never of the groups; a status spread over two groups counts once',
        );
    }

    public function testWithoutDistinctTheTotalsRideOnThePageQuery(): void
    {
        $this->ordersOfTwoCustomers();
        $client = self::client();
        $client->disableReboot();
        $reads = static function (string $functions) use ($client): int {
            $holder = self::getContainer()->get('doctrine.debug_data_holder');
            \assert($holder instanceof BacktraceDebugDataHolder);
            $holder->reset();
            $client->request('GET', self::PATH.'?'.$functions);
            self::assertResponseIsSuccessful();

            return \count(array_filter(array_merge(...array_values($holder->getData())), static fn (array $query): bool => str_contains((string) $query['sql'], 'FROM orders ')));
        };

        self::assertSame(1, $reads(self::EVERY_FUNCTION_BUT_DISTINCT));
        self::assertSame(2, $reads(self::EVERY_FUNCTION_BUT_DISTINCT.'&itemsPerPage=1&page=9'), 'past the last group, the first group is read again for the count and the totals');
        self::assertSame(2, $reads(self::EVERY_FUNCTION_BUT_DISTINCT.'&distinct[]=status'), 'a distinct count does not add up over groups: the totals keep their own query');
    }

    #[DataProvider('functionSets')]
    public function testPagesKeepTheOrderAndAPagePastTheEndKeepsTheCountAndTotals(string $functions, bool $withDistinct): void
    {
        [, $b] = $this->ordersOfTwoCustomers();

        $second = self::get(self::PATH.'?'.$functions.'&itemsPerPage=1&page=2');
        self::assertSame(['/customers/'.$b->id], array_column(array_column($second['member'], 'customer'), '@id'));
        self::assertSame(3, $second['totalItems']);
        self::assertSame(6, $second['totals']['count']);

        $third = self::get(self::PATH.'?'.$functions.'&itemsPerPage=1&page=3');
        self::assertSame([null], array_column($third['member'], 'customer'), 'the null key is a group of its own, never the totals');

        $past = self::get(self::PATH.'?'.$functions.'&itemsPerPage=1&page=4');
        self::assertSame([], $past['member']);
        self::assertSame(3, $past['totalItems']);
        self::assertSame(self::functions($withDistinct, 6, ['215.00', '35.83', '5.00', '100.00'], ['2026-03-01T10:00:00+00:00', '2026-05-03T10:00:00+00:00'], 3), $past['totals']);

        $ascending = self::get(self::PATH.'?groupBy[]=customer&sum[]=amount&order[amount.sum]=asc');
        self::assertSame(['5.00', '30.00', '180.00'], array_column(array_column($ascending['member'], 'amount'), 'sum'));
    }

    public function testAGroupOfNullKeysOnlyStaysAGroupBesideTheTotals(): void
    {
        self::persist(new Order(amount: '7.00'), new Order(amount: '3.00'));

        $body = self::get(self::PATH.'?groupBy[]=customer&groupBy[]=status&sum[]=amount');

        self::assertSame([['@type' => 'Aggregate', 'customer' => null, 'status' => null, 'count' => 2, 'amount' => ['sum' => '10.00']]], $body['member']);
        self::assertSame(1, $body['totalItems']);
        self::assertSame(['count' => 2, 'amount' => ['sum' => '10.00']], $body['totals']);
    }

    public function testAnIntegerMeasureKeepsIntegerTotalsAndATwoDecimalAverage(): void
    {
        self::persist(new Order(status: 'a', quantity: 3), new Order(status: 'a', quantity: 4), new Order(status: 'b', quantity: 5), new Order(status: 'b'));
        $quantities = static fn (array $row): array => [$row['count'], $row['quantity']];

        $body = self::get(self::PATH.'?groupBy[]=status&sum[]=quantity&avg[]=quantity&min[]=quantity&max[]=quantity');

        self::assertSame([
            [2, ['sum' => 7, 'avg' => '3.50', 'min' => 3, 'max' => 4]],
            [2, ['sum' => 5, 'avg' => '5.00', 'min' => 5, 'max' => 5]],
        ], array_map($quantities, $body['member']));
        self::assertSame([4, ['sum' => 12, 'avg' => '4.00', 'min' => 3, 'max' => 5]], $quantities($body['totals']), 'the average counts the quantities only, never a null one');
    }

    public function testAnAverageOverNoValueIsNullInTheGroupsAndTheTotals(): void
    {
        self::persist(new Order(status: 'unpriced'), new Order(status: 'unpriced'));

        $body = self::get(self::PATH.'?groupBy[]=status&avg[]=amount&sum[]=amount');

        self::assertSame(['count' => 2, 'amount' => ['sum' => null, 'avg' => null]], array_diff_key($body['member'][0], ['@type' => 1, 'status' => 1]));
        self::assertSame(['count' => 2, 'amount' => ['sum' => null, 'avg' => null]], $body['totals']);
    }

    public function testAGroupedCallOverNoRowsHasNoGroupAndZeroTotals(): void
    {
        $body = self::get(self::PATH.'?groupBy[]=status');

        self::assertSame([], $body['member']);
        self::assertSame(0, $body['totalItems']);
        self::assertSame(['count' => 0], $body['totals']);
    }

    public function testANullFigureSortsLastInBothDirections(): void
    {
        self::persist(new Order(status: 'unpriced'), new Order(status: 'small', amount: '10.00'), new Order(status: 'large', amount: '20.00'));

        self::assertSame(['large', 'small', 'unpriced'], array_column(self::get(self::PATH.'?groupBy[]=status&sum[]=amount')['member'], 'status'));
        self::assertSame(['small', 'large', 'unpriced'], array_column(self::get(self::PATH.'?groupBy[]=status&sum[]=amount&order[amount.sum]=asc')['member'], 'status'));
    }

    public function testAFieldThroughAPathKeepsItsOwnPropertySecurity(): void
    {
        $customer = new Customer('Acme', 'MA');
        $customer->segment = 'gold';
        $order = new Order($customer);
        $order->partner = $customer;
        self::persist($customer, $order);

        foreach (['groupBy[]=customer.segment', 'groupBy[]=partner.country', 'groupBy[]=partner', 'distinct[]=partner.country'] as $query) {
            $body = self::client()->request('GET', self::PATH.'?'.$query)->toArray(false);
            self::assertResponseStatusCodeSame(422, $query);
            $accepted = explode(' (received', (string) preg_replace('/^.*?(Accepted|accepts): /', '', $body['detail']))[0];
            self::assertStringNotContainsString('segment', $accepted, $query);
            self::assertStringNotContainsString('partner', $accepted, $query);
        }

        self::assertSame('gold', self::get(self::PATH.'?groupBy[]=customer.segment', 'admin')['member'][0]['customer.segment']);
        self::assertSame('MA', self::get(self::PATH.'?groupBy[]=partner.country', 'admin')['member'][0]['partner.country']);
    }

    public function testAPropertySecurityThatNeedsTheObjectDeniesTheFieldAndSparesTheOtherCalls(): void
    {
        self::persist(new Order(status: 'open'));

        self::assertSame(1, self::get(self::PATH.'?groupBy[]=status')['member'][0]['count']);
        self::client()->request('GET', self::PATH.'?sum[]=discount');
        self::assertResponseStatusCodeSame(422);
    }

    public function testARelationKeyIsAnIriWhenTheListDoesNotDeclareItsRefGroup(): void
    {
        $north = new Region('North');
        self::persist($north, new Customer('Acme', region: $north));

        self::assertSame(['/regions/'.$north->id], array_column(self::get('/customers/aggregate?groupBy[]=region')['member'], 'region'));
    }

    public function testAnEagerToManyAssociationDoesNotMultiplyTheCounts(): void
    {
        $kit = new Product('kit');
        self::persist($kit, new Product('part', $kit), new Product('part', $kit), new Product('part', $kit));

        self::assertSame([['part', 3], ['kit', 1]], array_map(static fn (array $row): array => [$row['category'], $row['count']], self::get('/products/aggregate?groupBy[]=category')['member']));
    }

    public function testNoItemPerPageStillGivesTheGroupCountAndTheTotals(): void
    {
        self::persist(new Order(status: 'a'), new Order(status: 'b'));

        $body = self::get(self::PATH.'?groupBy[]=status&itemsPerPage=0');

        self::assertSame([], $body['member']);
        self::assertSame(2, $body['totalItems']);
        self::assertSame(['count' => 2], $body['totals']);
    }

    public function testAnAverageOfDecimalsIsRoundedOnItsDigitsNotAFloat(): void
    {
        self::persist(new Order(status: 'a', amount: '123456789012345678.01'), new Order(status: 'a', amount: '123456789012345678.02'));

        self::assertSame('123456789012345678.02', self::get(self::PATH.'?groupBy[]=status&avg[]=amount')['member'][0]['amount']['avg']);
    }

    public function testAFieldWithAnotherSerializedNameIsAKeyByItsPropertyName(): void
    {
        $customer = new Customer('Acme');
        $customer->tier = 'gold';
        self::persist($customer);

        self::assertSame('gold', self::get('/customers/aggregate?groupBy[]=tier')['member'][0]['tier']);
    }

    public function testADayWindowCountsTheDayATimeBoundStartsOrEndsIn(): void
    {
        $client = self::client();
        foreach (['createdAt[gt]=2026-01-01T10:00:00&createdAt[lte]=2026-02-01', 'createdAt[gte]=2026-01-01&createdAt[lt]=2026-02-01T10:00:00'] as $bounds) {
            $client->request('GET', '/customers/aggregate?groupBy[]=createdAt&'.$bounds);
            self::assertResponseStatusCodeSame(422, $bounds);
        }
        foreach (['createdAt[gt]=2026-01-01T10:00:00&createdAt[lte]=2026-01-31', 'createdAt[gte]=2026-01-01&createdAt[lt]=2026-02-01'] as $bounds) {
            $client->request('GET', '/customers/aggregate?groupBy[]=createdAt&'.$bounds);
            self::assertResponseIsSuccessful($bounds);
        }
    }

    /**
     * @param array{string, string, string, string} $amount sum, avg, min, max
     * @param array{string, string}                 $date   min, max
     *
     * @return array<string, mixed>
     */
    private static function functions(bool $withDistinct, int $count, array $amount, array $date, int $statuses): array
    {
        return [
            'count' => $count,
            'amount' => array_combine(['sum', 'avg', 'min', 'max'], $amount),
            'orderedAt' => array_combine(['min', 'max'], $date),
            ...($withDistinct ? ['status' => ['distinct' => $statuses]] : []),
        ];
    }

    /** @return array{Customer, Customer} */
    private function ordersOfTwoCustomers(): array
    {
        [$a, $b] = [new Customer('A'), new Customer('B')];
        $order = static fn (?Customer $customer, string $amount, string $day, string $status): Order => new Order($customer, $status, new \DateTimeImmutable($day.' 10:00:00'), $amount);
        self::persist($a, $b,
            $order($a, '100.00', '2026-03-01', 's1'), $order($a, '50.00', '2026-03-01', 's1'), $order($a, '30.00', '2026-04-02', 's2'),
            $order($b, '20.00', '2026-04-02', 's2'), $order($b, '10.00', '2026-05-03', 's3'), $order(null, '5.00', '2026-05-03', 's3'));

        return [$a, $b];
    }

    /** @return list<Order> */
    private static function orders(int $count, ?Customer $customer = null, ?string $status = null, ?string $orderedAt = null): array
    {
        if (null !== $customer && null === $customer->id) {
            self::persist($customer);
        }

        return array_map(static fn (): Order => new Order($customer, $status, null === $orderedAt ? null : new \DateTimeImmutable($orderedAt)), range(1, $count));
    }
}
