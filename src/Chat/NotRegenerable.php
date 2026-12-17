<?php

namespace Mibtech\FoundryBundle\Chat;

final class NotRegenerable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Only a question is answered again.');
    }
}
