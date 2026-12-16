<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Profile
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\OneToOne(inversedBy: 'profile')]
        public Customer $customer,
    ) {
    }
}
