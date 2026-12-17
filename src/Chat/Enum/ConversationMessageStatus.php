<?php

namespace Mibtech\FoundryBundle\Chat\Enum;

enum ConversationMessageStatus: string
{
    case Complete = 'complete';
    case Interrupted = 'interrupted';
    case Failed = 'failed';
    case AwaitingClient = 'awaiting_client';
}
