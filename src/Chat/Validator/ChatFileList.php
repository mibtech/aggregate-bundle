<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class ChatFileList extends Constraint
{
    public string $tooMany = 'conversation_message.files.too_many';
}
