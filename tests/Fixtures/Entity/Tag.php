<?php

namespace Mibtech\AggregateBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Tag
{
    public function __construct(
        #[ORM\Id, ORM\Column]
        public string $scope,
        #[ORM\Id, ORM\Column]
        public string $name,
    ) {
    }
}
