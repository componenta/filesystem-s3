# Independent recheck — 2026-12-04

Scope: the adapter preview, compared with the public core contract at commit `d9cad7446597a301579299b76ff5f6ba3a69a6bd`. No core, local or memory adapter changes were made.

## Findings and corrections

| Finding | Resolution |
| --- | --- |
| Absent/malformed listing fields could silently be interpreted as absence | Validate response shape, URL encoding, key bounds, object sizes, prefix, count, duplicates and page progression before using the page. |
| Nonempty ancestor marker was not consistently rejected | Check ancestor marker metadata and validate descendant addresses during a prefix probe. |
| Invalid HEAD or seekable body size could look like a valid file | Validate HEAD sizes and seekable GET body framing/start position; close failed responses. |
| Every InvalidRange was translated to empty content | Confirm offset against a fresh lookup; otherwise propagate the failure. |
| Nested generator cleanup could lose the primary line-limit failure | Single owned-stream boundary preserves read/cleanup errors. |
| Upload source EOF failures were not normalized | Wrap input stream inspection/EOF failures in the filesystem write exception. |
| Manually managed multipart checksums were unspecified | Pin SDK checksum-aware baseline; explicit CRC32 on PUT/parts, echoed checksum verification, include each part checksum at completion. Fail closed if acknowledgments are invalid. |
| Metadata repeated HEAD and multipart retained unnecessary parts | Reuse the validated HEAD; send the current buffered part before advancing the generator. |
| Weak bucket and expiry validation | Require general-purpose bucket syntax, reject known specialized suffixes; validate presign expiry. |

## Actual executed checks

- PHP CLI 8.4.24: `php -l` on all 15 production/test PHP files.
- `tests/run.php` against a temporary local test harness with PSR-7, SDK command/result/exception, and selected core contract stand-ins: successful. This is **not** a test of the actual AWS SDK, Guzzle, or full core implementation. No provider requests were made.
- 500 reproducible randomized inputs (seed 921873); compare upload parts, chunks and LF-preserving lines to reference PHP string operations. Also inject short reads, stalled streams, EOF failures and simultaneous line-limit/close failures.
- Command-level cases: malformed responses, percent encoding, page progress, ranges, byte limits, multipart part/order/checksum/abort failures, and borrowed-stream ownership.

## Unverified

Composer and the actual dependencies are not installed; network resolution to Composer's host fails in the authoring container. Run `composer test` with the actual dependencies (including the HTTP-wire suite), `composer test:integration` against real test-only buckets, static analysis, and PHP 8.5 before declaring release readiness. The real provider integration and CI have not run. In particular CRC32 acknowledgment support and the SDK's streaming/URL encoding behavior require verification against the intended provider and SDK versions.

## Deliberate limitations

The adapter preserves the documented general-purpose S3 profile and caller-managed namespace synchronization. Atomic cross-kind create/replace, atomic tree import, exclusive mkdir, append, native move/copy and recursive deletion are not advertised. Root is a virtual namespace, and the adapter does not validate unrelated objects in the bucket. No new compatibility or performance guarantee is asserted. The stricter CRC32 write profile may reject older S3-compatible services; this is deliberate until a weaker or alternative profile can be justified and tested separately.

The target repository `componenta/filesystem-s3` returned GitHub 404 during the recheck; no remote commit or release was made.
