<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Entity;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;
use Mibtech\FoundryBundle\Sensitivity\Treatment;
use Mibtech\FoundryBundle\Tests\Fixtures\State\TicketProcessor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[GetCollection(description: 'Support tickets.', security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => [self::READ]])]
#[Get(security: "is_granted('ROLE_USER')", normalizationContext: ['groups' => [self::READ]])]
#[Post(
    description: 'Open a ticket.',
    security: "is_granted('ROLE_TICKETS')",
    normalizationContext: ['groups' => [self::READ]],
    denormalizationContext: ['groups' => [self::WRITE]],
    processor: TicketProcessor::class,
)]
#[Patch(
    security: "is_granted('ROLE_TICKETS')",
    normalizationContext: ['groups' => [self::READ]],
    denormalizationContext: ['groups' => [self::WRITE]],
    processor: TicketProcessor::class,
)]
#[Delete(security: "is_granted('ROLE_ADMIN')")]
#[Post(
    uriTemplate: '/tickets/{id}/close',
    description: 'Close the ticket.',
    security: "is_granted('ROLE_TICKETS')",
    normalizationContext: ['groups' => [self::READ]],
    input: false,
    processor: TicketProcessor::class,
    name: TicketProcessor::CLOSE,
)]
class Ticket
{
    public const string READ = 'ticket:read';

    public const string WRITE = 'ticket:write';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    #[Groups([self::READ])]
    public ?int $id = null;

    #[ORM\Column]
    #[Groups([self::READ, self::WRITE])]
    #[Assert\NotBlank]
    public string $title = '';

    #[ORM\Column(nullable: true)]
    #[Groups([self::READ, self::WRITE])]
    #[Sensitive(Treatment::Pseudonymize)]
    public ?string $requesterEmail = null;

    #[ORM\Column(nullable: true)]
    #[Groups([self::WRITE])]
    #[Sensitive(Treatment::Hidden)]
    public ?string $secretNote = null;

    #[ORM\ManyToOne]
    #[Groups([self::READ, self::WRITE])]
    public ?Contact $contact = null;

    #[ORM\Column(nullable: true)]
    #[Groups([self::READ])]
    public ?string $openedBy = null;

    #[ORM\Column]
    #[Groups([self::READ])]
    public bool $closed = false;
}
