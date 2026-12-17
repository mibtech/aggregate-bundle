<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class ChatMessageLength extends Constraint
{
    public string $tooLong = 'conversation_message.text.too_long';
}
