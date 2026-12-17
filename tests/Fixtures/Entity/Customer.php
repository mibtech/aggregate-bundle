<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ComparisonFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Filter\SearchParameter;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[ORM\Entity]
#[Aggregatable(dayWindow: 31)]
#[GetCollection(
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['customer:read']],
    parameters: [
        'createdAt' => new QueryParameter(filter: new ComparisonFilter(new ExactFilter())),
        'q' => new SearchParameter(['name', 'segment', 'address.city']),
        'segmentQ' => new SearchParameter(['segment']),
    ],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['customer:read']])]
class Customer
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['customer:read'])]
    public ?int $id = null;

    /** @var Collection<int, Order> */
    #[ORM\OneToMany(targetEntity: Order::class, mappedBy: 'customer')]
    #[Groups(['customer:read'])]
    public Collection $orders;

    public function __construct(
        #[ORM\Column]
        #[Groups(['customer:read', 'customer:ref'])]
        public string $name,
        #[ORM\Column(length: 2, nullable: true)]
        #[Groups(['customer:read', 'customer:ref'])]
        public ?string $country = null,
        #[ORM\ManyToOne]
        #[Groups(['customer:read', 'customer:ref'])]
        public ?Region $region = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['customer:read'])]
        public ?string $email = null,
        #[ORM\Column]
        #[Groups(['customer:read'])]
        public bool $hidden = false,
        #[ORM\Column(nullable: true)]
        #[Groups(['customer:read'])]
        public ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->orders = new ArrayCollection();
        $this->address = new Address();
    }

    #[ORM\Column(nullable: true)]
    #[Groups(['customer:read', 'customer:ref'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    public ?string $segment = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['customer:read'])]
    #[SerializedName('level')]
    public ?string $tier = null;

    #[ORM\ManyToOne]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    public ?Region $territory = null;

    #[ORM\Embedded]
    public Address $address;

    #[ORM\OneToOne(mappedBy: 'customer')]
    #[Groups(['customer:read'])]
    public ?Profile $profile = null;
}
