<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

use Anthropic\Beta\Messages\BetaMessage;
use Doctrine\ORM\Mapping as ORM;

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
        #[ORM\Column(options: ['default' => 0])]
        public int $webSearches = 0,
    ) {
    }

    public static function of(BetaMessage $message): self
    {
        $usage = $message->usage;
        $input = $usage->inputTokens;
        $cached = (int) $usage->cacheReadInputTokens;
        $cacheWritten = (int) $usage->cacheCreationInputTokens;

        return new self($message->model, $input, $usage->outputTokens, $cached, $cacheWritten, $input + $cached + $cacheWritten, (int) $usage->serverToolUse?->webSearchRequests);
    }

    public function addCost(self $other): self
    {
        return new self($this->model ?? $other->model, $this->input + $other->input, $this->output + $other->output, $this->cached + $other->cached, $this->cacheWritten + $other->cacheWritten, $this->context, $this->webSearches + $other->webSearches);
    }

    public function withContext(int $context): self
    {
        return new self($this->model, $this->input, $this->output, $this->cached, $this->cacheWritten, $context, $this->webSearches);
    }

    /** @return array{model: ?string, input: int, output: int, cached: int}|null */
    public function toArray(): ?array
    {
        if (null === $this->model && 0 === $this->input + $this->output + $this->cached + $this->cacheWritten + $this->webSearches) {
            return null;
        }

        return ['model' => $this->model, 'input' => $this->input, 'output' => $this->output, 'cached' => $this->cached];
    }
}
