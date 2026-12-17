<?php

namespace Mibtech\FoundryBundle\Tests\Filter;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Doctrine\Persistence\ManagerRegistry;
use Mibtech\FoundryBundle\Filter\IriTreeFilter;
use Mibtech\FoundryBundle\Filter\QueryParameterDecorator;
use Mibtech\FoundryBundle\Security\FieldReadAccess;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Item;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class IriTreeFilterDeclarationTest extends KernelTestCase
{
    #[TestWith([Item::class, 'model', 'parent', 'has no "parent" relation to itself'])]
    #[TestWith([Item::class, 'place', 'parent', 'has no "parent" relation to itself'])]
    #[TestWith([Item::class, 'name', 'parent', '"name" is not a to-one relation'])]
    #[TestWith([Item::class, 'model.nope', 'parent', '"nope" is not a to-one relation'])]
    #[TestWith([Customer::class, 'orders', 'parent', '"orders" is not a to-one relation'])]
    #[TestWith([Customer::class, 'profile', 'parent', '"profile" is not the owning side'])]
    public function testAWrongDeclarationFailsWhenTheMetadataIsBuilt(string $class, string $key, string $parent, string $why): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($why);

        self::decorated($class, $key, new IriTreeFilter($parent));
    }

    public function testAWalkableDeclarationPasses(): void
    {
        self::decorated(Item::class, 'model.category', new IriTreeFilter());
        self::decorated(Item::class, 'place', new IriTreeFilter('container'));

        $this->addToAssertionCount(1);
    }

    /** @param class-string $class */
    private static function decorated(string $class, string $key, IriTreeFilter $filter): void
    {
        $operation = new GetCollection(class: $class, parameters: [$key => new QueryParameter(filter: $filter)]);
        $inner = self::createStub(ResourceMetadataCollectionFactoryInterface::class);
        $inner->method('create')->willReturn(new ResourceMetadataCollection($class, [new ApiResource(class: $class, operations: ['list' => $operation])]));
        $doctrine = self::getContainer()->get('doctrine');
        \assert($doctrine instanceof ManagerRegistry);

        $readAccess = self::getContainer()->get(FieldReadAccess::class);
        \assert($readAccess instanceof FieldReadAccess);

        new QueryParameterDecorator($inner, $doctrine, $readAccess)->create($class);
    }
}
