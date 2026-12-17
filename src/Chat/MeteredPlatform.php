<?php

namespace Mibtech\FoundryBundle\Chat;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;

final readonly class MeteredPlatform implements PlatformInterface
{
    public function __construct(
        private PlatformInterface $platform,
        private ChatSpend $spend,
        private ChatSettings $settings,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $this->spend->assertAvailable();
        $options['max_tokens'] = min((int) ($options['max_tokens'] ?? $this->settings->maxOutputTokens), $this->settings->maxOutputTokens, $this->spend->remaining());

        $result = $this->platform->invoke($model, $input, $options);
        $result->onConvert($this->meter(...));

        return $result;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    private function meter(ResultInterface $result): ResultInterface
    {
        $this->spend->meter($result);

        return $result;
    }
}
