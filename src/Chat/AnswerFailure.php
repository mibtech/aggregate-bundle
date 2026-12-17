<?php

namespace Mibtech\FoundryBundle\Chat;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;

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
            $failure instanceof AnswerCut && \in_array($failure->stopReason, ['max_tokens', 'pause_turn'], true) => 'chat.truncated',
            $failure instanceof NotResumable => 'chat.not_resumable',
            $failure instanceof AnswerCut && 'model_context_window_exceeded' === $failure->stopReason,
            $failure instanceof BadRequestException && str_contains((string) $failure->getAPIMessage(), 'prompt is too long') => 'chat.context_exceeded',
            default => 'chat.provider_failed',
        };
    }

    public static function retryAfterSeconds(\Throwable $failure): ?int
    {
        if ($failure instanceof RateLimitException || ($failure instanceof APIStatusException && 'rate_limit_error' === $failure->getType())) {
            $retryAfter = $failure->response?->getHeaderLine('retry-after') ?? '';
            if (!is_numeric($retryAfter)) {
                return self::OVERLOAD_RETRY_SECONDS;
            }

            return (int) $retryAfter <= self::LONGEST_RETRY_WAIT_SECONDS ? (int) $retryAfter : null;
        }

        return match (true) {
            $failure instanceof InternalServerException,
            $failure instanceof APIStatusException && \in_array($failure->getType(), ['overloaded_error', 'api_error'], true),
            $failure instanceof APIConnectionException,
            $failure instanceof AnswerCut && null === $failure->stopReason => self::OVERLOAD_RETRY_SECONDS,
            default => null,
        };
    }

    public static function messageKey(string $code): string
    {
        return substr($code, \strlen('chat.'));
    }
}
