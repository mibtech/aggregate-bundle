<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[Aggregatable(groupBy: ['category'])]
#[ApiResource(operations: [new GetCollection(uriTemplate: '/catalog/featured_products')], normalizationContext: ['groups' => ['product:read']])]
#[ApiResource(operations: [new GetCollection(uriTemplate: '/products'), new Get(uriTemplate: '/products/{id}')], normalizationContext: ['groups' => ['product:read']])]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** @var Collection<int, Product> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent', fetch: 'EAGER')]
    #[Groups(['product:read'])]
    public Collection $parts;

    public function __construct(
        #[ORM\Column]
        #[Groups(['product:read'])]
        public string $category,
        #[ORM\ManyToOne(inversedBy: 'parts')]
        public ?Product $parent = null,
    ) {
        $this->parts = new ArrayCollection();
    }
}
