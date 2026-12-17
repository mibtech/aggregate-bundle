<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ConversationRenameInput
{
    #[Groups(['conversation:update'])]
    #[Assert\NotBlank(message: 'conversation.title.required', normalizer: 'trim')]
    #[Assert\Length(max: 120)]
    public ?string $title = null;
}
