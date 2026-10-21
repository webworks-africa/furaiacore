# BF2a preparation evidence — 2026-10-20

These are executed preparation results, not user PostgreSQL or CI acceptance.

| Check | Executed result |
| --- | --- |
| Full Pint --test | PASS |
| Full PHPStan level8 | PASS, no errors |
| Existing exact finance calculator unit tests | PASS23 tests/27 assertions |
| Official OpenAPI3.1/component/provenance + actual Laravel routes | PASS15 BF1/BF2a operations |
| Existing infrastructure validator/security contracts/CA hash | PASS140 tests; no AWS calls |
| Reviewer Node protocol tests | PASS43, zero skips |
| Composer audit --locked | PASS, no security advisories |
| Focused finance no-skip suite | NOT ACCEPTED:55 tests/27 assertions/32 errors, PostgreSQL127.0.0.1:5432 connection refused |
| Full PHP no-skip suite | NOT ACCEPTED:665 tests/949 assertions/364 errors/50 Redis skips; PostgreSQL and Redis unavailable here |
| Existing18 Playwright browser tests | BLOCKED: installed Playwright's required Chromium executable is absent in this preparation runtime |
| Docker image checks | NOT RUN: Docker unavailable in preparation runtime |
| Remote CI | PENDING user push and both jobs on this batch commit |

No integration test was disabled or weakened. The supplied Windows verifier keeps
all existing real PostgreSQL/runtime/concurrency/Redis/browser/infrastructure/
container/dependency checks mandatory. Actual HTTP response-contract cases are
included in PostgreSQL feature tests and still need execution there. SQL function,
trigger, runtime grant and lock-contention correctness is not established by Pint,
PHPStan or an OpenAPI schema check.

BF1 previous user-confirmed local and CI baseline is full651 tests/4159 assertions.
BF2a adds14 feature/integration cases;665 discovered tests are not665 passes.
Do not commit this batch as accepted until the complete local verifier succeeds;
do not start BF2b until both CI jobs also succeed. Real recipient/provider/staging/
live-money evidence remains absent. AWS remains deferred.

## Infrastructure timeout correction

The user's complete BF2a verifier reached variant lint, then its parent process
expired after120 seconds. The parent deadline covered12 sequential commands,
each independently allowed120 seconds. The replacement keeps every variant and
each individual120-second bound, sets a bounded aggregate1500-second budget and
prints each variant's progress. Linter failure or per-variant timeout still fails.

Executed after this correction: all12 real synthetic-input CloudFormation lint
variants,142 infrastructure tests (including2 new orchestration regressions) and
CA hash validation passed. No AWS calls/resources. Python syntax and the expanded
23-file BF2a manifest also checked. PHP application files are unchanged by this
correction; a new complete Windows verifier result and both CI jobs are still
required before accepting BF2a. Do not infer the preceding PHP test counts from
the timeout excerpt alone.
