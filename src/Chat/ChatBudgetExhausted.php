<?php

namespace Mibtech\FoundryBundle\Chat;

final class ChatBudgetExhausted extends \RuntimeException
{
    public const string MONTH = 'chat.budget_exhausted';

    public const string PERSON = 'chat.personal_budget_exhausted';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
