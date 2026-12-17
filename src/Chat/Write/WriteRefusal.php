<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Mibtech\FoundryBundle\Chat\Tool\SubRequestReader;
use Symfony\Component\HttpFoundation\Response;

/** Why the route refused a write, the same at propose and at apply, in the resource's own words when it gave any. */
final readonly class WriteRefusal
{
    public const string VALIDATION = 'validation';
    public const string DENIED = 'denied';
    public const string NOT_FOUND = 'not_found';
    public const string CONFLICT = 'conflict';
    public const string REFUSED = 'refused_by_resource';
    public const string FAILED = 'failed';

    private function __construct(
        public string $reason,
        public ?string $detail,
    ) {
    }

    public static function of(Response $response, SubRequestReader $reader): self
    {
        $status = $response->getStatusCode();
        $violations = $reader->violations($response);
        if (null !== $violations) {
            return new self(self::VALIDATION, implode("\n", array_map(
                static fn (array $v): string => '' === $v['propertyPath'] ? $v['message'] : $v['propertyPath'].': '.$v['message'],
                $violations,
            )));
        }
        $detail = $status < 500 ? $reader->refusal($response) : null;

        return match (true) {
            Response::HTTP_FORBIDDEN === $status, Response::HTTP_UNAUTHORIZED === $status => new self(self::DENIED, null),
            Response::HTTP_NOT_FOUND === $status => new self(self::NOT_FOUND, null),
            null !== $detail => new self(Response::HTTP_CONFLICT === $status ? self::CONFLICT : self::REFUSED, $detail),
            default => new self(self::FAILED, null),
        };
    }
}
