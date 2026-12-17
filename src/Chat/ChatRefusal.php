<?php

namespace Mibtech\FoundryBundle\Chat;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class ChatRefusal
{
    /**
     * @param array<string, mixed>  $extra
     * @param array<string, string> $headers
     */
    public static function response(int $status, string $reason, string $detail, array $extra = [], array $headers = []): JsonResponse
    {
        return new JsonResponse(
            [
                'type' => '/errors/'.$status,
                'title' => Response::$statusTexts[$status] ?? '',
                'status' => $status,
                'detail' => $detail,
                'reason' => $reason,
                ...$extra,
            ],
            $status,
            ['Content-Type' => 'application/problem+json', ...$headers],
        );
    }
}
