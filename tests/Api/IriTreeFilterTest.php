<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Category;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Item;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\ItemModel;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Place;

final class IriTreeFilterTest extends FoundryApiTestCase
{
    /** @var array<string, Category> */
    private array $categories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $tools = new Category('Tools');
        $power = new Category('Power tools', $tools);
        $drills = new Category('Drills', $power);
        $garden = new Category('Garden');
        $this->categories = ['tools' => $tools, 'power' => $power, 'drills' => $drills, 'garden' => $garden];
        self::persist(...array_values($this->categories));
        foreach (['Hammer' => $tools, 'Saw' => $power, 'Drill' => $drills, 'Rake' => $garden] as $name => $category) {
            $model = new ItemModel($category);
            self::persist($model, new Item($name, $model));
        }
        self::persist(new Item('Loose'));
    }

    public function testANestedPathMatchesTheRecordAndEveryOneBelowIt(): void
    {
        self::assertSame(['Drill', 'Hammer', 'Saw'], $this->names('model.category='.$this->iri('tools')));
        self::assertSame(['Drill', 'Saw'], $this->names('model.category='.$this->iri('power')));
        self::assertSame(['Drill'], $this->names('model.category='.$this->iri('drills')), 'a leaf matches itself only');
    }

    public function testSeveralIrisMatchEveryTree(): void
    {
        self::assertSame(['Drill', 'Rake'], $this->names('model.category[]='.$this->iri('drills').'&model.category[]='.$this->iri('garden')));
    }

    public function testADirectRelationWithARenamedParent(): void
    {
        $site = new Place('Site');
        $hall = new Place('Hall', $site);
        $shelf = new Place('Shelf', $hall);
        $other = new Place('Other site');
        self::persist($site, $hall, $shelf, $other, new Item('On the shelf', place: $shelf), new Item('In the hall', place: $hall), new Item('Elsewhere', place: $other));

        self::assertSame(['In the hall', 'On the shelf'], $this->names('place=/places/'.$hall->id));
    }

    public function testALoopInTheDataEnds(): void
    {
        $this->categories['tools']->parent = $this->categories['drills'];
        self::em()->flush();

        self::assertSame(['Drill', 'Hammer', 'Saw'], $this->names('model.category='.$this->iri('power')));
    }

    public function testAnIriOfAnotherResourceOrOfNoRecordFindsNothing(): void
    {
        $place = new Place('Site');
        self::persist($place);

        self::assertSame([], $this->names('model.category=/places/'.$place->id));
        self::assertSame([], $this->names('model.category=/categories/999999'));
    }

    public function testAnOperatorIsRefused(): void
    {
        foreach (['model.category[ne]=', 'place[foo]='] as $query) {
            self::client()->request('GET', '/items?'.$query.$this->iri('tools'));
            self::assertResponseStatusCodeSame(422, $query);
        }
    }

    public function testTheTreeIsReadInOneRecursiveQuery(): void
    {
        $client = self::client();
        $client->disableReboot();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        \assert($holder instanceof BacktraceDebugDataHolder);
        $holder->reset();

        $client->request('GET', '/items?model.category[]='.$this->iri('tools').'&model.category[]='.$this->iri('garden'));

        self::assertResponseIsSuccessful();
        self::assertCount(1, array_filter(array_merge(...array_values($holder->getData())), static fn (array $query): bool => str_contains((string) $query['sql'], 'WITH RECURSIVE')));
    }

    public function testIsDocumentedAsIris(): void
    {
        $parameters = self::createClient()->request('GET', '/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']])->toArray()['paths']['/items']['get']['parameters'];
        $documented = array_column($parameters, null, 'name');

        foreach (['model.category', 'place'] as $key) {
            self::assertSame('iri-reference', $documented[$key]['schema']['format'] ?? null, $key);
            self::assertSame('iri-reference', $documented[$key.'[]']['schema']['items']['format'] ?? null, $key.'[]');
        }
        self::assertSame('The category, as an IRI. The categories below it are included.', $documented['model.category']['description']);
    }

    private function iri(string $category): string
    {
        return '/categories/'.$this->categories[$category]->id;
    }

    /** @return list<string> */
    private function names(string $query): array
    {
        return array_column(self::get('/items?order[name]=asc&'.$query)['member'], 'name');
    }
}
