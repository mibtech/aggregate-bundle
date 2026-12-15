<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[GetCollection(security: "is_granted('ROLE_ADMIN')", normalizationContext: ['groups' => ['region:read']])]
#[Get(security: "is_granted('ROLE_ADMIN')", normalizationContext: ['groups' => ['region:read']])]
class Region
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\Column]
        #[Groups(['region:read', 'region:ref'])]
        public string $name,
    ) {
    }
}
