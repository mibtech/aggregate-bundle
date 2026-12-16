<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Article;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\ArticleStatus;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FilterTest extends FoundryApiTestCase
{
    /** @param list<string> $titles */
    #[DataProvider('textQueries')]
    public function testFiltersText(string $query, array $titles): void
    {
        self::persist(new Article('Zeta North'), new Article('Zeta South'), new Article('Omega North'));

        self::assertSame($titles, array_column(self::get('/articles?order[title]=asc&'.$query)['member'], 'title'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function textQueries(): iterable
    {
        yield 'equals' => ['title=Zeta North', ['Zeta North']];
        yield 'any of' => ['title[]=Zeta North&title[]=Omega North', ['Omega North', 'Zeta North']];
        yield 'not equal' => ['title[start]=Zeta&title[ne]=Zeta North', ['Zeta South']];
        yield 'contains' => ['title[contains]=eta', ['Zeta North', 'Zeta South']];
        yield 'starts with' => ['title[start]=Omega', ['Omega North']];
        yield 'ends with' => ['title[end]=South', ['Zeta South']];
        yield 'word starts with' => ['title[word]=Sou', ['Zeta South']];
    }

    /** @param list<string> $titles */
    #[DataProvider('enumQueries')]
    public function testFiltersAnEnum(string $query, array $titles): void
    {
        self::persist(new Article('Draft'), new Article('Published', ArticleStatus::Published), new Article('Archived', ArticleStatus::Archived));

        self::assertSame($titles, array_column(self::get('/articles?order[title]=asc&'.$query)['member'], 'title'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function enumQueries(): iterable
    {
        yield 'equals' => ['status=published', ['Published']];
        yield 'any of' => ['status[]=draft&status[]=archived', ['Archived', 'Draft']];
        yield 'not equal' => ['status[ne]=draft', ['Archived', 'Published']];
    }

    public function testFiltersADate(): void
    {
        self::persist(new Article('Old', publishedAt: new \DateTimeImmutable('2020-01-01')), new Article('New', publishedAt: new \DateTimeImmutable('2026-06-01')));

        self::assertSame(['New'], array_column(self::get('/articles?publishedAt[gte]=2026-01-01')['member'], 'title'));
        self::assertSame(['Old'], array_column(self::get('/articles?publishedAt[lt]=2026-01-01T00:00:00.000Z')['member'], 'title'));
    }

    public function testFiltersByOwnIri(): void
    {
        [$a, $b] = [new Article('A'), new Article('B')];
        self::persist($a, $b);
        [$aIri, $bIri] = ['/articles/'.$a->id, '/articles/'.$b->id];

        self::assertSame([$bIri], array_column(self::get('/articles?id='.$bIri)['member'], '@id'));
        self::assertSame([$aIri, $bIri], array_column(self::get("/articles?order[id]=asc&id[]={$aIri}&id[]={$bIri}")['member'], '@id'));
        self::assertSame([$aIri], array_column(self::get('/articles?id[ne]='.$bIri)['member'], '@id'));
        self::assertCount(2, self::get('/articles?id=')['member'], 'an empty own identifier is ignored');
    }

    public function testRejectsTheIriOfAnotherResource(): void
    {
        $customer = new Customer('Acme');
        self::persist($customer);

        $body = self::client()->request('GET', '/articles?id=/customers/'.$customer->id)->toArray(false);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('filter.other_resource_iri', $body['detail'], 'the app translates the key in its errors domain');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        \assert($translator instanceof TranslatorInterface);
        foreach (['en' => 'This IRI belongs to another resource.', 'fr' => 'Cet IRI appartient à une autre ressource.'] as $locale => $message) {
            self::assertSame($message, $translator->trans('filter.other_resource_iri', [], 'errors', $locale));
        }
        self::assertNotSame('filter.other_resource_iri', $translator->trans('filter.other_resource_iri', [], 'errors', 'ar'));
    }

    public function testFiltersAndSortsThroughARelation(): void
    {
        [$zn, $zs, $on] = [new Customer('Zeta North'), new Customer('Zeta South'), new Customer('Omega North')];
        self::persist($zn, $zs, $on, new Article('1', author: $zn), new Article('2', author: $zs), new Article('3', author: $on));

        self::assertSame(['2', '1'], array_column(self::get('/articles?author.name[start]=Zeta&order[author.name]=desc')['member'], 'title'));
        self::assertSame(['3'], array_column(self::get('/articles?author=/customers/'.$on->id)['member'], 'title'));
    }

    #[DataProvider('badValues')]
    public function testRejectsABadFilterValue(string $query): void
    {
        self::client()->request('GET', '/articles?'.$query);

        self::assertResponseStatusCodeSame(422, $query);
    }

    /** @return iterable<string, array{string}> */
    public static function badValues(): iterable
    {
        yield 'date' => ['publishedAt[gt]=not-a-date'];
        yield 'date without operator' => ['publishedAt=2020-01-01'];
        yield 'date range' => ['publishedAt[between]=2020-01-01..2030-01-01'];
        yield 'text operator' => ['title[foo]=x'];
        yield 'enum value' => ['status=deleted'];
        yield 'enum operator' => ['status[foo]=draft'];
        yield 'own identifier operator' => ['id[foo]=/articles/1'];
        yield 'field of a related record' => ['author.name[foo]=x'];
        yield 'sort on an undeclared field' => ['order[status]=asc'];
    }

    public function testDocumentsOnlyAcceptedForms(): void
    {
        $documented = array_column(self::createClient()->request('GET', '/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']])->toArray()['paths']['/articles']['get']['parameters'], 'name');

        foreach (['publishedAt[gte]', 'title[contains]', 'status[ne]', 'id[ne]', 'author[]'] as $form) {
            self::assertContains($form, $documented);
        }
        self::assertNotContains('publishedAt[between]', $documented);
        self::assertNotContains('order', $documented);
    }
}
