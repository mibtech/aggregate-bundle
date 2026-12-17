<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Aggregate\Attribute\Aggregatable;
use Mibtech\FoundryBundle\Filter\PseudonymExactFilter;
use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[Aggregatable(groupBy: ['status', 'visitedAt', 'contact'], measures: ['cost'])]
#[GetCollection(
    description: "A contact's visits.\nSecond line, not a purpose.",
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['groups' => ['visit:read', 'contact:ref']],
    parameters: [
        'status' => new QueryParameter(filter: new ExactFilter(), description: 'The visit status.'),
        'reason' => new QueryParameter(filter: PseudonymExactFilter::class),
        'room' => new QueryParameter(filter: new ExactFilter()),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['visitedAt', 'reason']),
    ],
)]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => ['visit:read', 'contact:ref']])]
class Visit
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups(['visit:read'])]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[Groups(['visit:read'])]
        public ?Contact $contact = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['visit:read'])]
        public ?string $status = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['visit:read'])]
        #[Sensitive(Treatment::Pseudonymize)]
        public ?string $reason = null,
        #[ORM\Column(nullable: true)]
        #[Groups(['visit:read'])]
        #[Sensitive(Treatment::Hidden)]
        public ?string $room = null,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        #[Groups(['visit:read'])]
        public ?\DateTimeImmutable $visitedAt = null,
        #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2, nullable: true)]
        #[Groups(['visit:read'])]
        public ?string $cost = null,
    ) {
    }
}
