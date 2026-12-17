<?php

namespace Mibtech\FoundryBundle\Chat\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class ClientTools extends Constraint
{
    public const int MAX_COUNT = 16;

    public const int MAX_TOTAL_BYTES = 32768;

    public string $tooMany = 'conversation_message.client_tools.too_many';

    public string $tooLarge = 'conversation_message.client_tools.too_large';

    public string $repeated = 'conversation_message.client_tool.repeated';

    public string $taken = 'conversation_message.client_tool.taken';
}
