<?php

namespace Mibtech\FoundryBundle\Chat\Enum;

enum ConversationMessageRole: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
