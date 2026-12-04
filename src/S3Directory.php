<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3;

use Componenta\Filesystem\{CreatableDirectoryInterface, DeletableDirectoryInterface, DirectoryIterator, DirectoryIteratorInterface, StoragePath, WritableDirectoryInterface};

final class S3Directory implements WritableDirectoryInterface, CreatableDirectoryInterface, DeletableDirectoryInterface
{
    public string $name { get => $this->path->basename; }
    public ?self $parent { get => $this->path->parent === null ? null : $this->filesystem->directory($this->path->parent); }
    /** @internal Obtain handles from S3Filesystem. */
    public function __construct(private readonly S3Filesystem $filesystem, public readonly StoragePath $path)
    {
        // Validate the narrower S3 key limit without I/O.
        $filesystem->objectKey($path, true);
    }
    public function exists(): bool { return $this->filesystem->kind($this->path) === 'directory'; }
    public function file(string $name): S3File { return $this->filesystem->file($this->path->join($name)); }
    public function directory(string $name): self { return $this->filesystem->directory($this->path->join($name)); }
    public function getIterator(): DirectoryIteratorInterface { return new DirectoryIterator($this->filesystem, $this->path); }
    public function create(bool $recursive = false): void
    {
        $this->filesystem->createDirectory($this->path, $recursive);
    }
    public function delete(): void
    {
        $this->filesystem->deleteDirectory($this->path);
    }
}
