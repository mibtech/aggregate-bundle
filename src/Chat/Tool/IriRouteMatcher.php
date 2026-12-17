<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RouterInterface;

/** The route an @id reads through, matched under a GET context without changing the shared one. */
final readonly class IriRouteMatcher
{
    public function __construct(
        private RouterInterface $router,
    ) {
    }

    /** @return array<string, mixed> the route's parameters, or none when no route reads it */
    public function match(string $iri): array
    {
        $path = parse_url($iri, \PHP_URL_PATH);
        if (!\is_string($path) || '' === $path) {
            return [];
        }
        $context = clone $this->router->getContext();
        $context->setMethod('GET');

        try {
            return new UrlMatcher($this->router->getRouteCollection(), $context)->match($path);
        } catch (RoutingException) {
            return [];
        }
    }
}
