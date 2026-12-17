<?php

namespace Mibtech\FoundryBundle\Chat;

final class ToolOutputsMismatch extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The tool outputs do not match the calls the answer awaits.');
    }
}
