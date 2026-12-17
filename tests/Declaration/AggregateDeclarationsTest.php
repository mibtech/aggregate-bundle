<?php

namespace Mibtech\FoundryBundle\Tests\Declaration;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Aggregate\AggregateDeclarations;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Aggregate\Extension\FieldPolicyInterface;
use Mibtech\FoundryBundle\Aggregate\Extension\RowPreservingFilterInterface;
use Mibtech\FoundryBundle\Aggregate\GroupKind;
use Mibtech\FoundryBundle\Aggregate\Metadata\AggregateOperationDecorator;
use Mibtech\FoundryBundle\Aggregate\ServedFields;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldPolicy;
use Mibtech\FoundryBundle\Sensitivity\SensitiveFieldResolver;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Order;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Region;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Tag;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Visit;
use Mibtech\FoundryBundle\Tests\Fixtures\Extension\PersonalDataPolicy;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;

final class AggregateDeclarationsTest extends KernelTestCase
{
    #[TestWith([['note'], [], 'a text column is not a key'])]
    #[TestWith([['id'], [], 'an identifier makes one group per row'])]
    #[TestWith([['archived'], [], 'the collection does not serve it'])]
    #[TestWith([['customer.email'], [], 'the collection does not serve it'])]
    #[TestWith([['partner.orders'], [], 'the collection does not serve it'])]
    #[TestWith([['customer.nope'], [], 'the collection does not serve it'])]
    #[TestWith([['status.length'], [], '"status" is not a to-one relation served and not refused'])]
    #[TestWith([[], ['status'], 'only a numeric column is a measure'])]
    #[TestWith([[], ['nope'], 'no such column'])]
    public function testAWrongDeclarationFailsWhenTheMetadataIsBuilt(array $groupBy, array $measures, string $why): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($why);

        self::declarations()->resolve(Order::class, self::collection(Order::class), new Aggregatable($groupBy, $measures));
    }

    public function testAToManyRelationIsNoKey(): void
    {
        $this->expectExceptionMessage('a to-many relation makes no group');

        self::declarations()->resolve(Customer::class, self::collection(Customer::class), new Aggregatable(['orders']));
    }

    public function testAPathNeedsTheRefGroupOfTheRecordItCrosses(): void
    {
        $this->expectExceptionMessage('the list does not declare the customer:ref group');

        $collection = self::collection(Order::class);
        self::declarations()->resolve(Order::class, $collection->withNormalizationContext(['groups' => ['order:read']]), new Aggregatable(['customer.country']));
    }

    public function testAKeyIsTypedByItsColumn(): void
    {
        $declaration = self::declarations()->resolve(Order::class, self::collection(Order::class), new Aggregatable(['status', 'orderedAt', 'customer', 'customer.region'], ['amount']));

        self::assertSame(['status' => GroupKind::Scalar, 'orderedAt' => GroupKind::Date, 'customer' => GroupKind::Relation, 'customer.region' => GroupKind::Relation], $declaration->groupBy);
        self::assertSame(['customer' => Customer::class, 'customer.region' => Region::class], $declaration->relationTargets);
        self::assertSame(['amount' => ['type' => 'decimal', 'scale' => 2]], $declaration->measures);
    }

    public function testASensitiveFieldIsNeitherADerivedNorADeclaredKey(): void
    {
        $declarations = self::declarations(new SensitiveFieldPolicy(new SensitiveFieldResolver()));

        $derived = $declarations->resolve(Visit::class, self::collection(Visit::class), new Aggregatable(measures: ['cost']));
        self::assertSame(['status', 'visitedAt'], $derived->groupByFields(), 'nor a relation to a record that carries one, unless declared');

        $this->expectExceptionMessage('cannot group by "reason"');
        $declarations->resolve(Visit::class, self::collection(Visit::class), new Aggregatable(['reason']));
    }

    public function testAPolicyRefusesATargetThroughAPathButNotAsADirectKey(): void
    {
        $declarations = self::declarations(new class implements FieldPolicyInterface {
            public function refusedFields(string $class): array
            {
                return [];
            }

            public function refusesTarget(string $class): bool
            {
                return Region::class === $class;
            }

            public function derives(string $class, string $field): bool
            {
                return true;
            }
        });

        self::assertArrayHasKey('region', $declarations->resolve(Customer::class, self::collection(Customer::class), new Aggregatable(['region']))->groupBy);
        $this->expectExceptionMessage('cannot group by "customer.region"');
        $declarations->resolve(Order::class, self::collection(Order::class), new Aggregatable(['customer.region']));
    }

    public function testAFilterAcrossAToManyRelationIsRefusedUnlessItKeepsTheRows(): void
    {
        $crossing = static fn (object $filter, string $property): GetCollection => self::collection(Customer::class)->withParameters(new Parameters(['orders' => new QueryParameter(filter: $filter, property: $property)]));
        $resolve = static fn (GetCollection $collection) => self::declarations()->resolve(Customer::class, $collection, new Aggregatable(['country']));

        self::assertSame(['country'], $resolve($crossing(new ExistsFilter(), 'orders'))->groupByFields(), 'IS EMPTY joins nothing');
        self::assertSame(['country'], $resolve($crossing(new class implements FilterInterface, RowPreservingFilterInterface {
            public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
            {
            }

            public function getDescription(string $resourceClass): array
            {
                return [];
            }
        }, 'orders.status'))->groupByFields());
        $this->expectExceptionMessage('filter "orders" crosses the to-many relation "orders"');
        $resolve($crossing(new ExactFilter(), 'orders.status'));
    }

    public function testADerivedGroupByKeepsOnlyTheOwningSideOfAOneToOne(): void
    {
        $declaration = self::declarations()->resolve(Customer::class, self::collection(Customer::class), new Aggregatable());

        self::assertNotContains('profile', $declaration->groupByFields());
    }

    public function testALegacyFilterAcrossAToManyRelationIsRefused(): void
    {
        $this->expectExceptionMessage('crosses the to-many relation "orders"');

        self::declarations()->resolve(Customer::class, self::collection(Customer::class)->withFilters(['test.orders_status_filter']), new Aggregatable(['country']));
    }

    public function testACompositeIdentifierIsRefused(): void
    {
        $this->expectExceptionMessage('composite identifier');

        self::declarations()->resolve(Tag::class, new GetCollection(uriTemplate: '/tags', class: Tag::class), new Aggregatable(['name']));
    }

    private static function declarations(FieldPolicyInterface $policy = new PersonalDataPolicy()): AggregateDeclarations
    {
        $container = self::getContainer();
        $doctrine = $container->get('doctrine');
        $serializerMetadata = $container->get('serializer.mapping.class_metadata_factory');
        \assert($doctrine instanceof ManagerRegistry && $serializerMetadata instanceof ClassMetadataFactoryInterface);

        $filters = $container->get('api_platform.filter_locator');
        \assert($filters instanceof ContainerInterface);

        return new AggregateDeclarations($doctrine, new ServedFields($serializerMetadata), [$policy], [], $filters);
    }

    /** @param class-string $class */
    private static function collection(string $class): GetCollection
    {
        return self::collectionOf($class) ?? throw new \LogicException($class.' has no collection.');
    }

    /** @param class-string $class */
    private static function collectionOf(string $class): ?GetCollection
    {
        $factory = self::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        \assert($factory instanceof ResourceMetadataCollectionFactoryInterface);

        return AggregateOperationDecorator::primaryCollection($factory->create($class), $class);
    }
}
