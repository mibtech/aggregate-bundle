<?php

namespace Mibtech\FoundryBundle\Chat\Tool;

use Doctrine\ORM\EntityManagerInterface;
use Mibtech\FoundryBundle\Chat\Write\DryRun;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads a REST path as an internal sub-request, so a tool travels the resource's real route: its
 * security, field security, Doctrine extensions, the sensitive-field treatments, declared filters,
 * pagination and @id links are inherited rather than reassembled. The firewall leaves a sub-request
 * alone, so it runs as the token already set.
 *
 * Do not replace this with a direct state-provider call: entering the chain below the parameter
 * provider leaves the query parameters unbound, so declared filters are silently ignored while
 * pagination still works, a full result set that looks filtered.
 */
final readonly class SubRequestReader
{
    private const array FORWARDED_HEADERS = ['Accept-Language'];

    /** The statuses whose problem document is written for the caller: a refused input, a conflict, a read stopped for being too slow. */
    private const array EXPLAINED_STATUSES = [Response::HTTP_BAD_REQUEST, Response::HTTP_CONFLICT, Response::HTTP_UNPROCESSABLE_ENTITY, Response::HTTP_GATEWAY_TIMEOUT];

    /**
     * @param HttpKernelInterface $httpKernel the `http_kernel` service, never the Kernel: Kernel::handle()
     *                                        resets the services, the token included, at its first call
     *                                        after another one returned, so a second tool call in a
     *                                        worker would run as no one
     */
    public function __construct(
        private HttpKernelInterface $httpKernel,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
        private EntityManagerInterface $em,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function get(string $path, array $params = []): Response
    {
        return $this->handle(Request::create([] === $params ? $path : $path.'?'.http_build_query($params)));
    }

    /**
     * The write travels the operation's own route. A dry run stops before the operation's processor,
     * and whatever else it wrote is rolled back: the route populated managed entities in place,
     * accepted or refused, and a later flush would write them.
     *
     * @param array<string, mixed> $body
     */
    public function write(string $method, string $path, array $body, bool $dryRun = false): Response
    {
        $subRequest = Request::create($path, $method, content: json_encode([] === $body ? new \stdClass() : $body, \JSON_THROW_ON_ERROR));
        $subRequest->headers->set('Content-Type', 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json');
        if (!$dryRun) {
            return $this->handle($subRequest);
        }

        $subRequest->attributes->set(DryRun::ATTRIBUTE, true);
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            return $this->handle($subRequest);
        } finally {
            $connection->rollBack();
            $this->em->clear();
        }
    }

    /** @return list<array{propertyPath: string, message: string}>|null the 422 violations, as the API words them */
    public function violations(Response $response): ?array
    {
        $violations = Response::HTTP_UNPROCESSABLE_ENTITY === $response->getStatusCode() ? ($this->body($response)['violations'] ?? null) : null;
        if (!\is_array($violations)) {
            return null;
        }

        return array_values(array_map(
            static fn (array $violation): array => ['propertyPath' => (string) ($violation['propertyPath'] ?? ''), 'message' => (string) ($violation['message'] ?? '')],
            array_filter($violations, \is_array(...)),
        ));
    }

    private function handle(Request $subRequest): Response
    {
        $subRequest->headers->set('Accept', 'application/ld+json');

        $current = $this->requestStack->getCurrentRequest();
        foreach (self::FORWARDED_HEADERS as $header) {
            if ($current?->headers->has($header)) {
                $subRequest->headers->set($header, (string) $current->headers->get($header));
            }
        }

        // Caught, so an endpoint's refusal arrives as its own problem document rather than an
        // exception the tool can only report as an internal error.
        return $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST, true);
    }

    /** @return array<string, mixed> the answer's JSON object, or an empty one */
    public function body(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true);

        return \is_array($body) ? $body : [];
    }

    /**
     * The problem document's own message, when the resource refused the request in terms the
     * caller can act on, and only then. A 404 keeps the tool's own wording, which says what the
     * terse upstream one cannot: not found, or outside your access. A message the bundle wrote as
     * a key of its `errors` domain is read in the caller's language.
     */
    public function refusal(Response $response): ?string
    {
        if (!\in_array($response->getStatusCode(), self::EXPLAINED_STATUSES, true)) {
            return null;
        }

        $body = $this->body($response);
        foreach (['detail', 'description'] as $key) {
            $message = $body[$key] ?? null;
            if (\is_string($message) && '' !== $message) {
                return $this->translator->trans($message, [], 'errors', $this->requestStack->getCurrentRequest()?->getLocale());
            }
        }

        return null;
    }
}
