<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class ChatFile extends Constraint
{
    public string $unreadable = 'conversation_message.file.unreadable';

    public string $tooLarge = 'conversation_message.file.too_large';

    public string $type = 'conversation_message.file.type';

    public string $typeWithoutCodeExecution = 'conversation_message.file.type_without_code_execution';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
