<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Internal;

use Componenta\Filesystem\Exception\ReadException;
use Componenta\Filesystem\Exception\ReadCleanupException;
use Componenta\Filesystem\Exception\SizeLimitExceededException;
use Psr\Http\Message\StreamInterface;

/** @internal */
final class ReadBuffer
{
    /**
     * @param callable(): StreamInterface $open
     * @return \Generator<int, string>
     */
    public static function chunks(callable $open, int $chunkBytes, ?int $maxBytes): \Generator
    {
        self::validateLimits($chunkBytes, $maxBytes);
        yield from self::owned($open, static fn (StreamInterface $stream): iterable => self::rawChunks($stream, $chunkBytes, $maxBytes));
    }
    /**
     * @param callable(): StreamInterface $open
     * @return \Generator<int, string>
     */
    public static function readLines(callable $open, int $maxLineBytes, ?int $maxBytes): \Generator
    {
        self::validateLimits($maxLineBytes, $maxBytes);
        // Both the line parser and chunk reader run inside the SAME ownership boundary.
        // If a line limit fails and closing also fails, preserve both errors.
        yield from self::owned($open, static fn (StreamInterface $stream): iterable => self::lines(self::rawChunks($stream, 65536, $maxBytes), $maxLineBytes));
    }
    private static function validateLimits(int $chunkBytes, ?int $maxBytes): void
    {
        if ($chunkBytes < 1 || ($maxBytes !== null && $maxBytes < 0)) throw new \InvalidArgumentException('Invalid read limits.');
    }
    /**
     * @param callable(): StreamInterface $open
     * @param callable(StreamInterface): iterable<int, string> $consume
     * @return \Generator<int, string>
     */
    private static function owned(callable $open, callable $consume): \Generator
    {
        $stream = $open();
        $failure = null;
        try { yield from $consume($stream); }
        catch (\Throwable $e) { $failure = $e; throw $e; }
        finally {
            try { $stream->close(); } catch (\Throwable $e) { throw new ReadCleanupException($e, $failure); }
        }
    }
    /** @phpstan-impure Stream EOF may change after a read. */
    private static function eof(StreamInterface $stream): bool
    {
        return $stream->eof();
    }
    /** @return \Generator<int, string> */
    private static function rawChunks(StreamInterface $stream, int $chunkBytes, ?int $maxBytes): \Generator
    {
        $size = $stream->getSize();
        if ($maxBytes !== null && $size !== null && $size > $maxBytes) throw new SizeLimitExceededException('S3 object exceeds read limit.');
        $total = 0;
        $buffer = '';
        while (!self::eof($stream)) {
            $length = min(65536, $chunkBytes - strlen($buffer));
            if ($maxBytes !== null) {
                $remaining = $maxBytes - $total;
                if ($remaining < $length) $length = $remaining + 1;
            }
            $bytes = $stream->read($length);
            $count = strlen($bytes);
            if ($count === 0 && self::eof($stream)) break;
            if ($count === 0 || $count > $length) throw new ReadException('Invalid response stream progress.');
            if ($maxBytes !== null && $count > $maxBytes - $total) throw new SizeLimitExceededException('S3 object exceeds read limit.');
            $total += $count;
            $buffer .= $bytes;
            if (strlen($buffer) === $chunkBytes) { yield $buffer; $buffer = ''; }
        }
        if ($buffer !== '') yield $buffer;
    }
    /**
     * @param iterable<string> $chunks
     * @return \Generator<int, string>
     */
    public static function lines(iterable $chunks, int $maxLineBytes): \Generator
    {
        if ($maxLineBytes < 1) throw new \InvalidArgumentException('Invalid line limit.');
        $line = '';
        foreach ($chunks as $chunk) {
            $offset = 0;
            $size = strlen($chunk);
            while ($offset < $size) {
                $end = strpos($chunk, "\n", $offset);
                $length = $end === false ? $size - $offset : $end - $offset + 1;
                if ($length > $maxLineBytes - strlen($line)) throw new SizeLimitExceededException('Line exceeds read limit.');
                $line .= substr($chunk, $offset, $length);
                $offset += $length;
                if ($end !== false) { yield $line; $line = ''; }
            }
        }
        if ($line !== '') yield $line;
    }
}
