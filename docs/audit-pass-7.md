# Audit pass 7 — repository initialization and validation

Based on the pass-6 preview and core commit `d9cad7446597a301579299b76ff5f6ba3a69a6bd`.

## Findings and fixes

- LIST result metadata previously treated present null optional fields as missing via `isset`. Present invalid Prefix, Delimiter, MaxKeys, StartAfter and ContinuationToken now fail closed; an echoed continuation token must be a nonempty string equal to the one actually sent. Absent optional fields remain accepted. Regression tests verify that malformed metadata never permits a PUT.
- S3 bucket validation previously used FILTER_VALIDATE_IP, which does not reject IPv4-shaped names with leading zeroes. Reject all four-segment, one-to-three-decimal-digit address-shaped names. This is intentionally conservative.
- The parent-marker wire test used the LIST request URI (index 1) while checking the HEAD request method (index 2). Both assertions now inspect request index 2.

## Evidence

PHP 8.4.24: all 14 PHP files passed lint; the local suite passed using the eight exact pinned core iterator files and the existing dependency stand-ins. It includes 500 binary-stream cases, 500 string partition cases, 200 listing models, nested traversal at three page sizes, and the previous fault-injection and boundary tests. No real SDK, PHPStan or provider integration run is claimed from this environment. The full SDK wire tests must run in a dependency-enabled environment.

The structural synchronization and provider-profile limitations described in README remain. No changes were made to the core or the other adapters.
