# Fifth audit pass — direct listing and failure paths

## Scope and baseline

The fourth-pass archive is the baseline. Only the S3 adapter, its tests and documentation are changed. Core contract reference: `componenta/filesystem` commit `d9cad7446597a301579299b76ff5f6ba3a69a6bd`. The S3 general-purpose bucket profile is retained; no new filesystem capabilities or public signatures were added.

## Findings and changes

1. **Unnecessary network requests during listing.** The previous algorithm queried the opposite kind independently for every direct file and directory. `Backend::pages` now exposes the validated lower/upper byte-order interval and truncation flag. `S3Filesystem::listChildren` uses page-local key sets to detect same-page collisions. If the opposite key lies outside the covered interval, the independent probe remains. A terminal page covers all keys strictly after the previous page's last key. The current page does not certify anything at or below its lower boundary. A 1024-byte file key cannot have a slash-suffixed counterpart. Directories still require a non-delimited one-key LIST to validate the marker or first descendant; a vanished directory fails rather than being returned as confirmed. Extra metadata checks reject mismatched delimiter/MaxKeys or unexpected StartAfter when those fields are returned. This uses the documented byte-ordered, delimiter-grouped general-purpose bucket profile, not a stable multi-request snapshot. Invalid or incompatible provider behavior is not supported. Worst-case page boundaries can still require per-entry probes.
2. **Ambiguous stream release.** The wrapper previously set its closed flag only after successful underlying `close()`/`detach()`. A throw after releasing the native resource could leave it logically open. Mark it terminal before releasing ownership; subsequent reads fail, repeated release does not delegate, and the original cleanup exception propagates. This is not a guarantee of successful native release.
3. **Real SDK test discrepancy.** AWS SDK 3.340.0 `MockHandler::__invoke` populates `@metadata.statusCode=200` when unspecified. The positive Range fixture now explicitly returns 206. The temporary local stand-in used for this pass implements that default as well as command callbacks. The actual dependency remains unexecuted.

## Verification

- PHP CLI 8.4.24: all 15 package/test PHP files pass `php -l`.
- `tests/run.php` passes against temporary stand-ins (not the real AWS SDK, Guzzle, or the full core implementation). Includes 500 deterministic randomized binary I/O scenarios, stream close/detach fault injection, fixed page-boundary and malformed metadata cases, and 200 deterministic randomized flat-root listing models. The independent model groups and sorts actual object keys before paging, with page sizes 1–8, ASCII/Unicode/literal-percent names, explicit/implicit directories and collisions; half the trials are constructed without collisions. Expected entries are derived from object kinds, not from the optimized interval algorithm.
- Identical command-level stand-in service, 1,000 flat root files, page size 1,000: previous source emitted 1,000 entries using 1,001 LIST calls; revised source emitted 1,000 entries using 1 LIST call. Both counts were observed by executing the respective versions. This is not a real network timing or a general complexity guarantee.
- `tests/wire.php` has updated XML fixtures with correct MaxKeys and delimiter metadata and a new mixed listing scenario, but was not executed: real Composer dependencies are not installed.
- Composer/Packagist access remains blocked (DNS resolution failed); PHPStan, real SDK HTTP serialization tests, full core integration, Amazon S3 and MinIO integration remain unverified. CI configuration exists but no remote CI result is available. The destination repository `componenta/filesystem-s3` returned GitHub 404 again; no commit or push was possible.

## Limits and next verification gate

All previous restrictions remain: structural operations require caller-managed cross-process synchronization; traversals are not snapshots; conditional create/replace, native copy/move and atomic tree operations are not exposed. Only general-purpose ordered strongly consistent buckets implementing the checksum profile qualify. Real provider compatibility, including mixed-page ordering and the full-object CRC32 multipart protocol, must be tested before a stable release. Do not equate local stand-in tests with production readiness.

## References

- [S3 ListObjectsV2](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html) — order, delimiter grouping, pagination and returned metadata.
- [AWS SDK MockHandler 3.340.0](https://github.com/aws/aws-sdk-php/blob/3.340.0/src/MockHandler.php) — callback dispatch and response metadata defaults.
