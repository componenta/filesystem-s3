<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3\Internal;

use Componenta\Filesystem\StoragePath;
use Componenta\Filesystem\Exception\InvalidPathException;
use Componenta\Filesystem\Exception\InvalidOperationException;

/** @internal */
final readonly class KeyMapper
{
    private string $base;
    public function __construct(StoragePath $prefix)
    {
        $this->base = $prefix->isRoot ? '' : $prefix->value . '/';
    }
    public function file(StoragePath $path): string
    {
        if ($path->isRoot) throw new InvalidPathException('Root cannot be a file.');
        $key = $this->base . $path->value;
        if (strlen($key) > 1024) throw new InvalidPathException('S3 key exceeds 1024 bytes.');
        return $key;
    }
    public function directory(StoragePath $path): string
    {
        if ($path->isRoot) return $this->base;
        $key = $this->file($path) . '/';
        if (strlen($key) > 1024) throw new InvalidPathException('S3 directory prefix exceeds 1024 bytes.');
        return $key;
    }
    public function canBeDirectory(StoragePath $path): bool
    {
        return $path->isRoot || strlen($this->base . $path->value) < 1024;
    }
    /** Validate a single descendant seen by a non-delimited existence probe. */
    public function validateDescendant(StoragePath $parent, string $key, int $size): void
    {
        $prefix = $this->directory($parent);
        if (!str_starts_with($key, $prefix) || $key === $prefix) throw new InvalidPathException('S3 returned an invalid descendant.');
        $directory = str_ends_with($key, '/');
        $name = substr($key, strlen($prefix), $directory ? -1 : null);
        $path = new StoragePath(($parent->isRoot ? '' : $parent->value . '/') . $name);
        if (!$parent->isAncestorOf($path) || $key !== ($directory ? $this->directory($path) : $this->file($path))) throw new InvalidPathException('Noncanonical S3 descendant.');
        if ($directory && $size !== 0) throw new InvalidOperationException('A slash-suffixed object contains data.');
    }
    public function child(StoragePath $parent, string $key, bool $directory): StoragePath
    {
        $prefix = $this->directory($parent);
        if (!str_starts_with($key, $prefix) || ($directory && !str_ends_with($key, '/'))) {
            throw new InvalidPathException('S3 returned a key outside the requested directory.');
        }
        $name = substr($key, strlen($prefix), $directory ? -1 : null);
        $path = $parent->join($name);
        $expected = $directory ? $this->directory($path) : $this->file($path);
        if ($key !== $expected) throw new InvalidPathException('Noncanonical S3 key.');
        return $path;
    }
}
