<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

final class MultipartCleanupException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly \Throwable $uploadFailure,
        \Throwable $cleanupFailure,
        public readonly string $bucket,
        public readonly string $objectKey,
        public readonly string $uploadId,
    )
    {
        parent::__construct('Multipart upload failed and abort or its response cleanup failed.', previous: $cleanupFailure);
    }
}
