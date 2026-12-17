<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ApplyProposalInput
{
    public const string GROUP = 'conversation_message:apply';

    #[ApiProperty(description: 'The reference of a `data-proposal` part of the message, its `id`.', example: 'prp_8f3a0c2d19e4b7a6')]
    #[Groups([self::GROUP])]
    #[Assert\NotBlank]
    public ?string $proposal = null;
}
