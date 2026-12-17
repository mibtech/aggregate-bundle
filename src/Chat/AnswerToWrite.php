<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Dto\ClientToolDeclaration;
use Mibtech\FoundryBundle\Chat\Dto\ClientToolOutput;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;

final readonly class AnswerToWrite
{
    /**
     * @param list<ClientToolDeclaration> $clientTools
     * @param list<ClientToolOutput>      $toolOutputs
     */
    public function __construct(
        public ?ConversationMessage $question,
        public ConversationMessage $answer,
        public string $locale,
        public array $clientTools,
        public array $toolOutputs = [],
        public ?ConversationMessage $replaces = null,
    ) {
    }
}
