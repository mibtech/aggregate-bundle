<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ShownThread
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function show(Conversation $conversation, ?ConversationMessage $leaf, string $locale): void
    {
        foreach ($conversation->follow($leaf) as $message) {
            $message->abandonClientCalls($this->translator->trans('client_tool_not_run', [], 'chat', $locale));
        }
    }
}
