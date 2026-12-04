# Sixth audit pass — source integrity, protocol status and core traversal

## Scope

Baseline: fifth-pass audited preview. The Componenta Filesystem core remains unchanged and is pinned to `d9cad7446597a301579299b76ff5f6ba3a69a6bd`. The S3 adapter is reviewed against this contract and the AWS SDK 3.340.0 API/implementation. No new optional filesystem capabilities are claimed. Namespace mutations still require caller-managed serialization, and list/read operations do not provide snapshots.

## Findings and corrections

### 1. Potential silent loss of bytes in large string writes (high impact)

The previous `S3File::write(string)` path sent large strings through `GuzzleHttp\Psr7\Utils::streamFor()`. Its scalar-to-stream conversion writes to `php://temp` without checking the `fwrite()` return value. A partial temporary write can shorten the input before the adapter starts calculating its CRC32, so the resulting checksum could agree with the wrong, truncated object. The problem is at the adapter's source boundary, not the S3 checksum algorithm.

The adapter now sends small strings directly via PUT and lazily partitions large strings from the original immutable PHP string (`UploadBuffer::stringParts()`). Both string and borrowed-stream paths share the same multipart publication and recovery logic. The configured byte cap is enforced before string mutation. No adapter-level whole-string temporary copy remains; the SDK itself may still buffer individual request bodies, whose content length and checksum are explicitly provided and checked. Removed the obsolete, unpublished `WriteCleanupException` (no adapter-owned upload stream remains); Guzzle PSR-7 is now an explicit development dependency only. The AWS SDK can still require it transitively. No filesystem interface signature changed.

Controlled reproduction using the local dependency stand-in: force `Utils::streamFor()` to expose only the first 2 MiB of a large string, then request upload of 8 MiB + 4 bytes. The old code returned success after `ListObjectsV2, PutObject` (truncated input, checksum matched the truncated content). The revised code returned success after `ListObjectsV2, CreateMultipartUpload, UploadPart, UploadPart, CompleteMultipartUpload`, with both expected parts, original total length and full CRC32 verified by the independent callback. This is fault injection, not proof of actual disk exhaustion or real S3 behavior.

### 2. Parsed payload could be mistaken for protocol success

SDK `ResultInterface` values alone were not consistently checked against the underlying HTTP status; GET also accepted absent status metadata. The real SDK `WrappedHttpHandler` populates `@metadata.statusCode`. The adapter now requires an integer status: 200 for HEAD/LIST/PUT/create/part/complete, 200 for complete GET, 206 for Range GET, 200 or 204 for compatible delete/abort responses. Unexpected responses such as 202 do not confirm a mutation. GET validation retains existing stream cleanup, and a known multipart upload ID is retained for abort even when initiation status is invalid. If an unknown upload ID was never returned, no abort can safely be addressed. A failed operation can still have remote side effects. These checks do not replace the SDK's error parser or S3 checksums.

Regression cases cover seven invalid success status values (including a string status) across HEAD, LIST, GET and PUT; stream closure on invalid GET; pending delete; valid 204 delete/abort; bad multipart initiation, part and completion responses.

### 3. Test gap: real core iteration semantics

Earlier offline tests used simplified iterator stand-ins, so those results did not establish the behavior of the real recursive/filtering iterators. This pass retrieved the following exact upstream files at the pinned commit. The local copies were checked with `git hash-object`; all eight matched the GitHub blob SHA:

| Upstream source | Git blob SHA |
| --- | --- |
| `DirectoryIterator.php` | `67f7a99a5c31eed6599a6fcbe7215661544e96d3` |
| `DirectoryIteratorInterface.php` | `2c0e3960c18f52e7b8c40359b72a7ebc8296f169` |
| `DirectoryTraversalMode.php` | `13d55ffbb1e7bb7f68a3c3c9c7b5f91582e9856e` |
| `DirectoryTraversalOrder.php` | `cab231107256065047d937bf18d5cdaa2da944dd` |
| `FileIterator.php` | `dfab20b8a2b47109a1726be966593082d97cf404` |
| `FileIteratorInterface.php` | `66c0a1890edec5c2e53ef968e01773028d7a6a58` |
| `FileReadMode.php` | `7a70d9a300efb51558310edd811915d00bac5bee` |
| `Exception/TraversalLimitExceededException.php` | `520ac1d47553817d5f0fc506c0448ab2f7add613` |

These eight files were used in place of the previous simplified iterator definitions. Other core classes and the AWS/Guzzle dependencies still used temporary stand-ins; this is not a full Composer-installed core integration test. The upstream files were not added to the package.

New portable tests use an independent model of a nested namespace, with explicit and implicit directories, binary files and an excluded sibling prefix. Page sizes 1, 2 and 1000 exercise depth-first/breadth-first recursion, direct iteration, depth and result limits (zero limits issue no requests), scan budget before filtering, filters and pruning, immutable iterator configuration and repeat traversal, prefix confinement, file lines/chunks and byte/line limits.

### 4. Verification coverage

- PHP CLI 8.4.24; `php -l` succeeded for all 14 production/test PHP files.
- `tests/run.php` succeeded with the eight verified upstream iterator files plus stand-ins. It printed: 500 randomized binary stream cases, 500 randomized string partition cases, 200 randomized flat listing models, HTTP status and multipart cleanup regression tests, nested traversal/limits/filtering/replay/prefix isolation for three page sizes, and adapter string/stream upload boundaries. Exact 0, one-part, part-plus-tail and two-part inputs are checked against the actual bytes and sizes of mocked commands. A borrowed stream is consumed from its current position and remains open.
- A separate run with `memory_limit=256M` succeeded. The measured process peak RSS was 105700 KiB, including the test fixture, retained expected strings and all test data; it is **not** an adapter memory benchmark.
- `tests/wire.php` has additional real-SDK serializer/parser test cases for HTTP 206, status 202 and offline signing with literal percent names. It is syntax-checked only.
- `composer test` with real dependencies, PHPStan, actual provider integration and PHP 8.5 are not executed. Composer is unavailable, the container cannot resolve `repo.packagist.org`, and the PHP runtime lacks SimpleXML. No external SDK, S3/MinIO integration or remote CI results are claimed.
- `componenta/filesystem-s3` was checked using the connected GitHub account and returned 404. The adapter is delivered as an archive; no commit or push was made. A 404 can also mean unavailable permissions, not necessarily a nonexistent repository.

## Remaining release gates

Full Composer installation against the pinned core and actual minimum/latest supported AWS SDK, PHPStan, both PHP versions, real SDK HTTP-wire suite, and real general-purpose S3 / compatible provider verification. Keep the existing strict namespace and checksum profile; do not claim independent atomic conditional creation/replacement, atomic tree publication, native move or unsynchronized namespace mutation. The optional full-object CRC32 on reads is verified only when returned by the service; the SDK streaming profile deliberately does not enable eager checksum processing. Provider conformance and real network performance remain unverified.

## References

- [Componenta Filesystem contract at pinned commit](https://github.com/componenta/filesystem/blob/d9cad7446597a301579299b76ff5f6ba3a69a6bd/docs/contract.md)
- [Guzzle PSR-7 2.7.0 Utils](https://github.com/guzzle/psr7/blob/2.7.0/src/Utils.php) — scalar-to-stream conversion and `fwrite`.
- [AWS SDK WrappedHttpHandler 3.340.0](https://github.com/aws/aws-sdk-php/blob/3.340.0/src/WrappedHttpHandler.php) — HTTP response metadata.
- [S3 ListObjectsV2](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html) — listing profile and response fields.
