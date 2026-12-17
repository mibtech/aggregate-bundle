<?php

namespace Mibtech\FoundryBundle\Chat;

use Symfony\AI\Platform\Exception\ExceedContextSizeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Exception\ServerException;

final class AnswerFailure
{
    public const string REFUSED = 'chat.refused';

    public const string WORKER_LOST = 'chat.worker_lost';

    private const int OVERLOAD_RETRY_SECONDS = 2;

    private const int LONGEST_RETRY_WAIT_SECONDS = 10;

    public static function codeOf(\Throwable $failure): string
    {
        return match (true) {
            $failure instanceof ChatBudgetExhausted => $failure->errorCode,
            $failure instanceof MaxOutputTokensException => 'chat.truncated',
            $failure instanceof ExceedContextSizeException => 'chat.context_exceeded',
            default => 'chat.provider_failed',
        };
    }

    public static function retryAfterSeconds(\Throwable $failure): ?int
    {
        return match (true) {
            $failure instanceof RateLimitExceededException => $failure->getRetryAfter() <= self::LONGEST_RETRY_WAIT_SECONDS ? $failure->getRetryAfter() : null,
            $failure instanceof ServerException, $failure instanceof IncompleteStreamException => self::OVERLOAD_RETRY_SECONDS,
            default => null,
        };
    }

    public static function messageKey(string $code): string
    {
        return substr($code, \strlen('chat.'));
    }
}
