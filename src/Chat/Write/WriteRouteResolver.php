<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use Mibtech\FoundryBundle\Chat\Tool\IriRouteMatcher;

/**
 * The route a write travels, from the operation, the target's @id and the payload: path fields
 * (a step's position) leave the body for the path. Propose and apply resolve through the same code,
 * so an apply replays exactly the route its proposal previewed.
 */
final readonly class WriteRouteResolver
{
    public function __construct(
        private IriRouteMatcher $routes,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return WriteRoute|string the route, or why the target does not fit the operation
     */
    public function resolve(WriteOperation $write, ?string $target, array $payload): WriteRoute|string
    {
        $body = array_diff_key($payload, array_flip($write->pathFields));
        $replacements = [];
        foreach ($write->pathFields as $field) {
            $value = $payload[$field] ?? null;
            if (!\is_scalar($value) || '' === (string) $value) {
                return \sprintf("'%s' needs '%s' in the payload.", $write->name, $field);
            }
            $replacements['{'.$field.'}'] = rawurlencode((string) $value);
        }

        if (WriteOperation::CREATE === $write->kind || !str_contains($write->uriTemplate, '{id}')) {
            return new WriteRoute($write->http->getMethod(), strtr($write->uriTemplate, $replacements), $body, null);
        }

        $match = null === $target ? [] : $this->routes->match($target);
        if (($match['_api_resource_class'] ?? null) !== $write->class || !isset($match['id']) || !\is_scalar($match['id'])) {
            return \sprintf("'%s' needs a target: the @id of a %s record, as query_collection or get_item serves it.", $write->name, $write->resource);
        }
        $replacements['{id}'] = rawurlencode((string) $match['id']);

        return new WriteRoute($write->http->getMethod(), strtr($write->uriTemplate, $replacements), $body, (string) parse_url((string) $target, \PHP_URL_PATH));
    }
}
