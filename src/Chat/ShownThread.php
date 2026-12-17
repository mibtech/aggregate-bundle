<?php

namespace Mibtech\FoundryBundle\Chat;

use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationMessage;
use Mibtech\FoundryBundle\Chat\Write\ChatProposals;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ShownThread
{
    public function __construct(
        private ChatProposals $proposals,
        private TranslatorInterface $translator,
    ) {
    }

    /** The messages no longer shown abandon what waits on the person: their client calls and their proposals. */
    public function show(Conversation $conversation, ?ConversationMessage $leaf, string $locale): void
    {
        $left = $conversation->follow($leaf);
        foreach ($left as $message) {
            $message->abandonClientCalls($this->translator->trans('client_tool_not_run', [], 'chat', $locale));
        }
        $this->proposals->expireOn($left);
    }
}
