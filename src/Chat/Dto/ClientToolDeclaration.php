<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class ClientToolDeclaration
{
    public const int MAX_SCHEMA_BYTES = 8192;

    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-zA-Z0-9_-]{1,64}$/', message: 'conversation_message.client_tool.name')]
    public ?string $name = null;

    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 1024)]
    public ?string $description = null;

    /** @var array<string, mixed>|null */
    #[ApiProperty(description: 'A JSON Schema object describing the tool input.', schema: ['type' => 'object'])]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotNull]
    public ?array $inputSchema = null;

    #[Assert\Callback]
    public function validateSchema(ExecutionContextInterface $context): void
    {
        if (null === $this->inputSchema) {
            return;
        }
        if ('object' !== ($this->inputSchema['type'] ?? null)) {
            $context->buildViolation('conversation_message.client_tool.schema_not_object')->atPath('inputSchema')->addViolation();
        }
        if (\strlen((string) json_encode($this->inputSchema)) > self::MAX_SCHEMA_BYTES) {
            $context->buildViolation('conversation_message.client_tool.schema_too_large')->setParameter('limit', (string) self::MAX_SCHEMA_BYTES)->atPath('inputSchema')->addViolation();
        }
    }
}
