<?php

namespace Mibtech\FoundryBundle\Chat;

final class NoPendingToolCall extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('No answer of this conversation awaits tool outputs.');
    }
}
