<?php
declare(strict_types=1);

namespace Componenta\Filesystem\S3;

use Componenta\Filesystem\StoragePath;

final readonly class S3Config
{
    public StoragePath $prefix;

    public function __construct(
        public string $bucket,
        StoragePath|string $prefix = '',
        public int $partBytes = 8 * 1024 * 1024,
        public int $maxUploadBytes = 512 * 1024 * 1024,
        public int $pageSize = 1000,
        public S3ListingEncoding $listingEncoding = S3ListingEncoding::PercentEncoded,
    ) {
        if (PHP_INT_SIZE !== 8 || preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket) !== 1
            || str_contains($bucket, '..') || preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,3}){3}$/D', $bucket) === 1) {
            throw new \InvalidArgumentException('A 64-bit platform and a general-purpose bucket name are required.');
        }
        foreach (['xn--', 'sthree-', 'amzn-s3-demo-'] as $reservedPrefix) {
            if (str_starts_with($bucket, $reservedPrefix)) throw new \InvalidArgumentException('Reserved S3 bucket prefix.');
        }
        foreach (['-s3alias', '--ol-s3', '.mrap', '--x-s3', '--table-s3'] as $suffix) {
            if (str_ends_with($bucket, $suffix)) throw new \InvalidArgumentException('Access points and specialized buckets are unsupported.');
        }
        $this->prefix = $prefix instanceof StoragePath ? $prefix : new StoragePath($prefix);
        if (strlen($this->prefix->value) > 1022) throw new \InvalidArgumentException('Prefix leaves no room for an object key.');
        if ($partBytes < 5 * 1024 * 1024 || $partBytes > 64 * 1024 * 1024 || $maxUploadBytes < 0 || $maxUploadBytes > min(5 * 1024 ** 4, $partBytes * 10000)) {
            throw new \InvalidArgumentException('Invalid multipart size or upload limit.');
        }
        if ($pageSize < 1 || $pageSize > 1000) throw new \InvalidArgumentException('Invalid S3 page size.');
    }
}
