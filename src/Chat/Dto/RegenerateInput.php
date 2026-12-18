<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Validator\ChatMessageLength;
use Mibtech\FoundryBundle\Chat\Validator\ClientTools;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class RegenerateInput
{
    #[ApiProperty(description: 'The question edited: a new version of it, with the files of the question, is answered. Absent, the question is answered again as it was.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\When(expression: 'this.text !== null', constraints: [new Assert\NotBlank(message: 'conversation_message.text.required', normalizer: 'trim')])]
    #[ChatMessageLength]
    public ?string $text = null;

    #[ApiProperty(description: 'The context of the new answer; absent, the question\'s own.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\Valid]
    public ?ConversationMessageContext $context = null;

    /** @var list<ClientToolDeclaration> */
    #[ApiProperty(description: 'The tools this client runs on its own screen, as on a send.')]
    #[Groups([ConversationMessage::CREATE])]
    #[ClientTools]
    #[Assert\Valid]
    public array $clientTools = [];
}
