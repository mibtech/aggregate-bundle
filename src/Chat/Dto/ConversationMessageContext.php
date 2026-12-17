<?php

namespace Mibtech\FoundryBundle\Chat\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Validator\ChatLanguage;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ConversationMessageContext
{
    public const string QUERY_PATH = '#^/#';

    #[ApiProperty(description: 'The language of the answer, one of the chat\'s `languages`.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank(message: 'conversation_message.locale.required')]
    #[ChatLanguage]
    public ?string $locale = null;

    #[ApiProperty(description: 'The person\'s time zone, for words like "this month".')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\NotBlank(message: 'conversation_message.timezone.required')]
    #[Assert\Timezone]
    public ?string $timezone = null;

    #[ApiProperty(description: 'The API call behind the page the person is on, as the client issued it: information for the model, never a filter.')]
    #[Groups([ConversationMessage::CREATE])]
    #[Assert\Length(max: 2000)]
    #[Assert\Regex(pattern: self::QUERY_PATH, message: 'conversation_message.query.not_a_path')]
    public ?string $query = null;

    /** @return array{locale: string, timezone: string, query?: ?string} */
    public function toArray(): array
    {
        return ['locale' => (string) $this->locale, 'timezone' => (string) $this->timezone, 'query' => '' === $this->query ? null : $this->query];
    }
}
