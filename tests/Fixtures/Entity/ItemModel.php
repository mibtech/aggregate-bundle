<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\Get;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[Get(security: "is_granted('ROLE_USER')")]
class ItemModel
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        public ?Category $category = null,
    ) {
    }
}
