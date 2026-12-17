<?php

namespace Mibtech\FoundryBundle\Tests\Fixtures\Chat;

use Psr\Http\Message\StreamInterface;

final class ScriptedBody implements StreamInterface
{
    private string $buffer = '';

    private bool $closed = false;

    /** @param \Generator<string> $chunks */
    public function __construct(private readonly \Generator $chunks)
    {
    }

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return $this->closed || ('' === $this->buffer && !$this->chunks->valid());
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        throw new \RuntimeException('A scripted body cannot seek.');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('A scripted body cannot rewind.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('A scripted body cannot be written.');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ('' === $this->buffer && $this->chunks->valid()) {
            $this->buffer = $this->chunks->current();
            $this->chunks->next();
        }
        $read = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, \strlen($read));

        return $read;
    }

    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(8192);
        }

        return $contents;
    }

    public function getMetadata(?string $key = null): mixed
    {
        return null === $key ? [] : null;
    }
}
