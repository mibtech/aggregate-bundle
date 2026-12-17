<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\Get;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
#[Get(security: 'object == user')]
class User implements UserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Column]
        public string $email,
        #[ORM\Column(type: Types::JSON)]
        public array $roles = ['ROLE_USER'],
        #[ORM\Column(nullable: true)]
        #[Sensitive(Treatment::Pseudonymize)]
        public ?string $displayName = null,
    ) {
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }
}
