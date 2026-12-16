<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Filter\DateFilter;
use Mibtech\FoundryBundle\Filter\EnumFilter;
use Mibtech\FoundryBundle\Filter\SelfIriFilter;
use Mibtech\FoundryBundle\Filter\TextFilter;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[GetCollection(
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['article:read']],
    parameters: [
        'id' => new QueryParameter(filter: SelfIriFilter::class),
        'title' => new QueryParameter(filter: new TextFilter()),
        'status' => new QueryParameter(filter: new EnumFilter(ArticleStatus::class)),
        'publishedAt' => new QueryParameter(filter: new DateFilter()),
        'author' => new QueryParameter(filter: new IriFilter()),
        'author.name' => new QueryParameter(filter: new TextFilter()),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['id', 'title', 'author.name']),
    ],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['article:read']])]
class Article
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['article:read'])]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        #[Groups(['article:read'])]
        public string $title,
        #[ORM\Column]
        #[Groups(['article:read'])]
        public ArticleStatus $status = ArticleStatus::Draft,
        #[ORM\Column(nullable: true)]
        #[Groups(['article:read'])]
        public ?\DateTimeImmutable $publishedAt = null,
        #[ORM\ManyToOne]
        #[Groups(['article:read'])]
        public ?Customer $author = null,
    ) {
    }
}
