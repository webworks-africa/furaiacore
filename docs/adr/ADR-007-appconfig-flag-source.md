# ADR-007: AppConfig flag source for the money-writes gate

## Status

Accepted.

## Context

The money-writes gate (`Domain\Governance\Contracts\MoneyWritesGate`)
decides whether new money commands are allowed. It reads a single
boolean flag, `furaia.money_writes_enabled`, from a `FlagSource`.

C1 shipped the gate contract and a local `ConfigFileFlagSource` that
reads the flag from `config/governance.php`. That is adequate for
local development and testing, and inadequate for staging and
production, for three reasons:

1. **The flag must be changeable without a deployment.** Disabling
   money writes in an incident is an operational action. Editing a
   config file and shipping a release to disable writes is the wrong
   shape: it is slow, it leaves the flag value in the release artifact
   rather than in the operational plane, and it means the person who
   disables writes and the person who reviews the release are not the
   same control.

2. **The flag must be readable by every worker that might execute a
   money command.** API tasks and worker tasks both consult the gate.
   A local file on one task is not authoritative for another.

3. **The flag's freshness must be bounded.** A cached `true` whose age
   exceeds the configured maximum is not authorization. This is the
   rule the gate already enforces; the source must provide the
   timestamp from which age is measured.

C2 wired the gate into every money command: internal transfer, payout,
collection, and PT-15 adjustment execution. With C2 landed, the
`FlagSource` binding is the only remaining piece of the governance
path that is not production-shaped.

## Decision

Introduce an AWS AppConfig source for the money-writes flag, via the
AppConfig Data API.

### Dependency

Add `aws/aws-sdk-php` to `composer.json`, pinned at an exact version
(`3.372.0` at the time of this ADR, chosen above the affected range of
two open advisories against earlier 3.x releases). The pin is exact,
not a caret, so that every SDK upgrade is a deliberate reviewed change
rather than an incidental `composer update`. A future advisory against
the pinned version surfaces through `composer audit` and must be
resolved by an explicit floor change.

The SDK is confined to a single class,
`Infrastructure\Governance\AwsSdkAppConfigDataClient`, which implements
`Domain\Governance\Contracts\AppConfigClient`. No class under
`Domain\` imports anything from the `Aws\` namespace. `AppConfigClient`
is the injection seam: it exists so the domain layer is independent of
the SDK, and so `AppConfigFlagSource` can be tested with a fake client
and make no AWS calls.

### Hand-rolled SigV4 was considered and rejected

Implementing the AppConfig Data HTTP protocol directly, including
SigV4 request signing, was considered as a way to avoid the SDK
dependency. It was rejected. A system that moves money does not
hand-roll request signing. The SDK is the correct dependency; the
repository manages its version and does not replace it.

### Freshness and fail-closed behavior

`AppConfigFlagSource` implements the existing `FlagSource` contract:

- `snapshot()` returns the last known snapshot without contacting
  the upstream source, and never throws.
- `refresh()` attempts a synchronous refresh. On success it returns
  the new snapshot. On any failure it throws
  `MoneyWritesGateUnavailableException`.
- `FlagSnapshot::refreshedAt` is the moment the value was last
  *successfully validated* with the authoritative upstream source.
  It is not the moment of the last non-empty payload.

An authenticated, successful AppConfig Data response with an empty
configuration payload means the previously fetched configuration is
still current. This is not a failure. It is a successful validation,
and the adapter advances `refreshedAt` for an already-validated
value. Without this rule an unchanged flag would become stale after
the maximum snapshot age despite successful upstream checks, and
money writes would remain disabled.

If no validated value is held and the upstream returns an empty
payload, the adapter returns the unavailable snapshot rather than
throwing. The upstream is reachable and the session is valid; the
correct outcome is "no fresh snapshot exists," not "upstream is
unavailable." `DefaultMoneyWritesGate` is the layer that decides
fail-closed when the snapshot is unusable. It does so by returning
`GateDecision::unavailable(...)`, which the HTTP layer maps to
`503 MONEY_WRITES_GATE_UNAVAILABLE`.

Any thrown error from the client — transport, authentication,
malformed response, session that could not be re-established, decode
failure — propagates as `MoneyWritesGateUnavailableException`. On
such an error the adapter does not change its cached value and does
not advance `refreshedAt`.

### Credentials

The AWS SDK resolves credentials from its default provider chain. In
ECS that is the task role, obtained through the container credential
endpoint. No access key, secret access key, session token, or role
name is configured in this repository, and there is no code path that
would accept one. Rotating credentials, scoping the task role, and
auditing its permissions are deployment concerns, not application
concerns.

### Configuration

`config/governance.php` carries an `appconfig` block with the
application name, environment, profile, flag key, region, poll
interval, and maximum snapshot age. The maximum snapshot age is the
single authoritative value; `governance.money_writes_max_age_seconds`
and `governance.appconfig.max_snapshot_age_seconds` read from the same
environment variable and cannot drift.

`APPCONFIG_ENVIRONMENT` selects the AppConfig environment. When
`APP_ENV` is `production`, `APPCONFIG_ENVIRONMENT` must be
`production`. The service provider refuses to start otherwise, so a
production deployment cannot silently read the staging flag.

### What this ADR does not cover

- **Background polling.** This ADR covers on-demand refresh only.
  `AppConfigFlagSource` provides an in-object cache; it does not
  provide a shared cache across PHP web workers or across ECS tasks,
  and it does not poll on a timer. A newly constructed instance in a
  fresh worker starts with no validated value and must obtain one
  before the gate will allow money writes. Background polling, a
  shared bounded cache, or the AppConfig Agent belong to C3.1/C4.

- **Cross-worker cache semantics.** No claim is made here that the
  in-object cache is shared, coherent, or bounded across processes.
  It is not. A stale value in one worker is not visible to another
  worker, and the freshness bound is enforced per worker.

- **Two-person approval for configuration changes.** AppConfig
  configuration changes are not gated by two-person approval in this
  batch. IAM separation between config authors and config deployers,
  or AWS Change Manager in front of the configuration profile, belongs
  to C4.

- **Alarm and monitoring.** No CloudWatch alarm, no gate-decision
  metric, and no alerting on repeated
  `MONEY_WRITES_GATE_UNAVAILABLE` outcomes is defined here. That is
  operational hardening and belongs to a later batch.

## Consequences

- The money-writes flag is changeable in the operational plane without
  a deployment, and its freshness is bounded.
- The gate fails closed when the source is unreachable, unauthenticated,
  malformed, or too stale.
- The AWS SDK is a production dependency of a money-handling system.
  Its version is pinned and its upgrade path is reviewed. Its two open
  advisories at the pinned version, present when this ADR was written,
  must be resolved by raising the floor and re-auditing.
- `AppConfigFlagSource` is correct for on-demand refresh and is not
  claimed to be production-complete. A production deployment that
  relies on the gate will pay an AppConfig Data call on the money
  command path until C3.1 or the AppConfig Agent lands.
- The `laravel/framework` advisories present in the repository are not
  addressed by this ADR and are not in scope. They are tracked in
  `docs/ROADMAP.md` under "Laravel framework advisory triage.
  
  
## Amendment: retry-time token rejection

The first version of `AwsSdkAppConfigDataClient` did not wrap failures on
the retry that follows a rejected configuration token. The retry call sat
outside the enclosing try/catch, so a second `BadRequestException` on the
retry — or any other exception raised by the retry — propagated out of
`AppConfigClient::fetch()` as a raw `Aws\Exception\AwsException`. That
violated the failure contract this ADR documents:

- `AppConfigClient` implementations must surface every failure as
  `MoneyWritesGateUnavailableException`.
- `FlagSource` implementations must surface every failure as
  `MoneyWritesGateUnavailableException`.

The gate did still fail closed, because `DefaultMoneyWritesGate::check()`
catches `\Throwable` around the refresh call and returns
`GateDecision::unavailable(...)`. But the fail-closed behavior depended on
that catch rather than on the adapter honoring its own contract, and a
future narrowing of that catch to only `MoneyWritesGateUnavailableException`
would have turned the path into a fail-open.

The fix wraps the retry in its own try/catch and surfaces every retry
failure as `MoneyWritesGateUnavailableException`. The retry is attempted
exactly once. A companion test in `MoneyWritesGateTest` documents the
safety net by asserting that the gate fails closed when a `FlagSource`
throws a raw exception that is not `MoneyWritesGateUnavailableException`.

This amendment exists because the defect was found by the C3 test batch,
not before it. The lesson recorded in the ROADMAP under "Testing discipline
for guards and fail-closed branches" is that every branch that fails closed
must be exercised in both directions; this path was not, and the omission
is why the defect was not caught in the C3 batch itself.  

## Amendment: AwsAppConfigDataApi seam and the AwsException import

The first version of `AwsSdkAppConfigDataClient` depended directly on
the AWS SDK client class, `Aws\AppConfigData\AppConfigDataClient`. That
made the class untestable without mocking a concrete SDK class. The
repository's convention for every other test double is a hand-written
fake implementing an interface; the Mockery-of-a-concrete-class pattern
that this required was unique to this file and did not satisfy PHPStan
at level 8 without workarounds that obscured the failure paths.

The adapter now depends on `Infrastructure\Governance\Contracts\AwsAppConfigDataApi`,
a two-method interface that mirrors the subset of the AppConfig Data
API this repository uses. `SdkAppConfigDataApi` implements the
interface by delegating to the SDK and is the only class in the
repository that constructs or references the SDK client. The service
provider wraps the SDK client in `SdkAppConfigDataApi` at the one
binding site.

The adapter still imports `Aws\Exception\AwsException`. That is
deliberate. The adapter must distinguish a rejected configuration token
from other AWS failures, and the only way to do that is to catch the
SDK's exception type and inspect its error code. `AwsException` is a
value type that carries an error code; it is not a client. It is the
one SDK import the adapter retains, and the class docblock says so.

The alternative — moving error classification behind the interface via
a repository-defined exception hierarchy — was considered and rejected
for this batch. It would add a translation layer whose only purpose is
to remove one import, and it would make the failure path harder to
reason about rather than easier.
  "