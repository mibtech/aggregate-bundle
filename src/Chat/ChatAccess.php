<?php

namespace Mibtech\FoundryBundle\Chat;

final class ChatAccess
{
    public const string ATTRIBUTE = 'mibtech_foundry.chat.use';

    public const string GRANTED = "is_granted('".self::ATTRIBUTE."')";
}
