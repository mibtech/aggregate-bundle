<?php

namespace Mibtech\FoundryBundle\Chat\Write;

use ApiPlatform\State\SerializerContextBuilderInterface;
use Symfony\Component\HttpFoundation\Request;

/** A dry run's record was never stored, so a created one has no identifier to make its @id from. */
final readonly class DryRunContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
    ) {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);
        if ($normalization && DryRun::isOn($request)) {
            $context['force_iri_generation'] = false;
            $context['iri'] = '';
        }

        return $context;
    }
}
