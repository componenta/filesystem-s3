# Componenta Filesystem — S3 adapter

Development preview for PHP 8.4+ (64-bit), using the AWS SDK for PHP v3. This is not a verified production release. The adapter implements the object-oriented [Componenta Filesystem](https://github.com/componenta/filesystem) contracts directly, without Flysystem or a global stream-wrapper registration.

## Installation and development status

The production manifest targets `componenta/filesystem:^1.0` and `aws/aws-sdk-php:^3.371.4`. Stable release availability has not been verified. This implementation was compared with the core's `main` commit `d9cad7446597a301579299b76ff5f6ba3a69a6bd`. For development with that unreleased core, the application/root project must explicitly permit the VCS development dependency. Example for a checkout of this adapter:

```sh
composer config repositories.filesystem vcs https://github.com/componenta/filesystem.git
composer require 'componenta/filesystem:dev-main#d9cad7446597a301579299b76ff5f6ba3a69a6bd'
composer test
```

This changes the checkout's root manifest; do not publish a development override as a stable requirement. For reproducible CI, clone that exact core commit and use a root-only path repository, as in the supplied workflow. No provider compatibility or SDK test result is implied by installing the package.

## Usage

```php
use Componenta\Filesystem\FileReadMode;
use Componenta\Filesystem\S3\S3Config;
use Componenta\Filesystem\S3\S3Filesystem;

$fs = S3Filesystem::fromOptions(new S3Config('media', prefix: 'catalog'), [
    'region' => 'eu-central-1',
    'version' => 'latest',
    'http' => ['decode_content' => false, 'connect_timeout' => 5, 'timeout' => 60],
    'retries' => 0,
]);
// For a compatible server, configure endpoint, path-style mode, region and credentials
// according to that server's instructions. Do not construct them from untrusted input.
$dir = $fs->directory('products');
// The caller must serialize namespace changes (see below).
$dir->create();
$file = $dir->file('photo.webp');
$file->write($bytes);
foreach ($file->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize(8192) as $chunk) {
    // Consume binary data.
}
$range = $file->readRange(0, 100);
$url = $file->presignedReadUrl(new DateTimeImmutable('+5 minutes'));
```

**SDK streaming profile.** `fromOptions()` creates a dedicated AWS client with `response_checksum_validation=when_required`. When injecting an existing `S3ClientInterface` through the constructor instead, set this option explicitly and do not enable GET `ChecksumMode` via middleware. The SDK's `when_supported` mode can hash a response before returning it to the caller; with a nonseekable HTTP body this can consume the stream or fail. The adapter does not mutate or inspect a caller-owned client's middleware stack. Its own read wrapper validates framing and any returned full-object CRC32 incrementally; it does not request all possible checksum algorithms. An absent checksum is not an integrity proof. The SDK client and endpoint options must be trusted configuration. The constructor rejects an injected client without the required response-checksum mode. SDK 3.371.4 is the minimum supported version. Earlier 3.337.0 has a response-checksum configuration defect, and 3.340.0 is blocked by Composer security advisories. The current floor excludes the affected ranges of [GHSA-27qh-8cxx-2cr5](https://github.com/advisories/GHSA-27qh-8cxx-2cr5) and [CVE-2025-14761](https://github.com/advisories/GHSA-x8cp-jf6f-r4xh). These advisories concern SDK functionality not directly used by this adapter; the dependency floor is raised rather than bypassing Composer's protections.

The returned URL is a bearer credential: do not log it or expose it to unauthorized users. Signing does not prove that the object exists, snapshot its version, or enforce application authorization. The caller must validate identity, authorization, expiry and key before giving a URL to a client. The signing helper rejects expired timestamps and expirations beyond seven days. Temporary credentials may expire sooner. No signed upload API is exposed: direct writes could bypass the adapter's namespace policy and byte limits.

## Contract and scope

| Capability | Status |
| --- | --- |
| Address-only handles and property hooks | Implemented; constructing handles does no I/O |
| Read, independent forward-only PSR-7 stream, bounded line/chunk iteration | Implemented |
| Range reads and immutable size/last-modified metadata | Implemented |
| Upsert, borrowed-stream writes, multipart upload | Implemented under namespace synchronization precondition |
| File deletion | Implemented under namespace synchronization precondition |
| Explicit empty directory creation and empty directory deletion | Implemented under namespace synchronization precondition |
| Lazy direct and recursive listing | Core `DirectoryIterator` using delimiter and continuation tokens |
| Atomic conditional Create/Replace | Not exposed |
| Native copy/move, recursive deletion, append, exclusive mkdir | Not exposed |
| Atomic publication of directory trees, timestamp mutation | Not exposed |

### Namespace requirements (important)

This adapter targets **general-purpose, strongly consistent, byte-ordered S3 buckets**, not S3 Express directory buckets, access-point ARNs, or arbitrary eventual-consistency providers. An actual provider must be verified before use. The configured bucket/prefix must be dedicated to the application or follow the same rules across all writers.

A file `a/b` maps to the literal object key `<prefix>/a/b`; a directory is represented by descendants and, optionally, a zero-byte `<prefix>/a/b/` marker. The root is a virtual address (its `exists()` does not check bucket health). Nonempty slash-suffixed objects are not directory markers and cause an error when encountered. No path normalization or URL-decoding is applied to logical input. Keys have a 1024-byte limit including prefix/separators. Listings explicitly request URL encoding and decode key strings exactly once; a provider that does not honor the encoding is not supported. Invalid or colliding paths are rejected rather than silently aliased. The current implementation checks collisions on the traversed paths, not by scanning the entire bucket. Implicit directories without a marker disappear when their last descendant is removed. Call `create()` to establish an explicit marker, including when a directory already exists implicitly. That directory then persists after its last child is deleted (subject to the namespace synchronization precondition).

**All namespace-changing operations require caller-managed cross-process serialization** for affected paths and ancestors, including any external S3 clients and overlapping configured prefixes. The adapter checks file/directory conflicts and parent existence, but S3 has no transaction covering a file key, directory marker and descendant keys. Checks are not locks. An ordinary upsert and mkdir/delete may race without this precondition. Bucket names must follow general-purpose DNS-style syntax; reserved general-purpose prefixes and known access-point/specialized-bucket suffixes are rejected. Do not use this package with concurrent uncoordinated directory/file mutations. No `ConditionalWritableFileInterface`, `ConditionalStreamWritableFileInterface` or `ExclusiveCreatableDirectoryInterface` is implemented: conditional operations on one S3 key alone cannot enforce the core's cross-kind contract. Core helpers that require these capabilities are not available. No recursive deletion is exposed; destructive multi-object operations require an explicit future contract and tests.

Read/list operations do not provide snapshots under concurrent mutations. Directory lookups may perform additional HEAD/list calls per ancestor. Direct listing uses the verified, byte-ordered interval of each delimited page to check for opposite-kind entries without redundant per-file requests when both possible addresses are covered by that observation. Within the page interval a missing opposite kind is already observed; outside it, a targeted HEAD/LIST remains mandatory. A listed directory still requires a non-delimited one-key LIST probe to validate its explicit marker (if present) or first descendant. A directory that disappeared between observations fails the lookup rather than being silently emitted. These checks rely on the documented general-purpose S3 ordering/grouping profile, not a bucket snapshot; callers needing stable traversal must exclude concurrent structural mutations. A flat, complete page of 1,000 files uses one request rather than 1,001 in a controlled command-level model. Worst-case adversarial key placement across page boundaries can still cause per-entry probes. The entire returned page is validated before its entries are used: malformed array shapes, missing encoding, invalid sizes, missing or mismatched returned bucket name, prefix/delimiter/limit/continuation-token metadata mismatches, unrequested StartAfter, missing or mismatched key count, out-of-prefix entries, repeated tokens, duplicate or out-of-order keys within each listing array or across pages, empty truncated pages, and continuation tokens on non-truncated pages fail closed. Token tracking uses memory proportional to the number of pages, not the number of files. The extra marker HEAD checks protect against nonempty slash-suffixed objects in ancestor directories. These checks do not constitute a complete bucket scan. Recursive directory creation validates and materializes parents in one forward pass instead of rechecking all previously created ancestors at every depth. An already validated explicit parent marker establishes parent existence for a mutation, and empty-directory deletion reuses the already validated path. These optimizations rely on the same caller synchronization precondition; no cross-operation state cache is used.

### I/O, failure and limits

- The adapter needs `s3:GetObject`, `s3:ListBucket`, and (for writes) `s3:PutObject`, `s3:DeleteObject` and multipart permissions including `s3:AbortMultipartUpload`. A 403, missing bucket, or transport failure is never interpreted as an absent file. A generic HEAD 404 is cross-checked using listing. Success requires integer SDK HTTP status metadata: 200 for HEAD, LIST, PUT and multipart creation/parts/completion; 200 for a complete GET and 206 for a range GET; 204 (or 200 for a compatible provider) for delete and abort. A result carrying an unexpected status such as 202 is not treated as a completed operation. IAM policies should be restricted to the configured prefix and allow all lookup operations needed by the adapter.
- Uploads consume input from its current position; borrowed streams stay open. Default hard upload limit is 512 MiB; part size is 8 MiB. Configurable part size is 5–64 MiB with at most 10,000 parts, and configured size must fit the part budget. Multipart uses bounded replayable parts with at most two parts of lookahead, and retains only part metadata. The current write profile explicitly supplies CRC32 checksums for PUT and each multipart part, requires the service to echo the expected checksum, and carries the part checksums into CompleteMultipartUpload. Multipart explicitly uses `FULL_OBJECT`: it incrementally calculates the CRC32 of all input bytes, sends the full checksum and `MpuObjectSize` at completion, and checks the returned full-object checksum, ETag, and any returned checksum type, bucket and object key. A missing or mismatched completion checksum is an error with potentially uncertain publication outcome. CRC32 is an accidental-corruption check, not an authentication mechanism. Compatible providers must implement this checksum profile; no silently weaker write mode is exposed. A small input uses PUT only after the whole bounded input has been consumed. String writes use the original bytes directly: small inputs use PUT and larger inputs are partitioned lazily without the adapter-level `php://temp` copy. This avoids an unchecked partial source copy and the extra whole-input temporary storage. The SDK itself may still buffer or spool individual request bodies. An oversized stream is never truncated or completed. No hidden retries are implemented by this adapter; SDK retry settings remain the caller's responsibility. The adapter itself does not control socket deadlines.
- A failed multipart upload attempts abort, preserving both the upload and abort errors if cleanup fails. The cleanup exception exposes the bucket, object key and upload ID for explicit recovery. A definitive 404 `NoSuchUpload` during abort is accepted as absence of the outstanding upload, not evidence that the object was not published. These identifiers can contain application-sensitive data; do not log them indiscriminately. A lost create/complete/PUT response can leave a remote upload or an already-published object. Abort cannot undo a completed object. A thrown write is not proof of no side effect. Do not blindly retry ambiguous operations; configure lifecycle rules to abort abandoned multipart uploads.
- GET disables transparent content decoding. Forward-only response streams reject premature EOF, zero-progress reads, and excess data at the declared framing boundary. An EOF probe may read one extra byte; it never exposes excess data. The final chunk is not returned until framing and any returned full-object CRC32 have been validated; subsequent reads on a failed wrapper cannot convert that failure into successful EOF. Composite checksums (including the conventional part-count suffix) and checksums from range responses are not treated as full-object CRC32. Closing a stream early does not establish full-object integrity, and `detach()` intentionally transfers the raw underlying resource without further checks. Use `read()`/`getContents()` rather than a string cast when an error must propagate. A seekable response with known size or unexpected initial position is checked before it is returned. Range responses require exact Content-Range and framing; an offset already at or beyond the observed HEAD size returns empty without GET; an InvalidRange response after an initially valid offset is interpreted as EOF only after a fresh lookup confirms it is outside the current object. CRC32 is an accidental-corruption check, not a cryptographic integrity or authentication guarantee. Complete reads and range reads return strings; callers should supply read budgets or use streaming for large data. Iteration enforces total and per-line limits, preserves binary bytes/LF terminators and closes streams that it owns. A simultaneous read/line-limit failure and cleanup failure retains both errors. Rejected SDK GETs close each distinct body held by the parsed result or the raw HTTP error response, including before a 416 range recheck. Multiple cleanup failures are chained without losing the original error. The caller closes streams returned by `readStream()`. A live response stream is neither cloneable nor serializable because copies would share stream ownership and hash state. Close and detach invalidate the wrapper before delegating resource release: if cleanup throws, its side effects are unknown, the wrapper is terminally closed, and no subsequent read or second release is attempted. A failed cleanup remains an error; this policy does not prove that the underlying resource was successfully released.
- Only `LastModified` and size are supplied for file metadata. Created/accessed times are unknown (`null`). Deletion in a versioned bucket addresses the current object, not all historical versions; retention and Object Lock remain backend concerns.

## Verification

```sh
composer test
composer analyse
S3_TEST_BUCKET=disposable-bucket AWS_REGION=eu-central-1 composer test:integration
# Optional S3_TEST_ENDPOINT for a compatible service. Use test-only credentials and bucket.
```

`tests/run.php` covers buffer/configuration logic and SDK mock cases (including malformed responses and HTTP status metadata, CRC32 verification, multipart failure and recovery, exact byte/part boundaries, range validation, pagination, stream ownership, and request-count regression tests for directory mutations). It also exercises the core iterators on an independent nested S3 model with three page sizes, both traversal orders, filters, pruning, limits, replay and prefix isolation. `tests/wire.php` injects synthetic HTTP responses below the SDK parser to check XML parsing, percent-encoded key serialization, nonseekable streaming CRC32 reads, and multipart full-object checksum/type/size serialization without a network. It also checks HTTP 206 Range parsing, rejection of a 202 PUT and presigned URL serialization. CI tests both PHP 8.4 and 8.5 with the minimum SDK 3.371.4 and the latest resolvable SDK. `tests/integration.php` targets a disposable bucket and uses a random prefix; it checks real binary I/O, range reads, metadata, listing, multipart and cleanup. The integration test also checks persistence of explicitly created implicit directories. It can leave incomplete multipart uploads or historic versions after failures; use a disposable, unversioned test bucket with lifecycle cleanup. The integration suite checks borrowed-stream ownership, empty objects, read/write limits, multipart abort without replacing an existing object, absence of abandoned uploads (requires ListBucketMultipartUploads on the test bucket), and a signed GET. The separate Provider integration workflow runs it against an isolated, loopback-only MinIO Community Edition server using disposable test credentials and a fresh bucket. Its upstream release binary is pinned by tag and SHA-256; it is a historical compatibility target, not a recommendation to deploy that release. Real Amazon S3 and other providers still require independent verification.

Local evidence for the sixth-pass audited preview: all 14 production/test PHP files pass syntax validation on PHP 8.4.24. `tests/run.php` passes with the **actual core iterator classes and their interfaces, enums and traversal-limit exception** (eight files, verified against the Git blob SHA at the pinned core commit), and temporary stand-ins for the other core types, AWS SDK and Guzzle. The run includes 500 deterministic randomized binary stream cases, 500 randomized string partition cases, 200 independently modeled flat listings, nested traversal at three page sizes, HTTP status and ownership fault injection, and exact binary upload boundaries. A local fault-injection comparison of the previous and current adapter simulates a shortened intermediate string stream: the old implementation accepted a truncated PUT, while the new code sends the complete original input via multipart. This is a controlled stand-in simulation, not a real provider or filesystem failure test. The prior 1,001-versus-1 LIST command-count result remains a model-level measurement. Composer and the real SDK/HTTP-wire suites, PHPStan, real S3 and MinIO integration tests remain unverified in the authoring environment. The initial remote CI run was blocked by security advisories for the old minimum SDK; after raising the minimum and fixing the SDK integration, [all four PHP/SDK matrix jobs passed](https://github.com/componenta/filesystem-s3/actions/runs/47359147461) with real dependencies, including HTTP wire tests and Composer audit. [The subsequent full matrix](https://github.com/componenta/filesystem-s3/actions/runs/47359595148) also passed, including PHPStan 2.4.0 at maximum level without a baseline or suppressed errors. The latest SDK resolved to 3.411.1. See the [eighth-pass report](docs/audit-pass-8.md). Real S3-provider verification remains outstanding. See [sixth-pass audit and evidence](docs/audit-pass-6.md) and [previous passes](docs/audit-pass-5.md) for precise limitations. No stable release or provider-compatibility claim is made.

## Seventh-pass verification

See [audit pass 7](docs/audit-pass-7.md) for stricter listing metadata validation, conservative IPv4-shaped bucket-name rejection, the corrected parent-marker wire assertion and repeat local test results. The SDK gate has since passed; real provider integration is still a release gate.

## References

- [Core storage contract](https://github.com/componenta/filesystem/blob/main/docs/contract.md)
- [S3 listing and URL encoding](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html)
- [S3 conditional writes](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html)
- [Multipart upload and checksums](https://docs.aws.amazon.com/AmazonS3/latest/userguide/mpuoverview.html)
- [SDK checksum behavior](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/s3-checksums.html)
- [PHP SDK client options](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_configuration.html)
