<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\ChatFiles;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Validator\ChatFile;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ChatFile]
final class ChatFileInput
{
    #[ApiProperty(description: 'The file\'s name, as the person chose it.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank(message: 'conversation_message.file.filename_required')]
    #[Assert\Length(max: 255)]
    public ?string $filename = null;

    #[ApiProperty(description: 'The file\'s content as a base64 data URL, as the AI SDK sends a file part: `data:<type>;base64,<content>`. The type is read from the content, not from the URL.')]
    #[Groups([ConversationMessage::CREATE])]
    public ?string $url = null;

    private ?string $content = null;

    public function content(): ?string
    {
        if (null === $this->content && null !== $this->url) {
            $this->content = ChatFiles::decodeDataUrl($this->url);
            $this->url = null;
        }

        return $this->content;
    }

    public function cleanFilename(): string
    {
        return ChatFiles::cleanFilename((string) $this->filename);
    }
}
