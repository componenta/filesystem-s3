<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Exception;

use Componenta\Filesystem\Exception\FilesystemExceptionInterface;

/** A rejected write and an additional failure releasing its owned HTTP response. */
final class WriteResponseCleanupException extends \RuntimeException implements FilesystemExceptionInterface
{
    public function __construct(
        public readonly string $operation,
        public readonly \Throwable $operationFailure,
        \Throwable $cleanupFailure,
    ) {
        parent::__construct('Unable to close rejected S3 write response: ' . $operation, previous: $cleanupFailure);
    }
}
