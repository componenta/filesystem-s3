<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Internal;

use Componenta\Filesystem\Exception\SizeLimitExceededException;
use Componenta\Filesystem\Exception\WriteException;
use Psr\Http\Message\StreamInterface;

/** @internal Bounded, replayable parts. Never closes the borrowed stream. */
final class UploadBuffer
{
    /** @return \Generator<int, string> */
    public static function parts(StreamInterface $stream, int $partBytes, int $limit): \Generator
    {
        if ($partBytes < 1 || $limit < 0) throw new \InvalidArgumentException('Invalid upload limits.');
        try { $readable = $stream->isReadable(); } catch (\Throwable $e) { throw new WriteException('Unable to inspect upload input.', previous: $e); }
        if (!$readable) throw new WriteException('Input stream is not readable.');
        $total = 0;
        $part = '';
        while (!self::eof($stream)) {
            $request = min(65536, $partBytes - strlen($part));
            if ($limit - $total < $request) $request = $limit - $total + 1;
            try { $bytes = $stream->read($request); } catch (\Throwable $e) { throw new WriteException('Unable to read upload input.', previous: $e); }
            $count = strlen($bytes);
            if ($count === 0) {
                if (self::eof($stream)) break;
                throw new WriteException('Upload input made no progress.');
            }
            if ($count > $request) throw new WriteException('Upload input exceeded requested read length.');
            if ($count > $limit - $total) throw new SizeLimitExceededException('Upload exceeds byte limit.');
            $total += $count;
            $part .= $bytes;
            if (strlen($part) === $partBytes) { yield $part; $part = ''; }
        }
        if ($part !== '') yield $part;
    }
    /** @return \Generator<int, string> */
    public static function stringParts(string $content, int $partBytes): \Generator
    {
        if ($partBytes < 1) throw new \InvalidArgumentException('Invalid part size.');
        $size = strlen($content);
        for ($offset = 0; $offset < $size; $offset += $partBytes) {
            yield substr($content, $offset, $partBytes);
        }
    }
    /** @phpstan-impure Stream EOF may change after a read. */
    private static function eof(StreamInterface $stream): bool
    {
        try { return $stream->eof(); } catch (\Throwable $e) { throw new WriteException('Unable to check upload input EOF.', previous: $e); }
    }
}
