<?php

namespace Mibtech\FoundryBundle\Sensitivity\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use Mibtech\FoundryBundle\Sensitivity\DirectCaller;
use Symfony\Component\HttpFoundation\Request;

final readonly class CallerContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
        private DirectCaller $directCaller,
    ) {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);
        if ($normalization && $this->directCaller->isDirect()) {
            $context[SensitivityNormalizer::DIRECT_CALLER] = true;
        }

        return $context;
    }
}
