<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

#[ORM\Embeddable]
final readonly class TokenSpend
{
    public function __construct(
        #[ORM\Column(nullable: true)]
        public ?string $model = null,
        #[ORM\Column(options: ['default' => 0])]
        public int $input = 0,
        #[ORM\Column(options: ['default' => 0])]
        public int $output = 0,
        #[ORM\Column(options: ['default' => 0])]
        public int $cached = 0,
        #[ORM\Column(options: ['default' => 0])]
        public int $cacheWritten = 0,
        #[ORM\Column(options: ['default' => 0])]
        public int $context = 0,
    ) {
    }

    public static function of(TokenUsageInterface $usage, string $requestedModel): self
    {
        $input = (int) $usage->getPromptTokens();
        $cached = (int) $usage->getCacheReadTokens();
        $cacheWritten = (int) $usage->getCacheCreationTokens();

        return new self($usage->getModel() ?? $requestedModel, $input, (int) $usage->getCompletionTokens(), $cached, $cacheWritten, $input + $cached + $cacheWritten);
    }

    public function addCost(self $other): self
    {
        return new self($this->model ?? $other->model, $this->input + $other->input, $this->output + $other->output, $this->cached + $other->cached, $this->cacheWritten + $other->cacheWritten, $this->context);
    }

    public function withContext(int $context): self
    {
        return new self($this->model, $this->input, $this->output, $this->cached, $this->cacheWritten, $context);
    }

    /** @return array{model: ?string, input: int, output: int, cached: int}|null */
    public function toArray(): ?array
    {
        if (null === $this->model && 0 === $this->input + $this->output + $this->cached + $this->cacheWritten) {
            return null;
        }

        return ['model' => $this->model, 'input' => $this->input, 'output' => $this->output, 'cached' => $this->cached];
    }
}
