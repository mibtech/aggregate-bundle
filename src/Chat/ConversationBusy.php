<?php

namespace Mibtech\FoundryBundle\Chat;

final class ConversationBusy extends \RuntimeException
{
    public function __construct(public readonly int $answeringMessageId)
    {
        parent::__construct(\sprintf('Message %d is still being answered.', $answeringMessageId));
    }
}
