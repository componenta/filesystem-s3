# Third-pass recheck — 2026-12-04

Scope: the second-pass archive and public Componenta Filesystem contract at
`d9cad7446597a301579299b76ff5f6ba3a69a6bd`. No modification of the core or the
local/memory adapters. No claim of provider compatibility or release readiness.

## Findings and changes

| Finding | Resolution |
| --- | --- |
| Multipart completion accepted any ETag without checking full-object data | Explicit `FULL_OBJECT` CRC32 at creation/completion, incremental hash of all consumed bytes, `MpuObjectSize`, and exact full CRC32 acknowledgment; validate optional returned type/bucket/key. Existing abort and ambiguous-publication semantics remain. |
| SDK response hashing may consume a forward-only stream before the adapter receives it | Added `S3Filesystem::fromOptions()` with explicit SDK `response_checksum_validation=when_required`; documented the same required configuration for externally injected clients. No global or caller-owned middleware changes. |
| `CheckedStream` accepted the declared length as successful EOF even if more bytes existed | Verify actual end (at most one extra-byte probe), reject short/long/stalled bodies, latch the first read failure, and validate before returning the final chunk. |
| Returned CRC32 was ignored during streamed full reads | Validate canonical full-object CRC32 incrementally when advertised; do not compare composite or range checksums against whole-object content. Missing checksums and partial reads are not validated. |
| Calling `create()` on an implicit directory did not create its persistent marker | If it exists only by prefix, publish a zero-byte marker after type validation under the documented external synchronization precondition. |
| Invalid listing metadata or unsorted items within one response could pass validation | Validate optional returned bucket, prefix and continuation token and enforce byte order separately for objects and common prefixes; continue validating cross-page ordering. |
| Reading beyond the already observed EOF issued GET followed by a second HEAD on 416 | Return empty on the initial HEAD observation; retain the fresh HEAD check for concurrent truncation after an initially valid offset. |
| Current S3 naming rules reserve more bucket prefixes than previously checked | Reject `xn--`, `sthree-`, `amzn-s3-demo-` in the general-purpose profile. |

## Evidence and test status

- PHP CLI 8.4.24: all 15 production/test PHP files passed syntax validation.
- `tests/run.php`: passed with temporary external dependency stand-ins (PSR-7,
  selected core contracts, AWS mock SDK and Guzzle fixtures). Re-ran 500
  deterministic binary differential cases, plus existing and new regression
  cases for terminal read failures, completion checksums and response identity,
  malformed listing metadata/order, range EOF and implicit directory markers.
  This is **not** a run of the real SDK, Guzzle, or the complete core.
- Independently inspected the actual minimum SDK tag `3.337.0`: its S3 service
  model exposes `ChecksumType`, `ChecksumCRC32`, and `MpuObjectSize` in
  `CompleteMultipartUploadRequest`; its response model contains `ChecksumCRC32`
  and `ChecksumType`. The response checksum result mutator hashes a response
  under `when_supported` when a supported checksum is advertised; `when_required`
  skips validation without explicit `ChecksumMode=ENABLED`. These are source
  observations, not runtime verification.
- Added real SDK HTTP-wire scenarios for forward-only reads and multipart
  completion headers and an opt-in provider integration case for marker
  persistence. Expanded CI to PHP 8.4/8.5 x minimum/latest allowed AWS SDK.
  These additional integration/wire scenarios have not been executed.
- Composer unavailable in the container; network resolution of Packagist
  failed and a separate attempt to download Composer also failed. Real SDK
  tests, actual core contract suite, PHPStan, PHP 8.5, S3/MinIO and CI remain
  unverified. No remote commit: `componenta/filesystem-s3` still returned 404.

## Compatibility and operational limitations

The full-object CRC32 write profile is intentionally stricter than the previous
part-only profile. Services that do not support or acknowledge full-object CRC32
and size at completion are not qualified. Do not retry an uncertain completion
blindly: an object may already have been published. A read wrapper only verifies
full CRC32 when it is returned by the service; it cannot establish full-object
integrity if the caller stops early, detaches the underlying resource, or only
requests a range. A CRC is not a cryptographic integrity guarantee. The
namespace still requires caller-managed serialization for all structural
mutations. No conditional cross-kind writes, recursive deletion, atomic tree
operations or native copy/move were added.

## Primary technical references

- [AWS SDK 3.337.0 response checksum mutator](https://github.com/aws/aws-sdk-php/blob/3.337.0/src/S3/Parser/ValidateResponseChecksumResultMutator.php)
- [AWS SDK 3.337.0 S3 model](https://github.com/aws/aws-sdk-php/blob/3.337.0/src/data/s3/2006-03-01/api-2.json.php)
- [S3 full-object checksum documentation](https://docs.aws.amazon.com/AmazonS3/latest/userguide/checking-object-integrity-upload.html)
- [CompleteMultipartUpload API](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CompleteMultipartUpload.html)
- [ListObjectsV2 API](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html)
- [Bucket naming rules](https://docs.aws.amazon.com/AmazonS3/latest/userguide/bucketnamingrules.html)
