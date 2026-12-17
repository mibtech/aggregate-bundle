<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Filter\PseudonymExactFilter;
use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[ORM\Entity]
#[GetCollection(
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['contact:read']],
    parameters: ['email' => new QueryParameter(filter: PseudonymExactFilter::class)],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['contact:read']])]
class Contact
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['contact:read'])]
    public ?int $id = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['contact:read'])]
    #[ApiProperty(security: "is_granted('ROLE_ADMIN')")]
    #[Sensitive(Treatment::Pseudonymize)]
    public ?string $note = null;

    public function __construct(
        #[ORM\Column]
        #[Groups(['contact:read', 'contact:ref'])]
        public string $name,
        #[ORM\Column(nullable: true)]
        #[Groups(['contact:read', 'contact:ref'])]
        #[Sensitive(Treatment::Pseudonymize)]
        public ?string $email = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['contact:read', 'contact:ref'])]
        #[SerializedName('mobile')]
        #[Sensitive(Treatment::Hidden)]
        public ?string $phone = null,
        #[ORM\ManyToOne]
        #[Groups(['contact:read'])]
        public ?Contact $manager = null,
    ) {
    }
}
