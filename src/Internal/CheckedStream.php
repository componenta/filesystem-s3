<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Internal;

use Componenta\Filesystem\Exception\ReadException;
use Psr\Http\Message\StreamInterface;

/** @internal A forward-only stream with strict framing and optional incremental CRC32. */
final class CheckedStream implements StreamInterface
{
    private int $position = 0;
    private bool $closed = false;
    private bool $verifiedEnd = false;
    private ?ReadException $failure = null;
    private readonly ?\HashContext $checksum;
    public function __construct(
        private readonly StreamInterface $body,
        private readonly int $size,
        private readonly ?string $expectedCrc32 = null,
    ) {
        if ($size < 0) throw new \InvalidArgumentException('Negative content length.');
        $this->checksum = $expectedCrc32 === null ? null : hash_init('crc32b');
    }
    // A copy would share the underlying stream and hash context while having
    // independent position/EOF state. An active stream is an ownership handle.
    private function __clone() {}
    public function __serialize(): array { throw new \LogicException('A live S3 response stream cannot be serialized.'); }
    /** @param array<mixed> $data */
    public function __unserialize(array $data): void { throw new \LogicException('A live S3 response stream cannot be unserialized.'); }
    public function __toString(): string
    {
        try { return $this->getContents(); } catch (\Throwable) { return ''; }
    }
    public function close(): void
    {
        if ($this->closed) return;
        // A failing close may already have released the underlying resource.
        // Never allow reads or an implicit second close after that ambiguous outcome.
        $this->closed = true;
        $this->body->close();
    }
    public function detach(): mixed
    {
        if ($this->closed) return null;
        // Detach likewise terminates wrapper ownership, even if the underlying
        // implementation throws after partially transferring the resource.
        $this->closed = true;
        return $this->body->detach();
    }
    public function getSize(): ?int { return $this->closed ? null : $this->size; }
    public function tell(): int { $this->requireOpen(); return $this->position; }
    public function eof(): bool
    {
        $this->requireOpen();
        if ($this->position === $this->size) {
            $this->verifyEnd();
            return true;
        }
        try { $eof = $this->body->eof(); } catch (\Throwable $e) { $this->fail('Unable to check S3 response EOF.', $e); }
        if ($eof) $this->fail('S3 response ended before Content-Length.');
        return false;
    }
    public function isSeekable(): bool { return false; }
    public function seek(int $offset, int $whence = SEEK_SET): void { throw new ReadException('S3 response is forward-only.'); }
    public function rewind(): void { $this->seek(0); }
    public function isWritable(): bool { return false; }
    public function write(string $string): int { throw new ReadException('S3 response is read-only.'); }
    public function isReadable(): bool { return !$this->closed && $this->failure === null && $this->body->isReadable(); }
    public function read(int $length): string
    {
        $this->requireOpen();
        if ($length < 0) throw new \InvalidArgumentException('Negative read length.');
        if ($length === 0) return '';
        $length = min($length, $this->size - $this->position);
        if ($length === 0) {
            if ($this->position === $this->size) $this->verifyEnd();
            return '';
        }
        try { $bytes = $this->body->read($length); } catch (\Throwable $e) { $this->fail('Unable to read S3 response.', $e); }
        if ($bytes === '' || strlen($bytes) > $length) $this->fail('S3 response made no progress or exceeded the requested length.');
        $this->position += strlen($bytes);
        if ($this->checksum !== null) hash_update($this->checksum, $bytes);
        // Validate before returning the final chunk, not on a later optional read.
        if ($this->position === $this->size) $this->verifyEnd();
        return $bytes;
    }
    public function getContents(): string
    {
        $result = '';
        while (!$this->eof()) $result .= $this->read(65536);
        return $result;
    }
    public function getMetadata(?string $key = null): mixed
    {
        return $this->closed ? ($key === null ? [] : null) : $this->body->getMetadata($key);
    }
    private function verifyEnd(): void
    {
        if ($this->verifiedEnd) return;
        // A PHP stream may need one final bounded read before EOF becomes true.
        // Reject excess data (including nonseekable bodies) rather than truncate it.
        try {
            $ended = $this->body->eof();
            if (!$ended) {
                $extra = $this->body->read(1);
                $ended = $extra === '' && $this->body->eof();
            }
        } catch (\Throwable $e) {
            $this->fail('Unable to verify S3 response end.', $e);
        }
        if (!$ended) $this->fail('S3 response exceeds Content-Length or did not terminate.');
        if ($this->checksum !== null && !hash_equals($this->expectedCrc32 ?? '', base64_encode(hash_final($this->checksum, true)))) {
            $this->fail('S3 response CRC32 does not match the advertised full-object checksum.');
        }
        $this->verifiedEnd = true;
    }
    private function fail(string $message, ?\Throwable $previous = null): never
    {
        throw $this->failure = new ReadException($message, previous: $previous);
    }
    private function requireOpen(): void
    {
        if ($this->closed) throw new ReadException('S3 response stream is closed.');
        if ($this->failure !== null) throw $this->failure;
    }
}
