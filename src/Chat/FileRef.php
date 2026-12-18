<?php

namespace Mibtech\FoundryBundle\Chat;

final readonly class FileRef
{
    public function __construct(
        public string $id,
        public ?string $anthropicFileId,
        public string $mediaType,
        public string $filename,
    ) {
    }

    public function sentAs(string $anthropicFileId): self
    {
        return new self($this->id, $anthropicFileId, $this->mediaType, $this->filename);
    }
}
