# BF2b1 preparation evidence — 2026-10-21

This record distinguishes executed author checks from acceptance in the user's
Windows PostgreSQL/Redis environment. BF2a prior baseline is user-confirmed local
665 tests/4278 assertions,142 infrastructure tests and both CI jobs green.

| Check | Executed result |
| --- | --- |
| Full Pint --test | PASS |
| Full PHPStan level8 | PASS, no errors |
| Existing exact-calculation unit tests | PASS23 tests/27 assertions |
| Official OpenAPI3.1/components/provenance + real route inventory | PASS19 operations |
| Existing infrastructure templates,12 variants/security contracts/CA hash | PASS142 tests; no AWS calls |
| Existing reviewer Node protocol tests | PASS43, zero skips |
| Composer audit --locked | PASS, no security advisories |
| Finance focused no-skip attempt | NOT ACCEPTED:76 tests/27 assertions/53 errors; PostgreSQL127.0.0.1:5432 unavailable |
| Full PHP no-skip attempt | NOT ACCEPTED:686 tests/949 assertions/385 errors/50 existing Redis skips; local PostgreSQL/Redis unavailable |
| Existing Playwright18 browser tests | BLOCKED: required Chromium executable absent in author runtime |
| Docker image checks | NOT RUN: Docker unavailable in author runtime |
| New actual HTTP response/Redis/runtime-role/locking cases | PENDING user's integration environment; included in mandatory focused/full suite |
| Remote CI | PENDING exact batch commit push and both jobs |

21 new feature/integration cases are supplied. New real Redis cases throw on
connection failure and never skip or replace Redis with a fake/array limiter.
Existing skipped integration cases in the unavailable author environment remain
reported above; their mandatory no-skip CI gate is preserved. No audit, money
command, idempotency, ledger or runtime privilege test was weakened.

Pint, PHPStan and schema checks do not establish SQL/function/trigger/runtime-role/
concurrency/HTTP correctness. Use the complete Windows verifier, share failures,
resolve them within BF2b1, then commit/push only after local success and require
both CI jobs before BF2b2. No automated delivery, recipient web UI, provider,
public staging or live-money readiness is claimed. AWS remains deferred.
