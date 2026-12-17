<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;

final readonly class ChatTurn
{
    /**
     * @param list<ClientToolDeclaration> $clientTools
     * @param list<ClientToolOutput>      $toolOutputs
     */
    public function __construct(
        public Conversation $conversation,
        public ConversationMessage $answer,
        public string $locale,
        public string $requestLocale,
        public array $clientTools = [],
        public array $toolOutputs = [],
    ) {
    }

    public function resumes(): bool
    {
        return [] !== $this->toolOutputs;
    }
}
