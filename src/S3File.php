<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3;

use Componenta\Filesystem\{DeletableFileInterface, FileIterator, FileIteratorInterface, FileMetadata, FileMetadataProviderInterface, FileReadSourceInterface, RangeReadableFileInterface, StoragePath, WritableFileInterface};
use Componenta\Filesystem\Exception\{EntryTypeMismatchException, ReadCleanupException, ReadException, SizeLimitExceededException};
use Componenta\Filesystem\S3\Internal\{Backend, ReadBuffer};
use Psr\Http\Message\StreamInterface;
use Aws\Exception\AwsException;

final class S3File implements WritableFileInterface, DeletableFileInterface, FileMetadataProviderInterface, RangeReadableFileInterface, FileReadSourceInterface
{
    public string $name { get => $this->path->basename; }
    public ?string $extension { get => $this->path->extension; }
    public S3Directory $parent { get => $this->filesystem->directory($this->path->parent ?? throw new \LogicException('File has no parent.')); }
    private readonly Backend $backend;
    private readonly string $key;
    /** @internal Obtain handles from S3Filesystem. */
    public function __construct(private readonly S3Filesystem $filesystem, public readonly StoragePath $path)
    {
        $this->backend = $filesystem->backend();
        $this->key = $filesystem->objectKey($path, false);
    }
    public function exists(): bool { return $this->filesystem->kind($this->path) === 'file'; }
    public function getIterator(): FileIteratorInterface { return new FileIterator($this); }
    public function readStream(): StreamInterface
    {
        $this->filesystem->requireFile($this->path);
        [$stream, $range] = $this->backend->get($this->key);
        if ($range !== null) {
            $failure = new ReadException('Unexpected partial response to full GET.');
            try { $stream->close(); } catch (\Throwable $e) { throw new ReadCleanupException($e, $failure); }
            throw $failure;
        }
        return $stream;
    }
    public function read(?int $maxBytes = null): string
    {
        $result = '';
        foreach ($this->readChunks(65536, $maxBytes) as $chunk) $result .= $chunk;
        return $result;
    }
    public function readChunks(int $chunkSize, ?int $maxBytes): iterable
    {
        yield from ReadBuffer::chunks($this->readStream(...), $chunkSize, $maxBytes);
    }
    public function readLines(int $maxLineBytes, ?int $maxBytes): iterable
    {
        yield from ReadBuffer::readLines($this->readStream(...), $maxLineBytes, $maxBytes);
    }
    public function readRange(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0) throw new \InvalidArgumentException('Negative range.');
        $head = $this->filesystem->requireFile($this->path);
        // A definitive HEAD observation is sufficient for an empty range. Avoid GET/416.
        if ($length === 0 || $offset >= $head['ContentLength']) return '';
        $end = $length - 1 > PHP_INT_MAX - $offset ? PHP_INT_MAX : $offset + ($length - 1);
        try { [$stream, $range] = $this->backend->get($this->key, 'bytes=' . $offset . '-' . $end); }
        catch (ReadException $e) {
            $cause = $e->getPrevious();
            if ($cause instanceof AwsException && $cause->getStatusCode() === 416 && $cause->getAwsErrorCode() === 'InvalidRange') {
                // Confirm EOF, rather than mapping a rejected valid range to empty data.
                $head = $this->filesystem->requireFile($this->path);
                if ($offset >= $head['ContentLength']) return '';
            }
            throw $e;
        }
        $failure = null;
        try {
            if ($range === null || preg_match('/^bytes (0|[1-9][0-9]*)-(0|[1-9][0-9]*)\/([1-9][0-9]*)$/D', $range, $m) !== 1) throw new ReadException('Missing or malformed Content-Range.');
            // Validate decimal bounds before integer conversion (avoid saturating casts).
            foreach ([$m[1], $m[2], $m[3]] as $number) {
                if (strlen($number) > strlen((string) PHP_INT_MAX) || (strlen($number) === strlen((string) PHP_INT_MAX) && strcmp($number, (string) PHP_INT_MAX) > 0)) throw new ReadException('Content-Range exceeds integer bounds.');
            }
            [$start, $last, $total] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($start !== $offset || $last !== min($end, $total - 1) || $last < $start || $stream->getSize() !== $last - $start + 1) throw new ReadException('Unexpected S3 byte range.');
            return $stream->getContents();
        } catch (\Throwable $e) { $failure = $e; throw $e; }
        finally { try { $stream->close(); } catch (\Throwable $e) { throw new ReadCleanupException($e, $failure); } }
    }
    public function metadata(): FileMetadata
    {
        $head = $this->filesystem->requireFile($this->path);
        $size = $head['ContentLength'];
        $modified = $head['LastModified'];
        if (!is_int($size) || $size < 0 || ($modified !== null && !$modified instanceof \DateTimeInterface)) throw new ReadException('Invalid S3 file metadata.');
        return new FileMetadata($size, modifiedAt: $modified === null ? null : \DateTimeImmutable::createFromInterface($modified));
    }
    public function write(string $content): void
    {
        if (strlen($content) > $this->backend->config->maxUploadBytes) throw new SizeLimitExceededException('Upload exceeds byte limit.');
        $this->assertWritablePath();
        $this->backend->uploadString($this->key, $content);
    }
    public function writeStream(StreamInterface $stream, ?int $maxBytes = null): void
    {
        if ($maxBytes !== null && $maxBytes < 0) throw new \InvalidArgumentException('Negative upload limit.');
        $this->assertWritablePath();
        $this->backend->upload($this->key, $stream, $maxBytes);
    }
    private function assertWritablePath(): void
    {
        $this->filesystem->assertParentExists($this->path);
        if ($this->filesystem->hasPrefix($this->path)) throw new EntryTypeMismatchException('Cannot write a directory as a file.');
    }
    public function delete(): void
    {
        $kind = $this->filesystem->kind($this->path);
        if ($kind === null) return;
        if ($kind !== 'file') throw new EntryTypeMismatchException('Cannot delete a directory as a file.');
        $this->backend->write('DeleteObject', ['Key' => $this->key]);
    }
    /** Signed read URL for the current address, not a version or an access check. */
    public function presignedReadUrl(\DateTimeImmutable $expires): string
    {
        return $this->backend->signGet($this->key, $expires);
    }
}
