<?php

namespace Mibtech\FoundryBundle\Tests\Filter;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Filter\EnumFilter;
use Mibtech\FoundryBundle\Filter\QueryParameterDecorator;
use Mibtech\FoundryBundle\Security\FieldReadAccess;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Article;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\ArticleStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class EnumFilterTest extends KernelTestCase
{
    public function testGivesApiPlatformTheEnumToCastTo(): void
    {
        $operation = new GetCollection(parameters: ['status' => new QueryParameter(filter: new EnumFilter(ArticleStatus::class))]);
        $inner = self::createStub(ResourceMetadataCollectionFactoryInterface::class);
        $inner->method('create')->willReturn(new ResourceMetadataCollection(Article::class, [new ApiResource(operations: ['list' => $operation])]));

        $parameter = new QueryParameterDecorator($inner, self::getContainer()->get('doctrine'), self::getContainer()->get(FieldReadAccess::class))->create(Article::class)->getOperation('list')->getParameters()?->get('status');

        self::assertEquals(Type::enum(ArticleStatus::class), $parameter?->getNativeType());
    }

    /** @param string|list<string>|array<string, string> $value */
    #[DataProvider('queries')]
    public function testBuildsTheCondition(string|array $value, string $condition): void
    {
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($em instanceof EntityManagerInterface);
        $queryBuilder = $em->createQueryBuilder()->select('o')->from(Article::class, 'o');
        $parameter = new QueryParameter(key: 'status', property: 'status')->withValue($value);

        new EnumFilter(ArticleStatus::class)->apply($queryBuilder, new QueryNameGenerator(), Article::class, context: ['parameter' => $parameter]);

        self::assertStringEndsWith('WHERE '.$condition, $queryBuilder->getDQL());
    }

    /** @return iterable<string, array{string|list<string>|array<string, string>, string}> */
    public static function queries(): iterable
    {
        yield 'equals' => ['draft', 'o.status = :status_p1'];
        yield 'any of' => [['draft', 'published'], 'o.status IN (:status_p1)'];
        yield 'not equal' => [['ne' => 'draft'], 'o.status != :status_p1'];
    }

    #[DataProvider('values')]
    public function testAcceptsOnlyValuesCastToTheEnum(mixed $value, bool $isValid): void
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        \assert($validator instanceof ValidatorInterface);

        self::assertSame($isValid, 0 === \count($validator->validate($value, EnumFilter::getValueConstraints())));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function values(): iterable
    {
        yield 'a case' => [ArticleStatus::Draft, true];
        yield 'cases' => [[ArticleStatus::Draft, ArticleStatus::Published], true];
        yield 'not equal to a case' => [['ne' => ArticleStatus::Draft], true];
        yield 'outside the enum' => ['deleted', false];
        yield 'one outside the enum' => [[ArticleStatus::Draft, 'deleted'], false];
        yield 'not equal to a value outside the enum' => [['ne' => 'deleted'], false];
        yield 'unknown operator' => [['foo' => ArticleStatus::Draft], false];
    }
}
