<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mibtech\FoundryBundle\Chat\Repository\ConversationMessageEventRepository;

#[ORM\Entity(repositoryClass: ConversationMessageEventRepository::class)]
#[ORM\Index(name: 'conversation_message_event_created_at_idx', columns: ['created_at'])]
class ConversationMessageEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?string $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConversationMessage $message;

    #[ORM\Column(type: Types::TEXT)]
    private string $data;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(ConversationMessage $message, string $data, \DateTimeImmutable $createdAt)
    {
        $this->message = $message;
        $this->data = $data;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getMessage(): ConversationMessage
    {
        return $this->message;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
