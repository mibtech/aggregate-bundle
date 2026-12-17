<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class ChatLanguage extends Constraint
{
    public string $unknown = 'conversation_message.locale.unknown';
}
