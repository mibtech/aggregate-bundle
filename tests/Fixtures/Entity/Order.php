<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Filter\SearchParameter;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[ORM\Table(name: 'orders')]
#[Aggregatable(groupBy: ['status', 'orderedAt', 'customer', 'customer.country', 'customer.segment', 'partner', 'partner.country'], measures: ['amount', 'quantity', 'rate', 'secret', 'discount'])]
#[GetCollection(
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['order:read', 'customer:ref', 'region:ref']],
    parameters: [
        'status' => new QueryParameter(filter: new ExactFilter()),
        'customer' => new QueryParameter(filter: new IriFilter()),
        'customer.country' => new QueryParameter(filter: new ExactFilter(), property: 'customer.country'),
        'orderedAt' => new QueryParameter(filter: new ComparisonFilter(new ExactFilter())),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['orderedAt']),
        'q' => new SearchParameter(['customer.name', 'customer.segment', 'partner.name', 'customer.territory.name']),
    ],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['order:read']])]
class Order
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['order:read'])]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'orders')]
        #[Groups(['order:read'])]
        public ?Customer $customer = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['order:read'])]
        public ?string $status = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['order:read'])]
        public ?\DateTimeImmutable $orderedAt = null,
        #[ORM\Column(type: Types::DECIMAL, precision: 20, scale: 2, nullable: true)]
        #[Groups(['order:read'])]
        public ?string $amount = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['order:read'])]
        public ?int $quantity = null,
        // Stored at six decimals, served at two: the sums are rounded to the mapped scale.
        #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 2, nullable: true, columnDefinition: 'NUMERIC(14, 6)')]
        #[Groups(['order:read'])]
        public ?string $rate = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['order:read'])]
        #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
        public ?int $secret = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        #[Groups(['order:read'])]
        public ?string $note = null,
        #[ORM\Column]
        public bool $archived = false,
    ) {
    }

    #[ORM\ManyToOne]
    #[Groups(['order:read'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    public ?Customer $partner = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['order:read'])]
    #[ApiProperty(security: 'object.discount > 0')]
    public ?int $discount = null;
}
