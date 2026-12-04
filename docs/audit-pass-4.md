# Fourth-pass review — 2026-12-04

Scope: the previous audit archive and unfinished local changes. Core commit
`d9cad7446597a301579299b76ff5f6ba3a69a6bd` is still the current `main` HEAD
observed through GitHub. No changes were made to the core or other adapters.

## Findings and resolutions

| Finding | Resolution |
| --- | --- |
| SDK 3.337.0's `_apply_response_checksum_validation()` incorrectly updates `request_checksum_calculation` | Minimum dependency and CI target raised to 3.340.0; inspected the corrected setter and the resolver's `getConfig` storage path at that tag. Reject externally injected clients without `when_required`. |
| A partially completed local change required LIST bucket name and key count but the mock pages still omitted them | Retain strict response validation; correct all positive mock pages and supply otherwise valid baselines for malformed response tests. Reject unexpected continuation token on a terminal page. |
| Cloning a live checked response would duplicate position/EOF while sharing a stream and hash | Reject clone and serialization; regression-test ownership, close, string conversion and explicit raw detach. |
| Multipart cleanup failure omitted the upload identity, and `NoSuchUpload` was treated as abort failure | Preserve bucket/key/upload ID with both causes; accept only the exact 404 `NoSuchUpload` case as absence of the upload. Check optional creation-response identity before uploading parts. NoSuchUpload does not prove publication failed. |
| Small string writes copied content through an intermediate temporary stream | Direct PUT for strings within one configured part, retaining the path checks, hard size limit, checksum and acknowledgment validation. |
| Recursive mkdir rechecked all previously checked/created parents at every depth | Parent-first single pass, with existing collision/marker checks for every path. Applies only under the existing caller-managed synchronization precondition. |
| A verified parent marker was followed by an unnecessary LIST to establish parent existence | Reuse the observation during the same mutation; implicit parents still require LIST. |
| Empty-directory deletion revalidated the same directory and ancestors before checking its children | Reuse the verified path within the same operation; still inspect children and refuse nonempty directories. Never issue recursive deletion. |

## Evidence

- PHP CLI 8.4.24: all 15 PHP source/test files passed `php -l`.
- `tests/run.php` passed against **temporary stand-ins**, outside the distributed
  package, for selected core interfaces, AWS command mocks and Guzzle/PSR-7.
  The run includes the existing 500 deterministic randomized binary cases and
  all new ownership, malformed listing, recovery, and mutation regression tests.
- Explicit marker write: 5 mock responses consumed, versus 6 under the prior
  algorithm (generic HEAD 404). Recursive creation of three absent levels:
  12 mock responses consumed, versus 21 expected under the previous algorithm
  (four per new directory plus three repeated checks per already-created
  ancestor). Empty directory deletion: 5 mock responses, versus 8 under the
  previous algorithm. These are command-count checks/derived baselines, not
  measurements of real network latency. Every negative test also ensures the
  expected response queue has been consumed where applicable.
- Added HTTP-wire regressions for generic HEAD 404, validated parent marker
  reuse, and missing LIST Name/KeyCount. Not executed locally with the real SDK.
- Current environment still has no Composer, and DNS lookup of
  `repo.packagist.org` failed. Real AWS SDK, PHPStan, complete core contract
  tests, PHP 8.5, S3/MinIO integration and CI have not been executed. The
  adapter repository still returned HTTP 404; no remote commit or tag.

## Remaining limits

The adapter provides a deliberately narrow general-purpose S3 profile. No
conditional cross-kind writes, recursive deletion, native copy/move, append,
atomic tree import or other unsupported capabilities are advertised. External
synchronization of structural mutations remains mandatory. Read/list operations
are not snapshots, and no global cache or removal of collision checks has been
introduced. Token tracking still grows with page count; directory listing
still checks each candidate to detect conflicts. A missing full-object checksum
or an early close/detach is not proof of data integrity. A failed PUT or
multipart completion can have published the object. Full provider compatibility
and release readiness remain unproven.

## Reviewed dependency code

- [3.337.0 S3Client](https://github.com/aws/aws-sdk-php/blob/3.337.0/src/S3/S3Client.php)
- [3.340.0 S3Client](https://github.com/aws/aws-sdk-php/blob/3.340.0/src/S3/S3Client.php)
- [3.340.0 ClientResolver](https://github.com/aws/aws-sdk-php/blob/3.340.0/src/ClientResolver.php)
- [3.340.0 checksum result mutator](https://github.com/aws/aws-sdk-php/blob/3.340.0/src/S3/Parser/ValidateResponseChecksumResultMutator.php)
