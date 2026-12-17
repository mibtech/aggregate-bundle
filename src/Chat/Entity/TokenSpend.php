<?php

namespace Mibtech\FoundryBundle\Chat\Entity;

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
    ) {
    }

    public function addCost(self $other): self
    {
        return new self($this->model ?? $other->model, $this->input + $other->input, $this->output + $other->output, $this->cached + $other->cached, $this->cacheWritten + $other->cacheWritten, $this->context);
    }

    public function withContext(int $context): self
    {
        return new self($this->model, $this->input, $this->output, $this->cached, $this->cacheWritten, $context);
    }
}
