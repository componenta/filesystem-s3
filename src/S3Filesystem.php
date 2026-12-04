<?php
declare(strict_types=1);
namespace Componenta\Filesystem\S3;

use Aws\ResultInterface;
use Aws\S3\S3ClientInterface;
use Aws\S3\S3Client;
use Componenta\Filesystem\{DirectoryEntrySourceInterface, StoragePath, WritableFilesystemInterface};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, EntryNotFoundException, EntryTypeMismatchException, InvalidOperationException, ReadException};
use Componenta\Filesystem\S3\Internal\{Backend, KeyMapper};

/** A dedicated S3 namespace. Structural mutations require caller synchronization. */
final class S3Filesystem implements WritableFilesystemInterface, DirectoryEntrySourceInterface
{
    public S3Directory $root { get => $this->directory(); }
    private readonly Backend $backend;
    private readonly KeyMapper $keys;
    public function __construct(S3ClientInterface $client, public readonly S3Config $config)
    {
        // The SDK may otherwise consume or hash a nonseekable GET body before
        // it reaches our streaming verifier. Do not silently accept that mode.
        if ($client->getConfig('response_checksum_validation') !== 'when_required') {
            throw new \InvalidArgumentException('Streaming requires response_checksum_validation=when_required.');
        }
        $this->backend = new Backend($client, $config);
        $this->keys = new KeyMapper($config->prefix);
    }
    /**
     * Build a dedicated SDK client without eager response-checksum hashing.
     * @param array<string, mixed> $options AWS SDK client options (trusted configuration)
     */
    public static function fromOptions(S3Config $config, array $options): self
    {
        if (array_key_exists('response_checksum_validation', $options)
            && $options['response_checksum_validation'] !== 'when_required') {
            throw new \InvalidArgumentException('Streaming requires response_checksum_validation=when_required.');
        }
        return new self(new S3Client(['response_checksum_validation' => 'when_required'] + $options + ['retries' => 0]), $config);
    }
    public function file(StoragePath|string $path): S3File
    {
        $path = $path instanceof StoragePath ? $path : new StoragePath($path);
        return new S3File($this, $path);
    }
    public function directory(StoragePath|string $path = ''): S3Directory
    {
        $path = $path instanceof StoragePath ? $path : new StoragePath($path);
        return new S3Directory($this, $path);
    }
    /** @internal */
    public function backend(): Backend { return $this->backend; }
    /** @internal */
    public function objectKey(StoragePath $path, bool $directory): string
    {
        return $directory ? $this->keys->directory($path) : $this->keys->file($path);
    }
    /** @internal Validate ancestors, excluding the target and the logical root. */
    public function assertAncestors(StoragePath $path): bool
    {
        // Return whether the immediate parent has a validated explicit marker.
        $parentHasMarker = false;
        $immediate = $path->parent;
        for ($parent = $immediate; $parent !== null && !$parent->isRoot; $parent = $parent->parent) {
            if ($this->backend->head($this->keys->file($parent)) !== null) throw new EntryTypeMismatchException('A parent path is occupied by a file.');
            $marker = $this->backend->head($this->keys->directory($parent));
            if ($marker !== null) {
                self::validateMarker($marker['ContentLength']);
                if ($parent === $immediate) $parentHasMarker = true;
            }
        }
        return $parentHasMarker;
    }
    /** @internal */
    public function assertParentExists(StoragePath $path): void
    {
        $parentHasMarker = $this->assertAncestors($path);
        $parent = $path->parent;
        if (!$parentHasMarker && $parent !== null && !$parent->isRoot && !$this->hasPrefix($parent)) throw new EntryNotFoundException('Parent directory does not exist.');
    }
    /** @internal Logical root always exists; other directories are prefix-backed. */
    public function hasPrefix(StoragePath $path): bool
    {
        if ($path->isRoot) return true;
        if (!$this->keys->canBeDirectory($path)) return false;
        $prefix = $this->keys->directory($path);
        foreach ($this->backend->pages($prefix, false, 1) as $page) {
            foreach ($page['objects'] as $item) {
                $key = $item['key'];
                if ($key === $prefix) self::validateMarker($item['size']);
                else $this->keys->validateDescendant($path, $key, $item['size']);
                return true;
            }
        }
        return false;
    }
    /** @internal @return 'file'|'directory'|null */
    public function kind(StoragePath $path): ?string
    {
        return $this->inspect($path)['kind'];
    }
    /** @return array{kind: 'file'|'directory'|null, head: ?ResultInterface} */
    private function inspect(StoragePath $path): array
    {
        if ($path->isRoot) return ['kind' => 'directory', 'head' => null];
        $this->assertAncestors($path);
        return $this->inspectCurrent($path);
    }
    /** @return array{kind: 'file'|'directory'|null, head: ?ResultInterface} */
    private function inspectCurrent(StoragePath $path): array
    {
        $head = $this->backend->head($this->keys->file($path));
        $directory = $this->hasPrefix($path);
        if ($head !== null && $directory) throw new EntryTypeMismatchException('S3 namespace contains both a file and directory at one path.');
        return ['kind' => $head !== null ? 'file' : ($directory ? 'directory' : null), 'head' => $head];
    }
    /** @internal Caller serializes structural mutations, including ancestors. */
    public function createDirectory(StoragePath $path, bool $recursive): void
    {
        if ($path->isRoot) return;
        // Validate the final directory key before doing any mutation, including
        // for callers of this internal method that did not construct a handle.
        $this->keys->directory($path);
        if (!$recursive) {
            $this->assertParentExists($path);
            $this->createChildDirectory($path);
            return;
        }
        // Each parent is inspected and materialized before its child. A fresh
        // ancestor walk at every depth would repeat O(depth²) remote requests.
        $current = new StoragePath();
        foreach (explode('/', $path->value) as $segment) {
            $current = $current->join($segment);
            $this->createChildDirectory($current);
        }
    }
    private function createChildDirectory(StoragePath $path): void
    {
        $kind = $this->inspectCurrent($path)['kind'];
        if ($kind === 'file') throw new EntryTypeMismatchException('Path is occupied by a file.');
        $key = $this->keys->directory($path);
        if ($kind === 'directory') {
            $marker = $this->backend->head($key);
            if ($marker !== null) {
                self::validateMarker($marker['ContentLength']);
                return;
            }
        }
        // An implicit directory must gain a marker to persist after its last
        // child is deleted. This is safe only under namespace serialization.
        $this->backend->put($key, '');
    }
    /** @internal Return the already checked HEAD result without another round trip. */
    public function requireFile(StoragePath $path): ResultInterface
    {
        $entry = $this->inspect($path);
        if ($entry['kind'] === null) throw new EntryNotFoundException('File does not exist.');
        if ($entry['head'] === null) throw new EntryTypeMismatchException('Path is occupied by a directory.');
        return $entry['head'];
    }
    /** @internal */
    public function requireDirectory(StoragePath $path): void
    {
        $kind = $this->kind($path);
        if ($kind === null) throw new EntryNotFoundException('Directory does not exist.');
        if ($kind !== 'directory') throw new EntryTypeMismatchException('Path is occupied by a file.');
    }
    /** @return iterable<S3File|S3Directory> */
    public function entries(StoragePath $path): iterable
    {
        $this->requireDirectory($path);
        yield from $this->listChildren($path);
    }
    /** @internal Caller serializes structural mutations, including ancestors. */
    public function deleteDirectory(StoragePath $path): void
    {
        if ($path->isRoot) throw new InvalidOperationException('Logical root cannot be deleted.');
        $kind = $this->kind($path);
        if ($kind === null) return;
        if ($kind !== 'directory') throw new EntryTypeMismatchException('Path is occupied by a file.');
        // Already checked the directory and its ancestors. Reusing the result
        // is valid under the same structural-mutation synchronization contract.
        foreach ($this->listChildren($path) as $_) throw new DirectoryNotEmptyException('Directory contains entries.');
        $this->backend->write('DeleteObject', ['Key' => $this->keys->directory($path)]);
    }
    /** @return iterable<S3File|S3Directory> */
    private function listChildren(StoragePath $path): iterable
    {
        $prefix = $this->keys->directory($path);
        foreach ($this->backend->pages($prefix) as $page) {
            // LIST with a delimiter represents both direct objects and grouped
            // prefixes in one byte-ordered sequence. Within the page's covered
            // interval, the absence of the opposite kind is already observed.
            // Outside it, keep the independent probe (including page boundaries).
            $objects = array_fill_keys(array_column($page['objects'], 'key'), true);
            $directories = array_fill_keys($page['prefixes'], true);
            foreach ($page['objects'] as $item) {
                $key = $item['key'];
                if ($key === $prefix) { self::validateMarker($item['size']); continue; }
                $child = $this->keys->child($path, $key, false);
                if ($this->keys->canBeDirectory($child)) {
                    $opposite = $this->keys->directory($child);
                    if (isset($directories[$opposite])
                        || (!self::pageCovers($opposite, $page['after'], $page['through'], $page['truncated']) && $this->hasPrefix($child))) {
                        throw new EntryTypeMismatchException('S3 file collides with a directory.');
                    }
                }
                yield $this->file($child);
            }
            foreach ($page['prefixes'] as $key) {
                $child = $this->keys->child($path, $key, true);
                $opposite = $this->keys->file($child);
                if (isset($objects[$opposite])
                    || (!self::pageCovers($opposite, $page['after'], $page['through'], $page['truncated']) && $this->backend->head($opposite) !== null)) {
                    throw new EntryTypeMismatchException('S3 directory collides with a file.');
                }
                // The delimiter hides marker size. Validate it (or the first
                // descendant) using a bounded, non-delimited LIST. No HEAD+LIST
                // pair is needed for an implicit directory.
                if (!$this->hasPrefix($child)) {
                    throw new ReadException('Listed S3 directory disappeared during lookup.');
                }
                yield $this->directory($child);
            }
        }
    }
    private static function pageCovers(string $key, ?string $after, ?string $through, bool $truncated): bool
    {
        return ($after === null || strcmp($key, $after) > 0)
            && (!$truncated || ($through !== null && strcmp($key, $through) <= 0));
    }
    /** @internal */
    public static function validateMarker(mixed $size): void
    {
        if ($size !== 0) throw new InvalidOperationException('A slash-suffixed object contains data; it cannot represent a directory marker.');
    }
}
