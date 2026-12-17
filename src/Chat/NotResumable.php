<?php

namespace Mibtech\FoundryBundle\Chat;

final class NotResumable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The answer\'s turn was kept before the chat moved to Anthropic\'s SDK: its tool calls cannot be sent back.');
    }
}
