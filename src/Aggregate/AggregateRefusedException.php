<?php

namespace Mibtech\AggregateBundle\Aggregate;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Translation\TranslatableMessage;

/** A 422 whose message is already translated; the untranslated message stays readable for an app's own error format. */
final class AggregateRefusedException extends UnprocessableEntityHttpException
{
    public function __construct(public readonly TranslatableMessage $translatable, string $message)
    {
        parent::__construct($message);
    }
}
