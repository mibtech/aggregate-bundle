<?php

namespace Mibtech\FoundryBundle\Chat;

final class AnswerCut extends \RuntimeException
{
    /** @param ?string $stopReason null when the stream ended before the message did */
    public function __construct(
        public readonly ?string $stopReason,
        string $message,
    ) {
        parent::__construct($message);
    }
}
