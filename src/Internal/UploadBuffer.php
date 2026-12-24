<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Internal;

use Componenta\Filesystem\Exception\SizeLimitExceededException;
use Componenta\Filesystem\Exception\WriteException;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;
use Psr\Http\Message\StreamInterface;

/** @internal Bounded, replayable parts. Never closes the borrowed stream. */
final class UploadBuffer
{
    /** @return \Generator<int, string> */
    public static function parts(StreamInterface $stream, int $partBytes, int $limit): \Generator
    {
        if ($partBytes < 1 || $limit < 0) throw new \InvalidArgumentException('Invalid upload limits.');
        try {
            yield from StreamReader::readChunks($stream, $partBytes, $limit, StreamReadMode::Consume);
        } catch (StreamSizeLimitException $e) {
            throw new SizeLimitExceededException('Upload exceeds byte limit.', previous: $e);
        } catch (\Throwable $e) {
            throw new WriteException('Unable to read upload input.', previous: $e);
        }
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
}
