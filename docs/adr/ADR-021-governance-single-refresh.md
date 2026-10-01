# ADR-021: Bounded governance single refresh

Date: 2026-10-01
Status: Accepted; locally and CI verified; staging pending

## Problem and decision

The command passed `$once || $stopRequested` to the worker stop predicate.
For --once this is true before acquisition: the command returned success without
acquiring a lease, fetching AppConfig or publishing a shared snapshot.

Introduce GovernanceRefresher::runOnce. Validate existing configuration, generate
one token, attempt one lease acquisition and renew it before one source refresh.
Require available data and a successful token-guarded put. Release the acquired
token in finally, on success and failure. Do not release another holder on an
acquisition failure. Busy/lost lease, upstream exception, unavailable snapshot
or rejected publication throws; the command catches and exits 1. A valid false
flag can publish and returns 0. No polling/backoff sleeps, reacquisition or
refresher retries occur. The source retains its configured bounded SDK behavior.

The existing supervised run loop remains unchanged. Reset the command stop flag
at entry so reuse of the command object does not inherit an earlier signal.
Documentation is corrected: lease renewal is synchronous before refresh and
between sleep chunks, not concurrent with the upstream call. Configured timeouts
and safety margin support the lease duration; the atomic write remains the
ownership guard. Reader rejection of unavailable, stale or future data, including
the 90-second bound, is unchanged. Publication success is not a gate-allow result.

## Tests and acceptance

Eight command tests bind the actual refresher with mocked upstream/store:
enabled and disabled publication, held lease, renewal loss, upstream exception,
unavailable snapshot, rejected publication and invalid startup configuration.
Mocks verify exact calls, matching lease tokens, zero polling advice/cache reads,
no sleep and release behavior. These tests invoke the Artisan --once path.

Three additional mandatory real Redis tests verify publication/release, existing
holder preservation and token replacement during refresh. Replacement uses an
explicit deletion/reacquisition to model loss without timing sleeps; it proves
the ownership guard, not natural TTL expiry. Existing Redis expiry/takeover tests
remain unchanged and required. Rejected writes retain an old stale snapshot
whose reader freshness check still fails; cleanup cannot delete the new holder.
Local skips must be reported and CI --fail-on-skipped remains mandatory.

Run focused tests, governance, Pint, PHPStan, the full suite, dependency audit,
diff checks and both CI jobs. No suppressed errors or weakened assertions.

## Preparation evidence and operational limits

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 preparation runtime.
Focused PHPUnit failed before test execution with the existing
AssertionSucceededSubscriber bootstrap error. No passing test count is claimed.
Windows PHP 8.2 tests and CI provide acceptance evidence.

Do not schedule repeated --once processes as a replacement for the supervised
worker: each loses its AppConfig session and cannot honor polling advice across
processes. Exit 0 proves the store accepted publication; it does not prove a
fresh reader, money-write enablement or ongoing worker progress. Release is best
effort according to the store contract; TTL still handles failed cleanup.
Staging outage, natural expiry/takeover, recovery and actual SNS delivery with
confirmed email subscription remain pending. No AWS calls, resources, deployment,
notifications or live-money enablement are performed by preparing this batch.
Outbox/rail crash recovery, audit serialization, staff identity and AppConfig
approval controls remain separate outstanding work.


## Local and CI acceptance

On 2026-10-01, local acceptance passed: focused 15 tests / 96 assertions;
governance 158 / 521; full suite 403 / 2,366, no skips. Pint (340 files),
PHPStan, dependency audit and diff checks passed. The user confirmed green CI.
This supersedes the preparation acceptance status; staging remains pending.
