<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class ClientToolOutput
{
    public const int MAX_OUTPUT_BYTES = 16384;

    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    public ?string $toolCallId = null;

    #[ApiProperty(description: 'What the tool returned on the client, any JSON value. Omit it when the tool failed.')]
    #[Groups([ConversationMessage::CREATE])]
    public mixed $output = null;

    #[ApiProperty(description: 'Why the tool failed or was refused on the client, instead of an output.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank(allowNull: true)]
    #[Assert\Length(max: 1024)]
    public ?string $errorText = null;

    #[Assert\Callback]
    public function validateOutput(ExecutionContextInterface $context): void
    {
        if (null === $this->output && null === $this->errorText) {
            $context->buildViolation('conversation_message.tool_output.missing')->atPath('output')->addViolation();
        }
        if (\strlen((string) json_encode($this->output)) > self::MAX_OUTPUT_BYTES) {
            $context->buildViolation('conversation_message.tool_output.too_large')->setParameter('limit', (string) self::MAX_OUTPUT_BYTES)->atPath('output')->addViolation();
        }
    }

    public function failed(): bool
    {
        return null !== $this->errorText;
    }
}
