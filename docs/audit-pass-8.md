# Audit pass 8 — repository publication and dependency security

The complete seventh-pass preview was imported in commit `5889da44952b28e8a82bd4093c2e8502070d8ba9`. All 25 tracked blobs matched the local manifest; PHP 8.4.24 lint passed for all 14 PHP files.

The initial [CI run](https://github.com/componenta/filesystem-s3/actions/runs/47358104073) failed at dependency resolution: Composer blocked SDK 3.340.0 due to `PKSA-4t1p-xpk2-nsss` and `PKSA-dxyf-6n16-t87m`. The advisory database identifies fixed versions 3.371.4 ([GHSA-27qh-8cxx-2cr5](https://github.com/advisories/GHSA-27qh-8cxx-2cr5)) and 3.368.0 ([CVE-2025-14761](https://github.com/advisories/GHSA-x8cp-jf6f-r4xh)). Neither affected feature is intentionally used by this adapter, but accepting the affected package is unnecessary. Raise the production constraint and CI minimum to 3.371.4; do not ignore or disable security advisories. Run `composer audit` after installation. Disable matrix fail-fast so a single failure cannot hide results from other versions.

Real SDK and provider verification are separate release gates. The initial workflow did not complete the test suites. No changes were made to the core or the other adapters.

## First real SDK regression run

The [second workflow](https://github.com/componenta/filesystem-s3/actions/runs/47358355585) installed both SDK versions on PHP 8.4 and 8.5; all four Composer audits reported no security vulnerability advisories. Buffer, string partition and randomized listing tests passed. All four stopped at the GET body cleanup assertion in tests/run.php:371. AWS SDK's PermanentRedirectMiddleware raises a PermanentRedirectException holding the parsed Result for HTTP 301, so the GET body is not normally returned by execute(). The adapter now closes a PSR-7 body retained in an AwsException's result and preserves the primary failure if that close also fails. A targeted regression asserts this behavior with an injected close failure. The following CI run must verify the fix; no provider integration run is implied.
