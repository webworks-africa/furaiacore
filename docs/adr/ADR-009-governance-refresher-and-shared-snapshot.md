# ADR-009: Governance refresher and shared snapshot

## Status

Accepted.

## Context

C3 introduced `AppConfigFlagSource`, which reads the money-writes
flag from AWS AppConfig on demand. ADR-007 recorded an explicit
limitation: `AppConfigFlagSource` provides an in-object cache only.
It does not provide a shared cache across PHP web workers or across
ECS tasks, and it does not poll on a timer. A freshly constructed
instance in a new worker starts with no validated value and must
obtain one before the gate will allow money writes.

That limitation has three operational consequences:

1. **Cold-start cost.** Every new PHP worker pays an AppConfig Data
   call on its first money-writes decision. In a task that scales
   up, that is one call per worker, each holding its own session
   token.
2. **Session fragmentation.** The AppConfig Data API is session-based.
   A rotating `NextPollConfigurationToken` is returned on each
   response and must be passed to the next call. With one session per
   worker, the token rotation is fragmented, and the upstream has no
   single well-behaved client.
3. **No polling.** The `NextPollIntervalInSeconds` the upstream
   advises cannot be honored by a pull-based source; the source only
   refreshes when a money-writes decision arrives.

C3.1 addresses all three.

## Decision

Introduce a supervised, long-lived refresher process that owns the
AppConfig session and publishes a validated snapshot to a shared
Redis store. Every API and worker process reads that store and never
calls AppConfig.

### The refresher

One `php artisan governance:refresh-flag` process runs under a
supervisor. It:

- Acquires a publication lease with a TTL.
- Owns one `AppConfigFlagSource` instance for its whole lifetime, so
  the rotating session token survives across refresh cycles.
- Calls `AppConfigFlagSource::refresh()` on the interval the upstream
  advises, or on the configured minimum, whichever is larger.
- Renews the lease before the synchronous upstream call and between sleep
  chunks. There is no independent renewal timer during that call. Startup
  validation requires a lease TTL above the configured worst-case refresh
  duration plus safety margin; atomic publication rejects a lost lease.
  Timeout bounds and takeover still require staging evidence.
- Publishes the validated snapshot to the shared store, atomically
  guarded by the lease token.
- On lease loss: stops polling and publishing as the active
  refresher, then enters a backed-off reacquire loop.
- On upstream failure: retries with exponential backoff up to 60
  seconds, without publishing anything.

Multiple instances may run. Only one is the active publisher at a
time. Others are standbys.

### The shared store

`RedisFlagSnapshotStore` holds two Redis keys: the snapshot and the
lease. Publication is atomic: a small Lua script checks that the
lease's current value equals the caller's token, and only writes the
snapshot if it does. That closes the race where a refresher loses
its lease while an AppConfig call is in flight and then tries to
publish a snapshot based on a session token it no longer
authoritatively owns. A refresher that gets a rejected publication
stops publishing.

The store's `current()` operation never throws. Any failure — the
key is missing, the value is malformed, Redis is unreachable —
returns `FlagSnapshot::unavailable()`, and the gate fails closed.

### The readers

`RedisBackedFlagSource` is bound as `FlagSource` in staging and
production. Its `snapshot()` reads the shared store; its `refresh()`
re-reads the shared store with a bounded timeout. It never calls
AppConfig. A `FlagSource` that called AppConfig from an API worker
would reintroduce exactly the per-worker session problem C3.1 exists
to eliminate.

The bounded read timeout is enforced by the Redis connection's
`read_timeout` key in `config/database.php`, not by a value on the
source. A config value on the source alone would not prevent a
blocking call from exceeding it.

### Freshness and the timestamp

`FlagSnapshot.refreshedAt` is the moment the value was last
*successfully validated* against the upstream source. An authenticated
`200 OK` with an empty `Configuration` payload is a successful
validation and advances `refreshedAt`. This is the rule ADR-007
already established; C3.1 preserves it across the shared store.

The 90-second freshness bound is enforced by
`DefaultMoneyWritesGate::check()` when it reads the snapshot.
`FlagSnapshot::isWithinMaxAge()` returns false for a snapshot whose
`refreshedAt` is older than the bound **and** for a snapshot whose
`refreshedAt` is in the future relative to the reader's clock.

### Clock skew

The refresher and the readers have independent clocks. The only
defense the code can offer is asymmetric and it is what the reader
implements: **a snapshot whose `refreshedAt` is in the future
relative to the reader's clock is treated as stale, not fresh.**
That is the conservative direction; it fails closed.

What the code cannot do is detect that the refresher's clock is
wrong. Comparing a published timestamp against the refresher's own
clock tells you nothing, because both sides move together. The
refresher logs a warning when it publishes a snapshot whose
`refreshedAt` is more than `governance.refresher.clock_skew_tolerance_seconds`
ahead of its own clock, but that warning only catches a scenario
where the timestamp was somehow set inconsistently; it does not
verify the clock.

Clock synchronization is therefore an operational dependency, not
something the code solves. In ECS, all task definitions must
resolve time from the same NTP source, which is the AWS default.
The ADR records this and the corresponding operational runbook
requirement: an alert on repeated
`governance.refresher.timestamp_in_future` log lines, and a
documented procedure for checking NTP health on the task instances
if that alert fires.

### Adherence to the advised poll interval

The refresher sleeps for `max(advised_interval, min_poll_seconds)`.
It never polls earlier than the advised interval, even when the
advised interval is longer than the freshness bound.

If the advised interval cannot maintain the 90-second freshness
bound, the refresher emits a `critical` log line
(`governance.refresher.advised_interval_exceeds_freshness`) and
sleeps the advised interval anyway. The snapshot ages out, and
money writes fail closed during the gap. Polling earlier would
violate the upstream's advice; the correct response to a mismatch
between upstream advice and local freshness policy is to fail
closed and alert, not to over-poll.

The condition can arise after startup, from an AppConfig
configuration change, so it is checked after every refresh cycle,
not only at startup.

### Cold start and outages

If the shared store is empty — for example, after a Redis flush —
`RedisBackedFlagSource::snapshot()` returns unavailable, and money
writes fail closed until the refresher repopulates the snapshot.
That window is bounded by one successful upstream refresh. The
alternative, letting API workers fall back to a direct AppConfig
call, would reintroduce the per-worker session problem.

If Redis is down, the store returns unavailable on both reads and
writes. Readers fail closed immediately. The refresher keeps
retrying, and when Redis recovers, the next successful upstream
refresh republishes.

If AppConfig is down, the refresher's retries fail, nothing is
published, and the snapshot ages out after 90 seconds, at which
point readers fail closed. When AppConfig recovers, the refresher
republishes, and readers resume.

If the active refresher dies, a standby takes over after the lease
TTL expires (90 seconds by default). During that window, the
snapshot ages out and readers fail closed. The takeover does not
require operator action.

### Code complete versus operationally complete

This batch marks C3.1 **code complete** after the tests pass. It
marks C3.1 **operationally complete** only after C4 runs the
refresher and Redis in staging and exercises, in that environment:

- Refresher restart and standby takeover.
- Redis outage and recovery.
- AppConfig outage and recovery.
- The observed behavior of money writes during each of the above,
  confirming that they failed closed and then resumed.

Code-complete status is a statement about the repository. Operational
status is a statement about the deployment. They are not the same,
and the ROADMAP records them separately.

### The AppConfig Agent, considered and deferred

AWS's recommended caching and polling pattern is the AppConfig
Agent, a sidecar that polls the upstream and exposes the current
configuration on a local HTTP endpoint. It was considered and
deferred for two reasons:

1. **No verified upstream validation evidence.** A successful
   response from the agent's local cache does not, by itself, prove
   when AppConfig last validated the value. The agent's local HTTP
   response time is the time of the local read, not the time of the
   upstream validation, and treating it as the 90-second freshness
   timestamp would mean the freshness bound is measured against the
   agent, not against AppConfig. That is a different guarantee than
   the one this repository holds itself to.

2. **Deployment dependency.** The agent runs as a sidecar in the ECS
   task definition, which C4 defines. Using it would leave C3.1
   half-complete until C4 exists.

The agent remains a valid pattern for a future ADR if a way to
obtain verified upstream validation evidence through it is found.

## Consequences

- One process owns the AppConfig session, so the rotating token is
  held by a single well-behaved client and the upstream sees one
  polling client rather than one per worker.
- The API and worker processes read a shared snapshot and never
  call AppConfig, so cold starts do not pay an upstream call.
- The freshness bound is enforced by the gate against the timestamp
  of successful upstream validation, including an authenticated
  unchanged response.
- A Redis flush, a Redis outage, an AppConfig outage, or a refresher
  death all fail closed. Each has a distinct recovery path, and each
  is tested.
- Clock synchronization across processes is a documented operational
  dependency. The reader's future-timestamp rejection is the
  code-side defense; it is asymmetric and it fails closed.
- C3.1 code is complete when its tests pass. C3.1 is operationally
  complete when C4 has exercised it in staging. The two statuses are
  recorded separately in the ROADMAP.

  ## Amendment: timeout bound and lease safety

The first version of the refresher assumed the AWS SDK bounded a
refresh call at some fixed default and did not configure the bound
explicitly. That was wrong. The SDK's `max_attempts` default is 3,
its retry delay uses exponential backoff with jitter, and the
underlying HTTP handler's timeout default is 0 (no timeout) unless
the client is configured with one. A refresh call could therefore
have taken far longer than the lease TTL, and the "lease cannot
expire during a refresh" invariant would have been false.

The refresher now:

- Configures the AppConfig client with an explicit per-request
  timeout (`governance.appconfig.refresh_timeout_seconds`, default
  10), an explicit connect timeout
  (`governance.appconfig.connect_timeout_seconds`, default 3), and an
  explicit retry limit (`governance.appconfig.max_attempts`, default
  1). `max_attempts = 1` disables SDK-level retries entirely; the
  refresher's own loop is the only retry mechanism.
- Computes the maximum total refresh duration from those values: a
  refresh is one session start plus one get, plus one more of each on
  a rejected token, and each logical call is bounded by
  `max_attempts × (refresh_timeout + connect_timeout)`. With the
  defaults that is 52 seconds.
- Refuses to start unless `lease_ttl_seconds` strictly exceeds that
  maximum plus `lease_safety_margin_seconds`. With the defaults (90,
  52, 10) the invariant is 90 > 62, which passes with 28 seconds of
  headroom.

**The atomic lease-token check on publication remains in place and
is independent of the bound.** The bound exists so that under normal
operation the lease does not expire mid-call and cause needless
publication rejections. The atomic check is the actual safety: a
refresher whose token no longer matches the store's lease cannot
publish, regardless of how long its call took, whether the bound was
correct, or whether the process paused. The two are defense in
depth, and neither replaces the other.

**The coverage we do not have.** The test
`test_slow_refresh_under_a_short_lease_cannot_publish_and_standby_takes_over`
was removed. It was named for the "a refresh takes longer than the
lease" case but did not exercise it: it constructed the refresher
with a lease TTL long enough to pass the startup guard and then
manually shortened the store's lease, which caused the refresher to
sit in the acquire-retry loop rather than run a refresh whose
duration exceeded the lease. A passing test that exercises the wrong
path is misleading evidence, and it was removed rather than kept.

The deterministic coverage for the safety property is
`test_mid_run_takeover_rejects_the_old_token_and_the_new_owner_value_remains`,
which runs a 3-second refresh, performs a takeover from inside the
refresh call, and asserts that the refresher's stale token is
rejected at publication and the new owner's value remains in the
store. That test exercises the atomic guard, which is the property
that matters. The startup guard is covered by
`test_refresher_refuses_to_start_when_lease_ttl_is_too_short` and
`test_refresher_starts_when_lease_ttl_satisfies_the_bound`.


## Amendment: future-dated snapshot rejection

The "Clock skew" section above states that "a snapshot whose
`refreshedAt` is in the future relative to the reader's clock is
treated as stale, not fresh." That was the intended behavior, but the
first implementation did not have it. `FlagSnapshot::ageSeconds()`
clamped a negative age to zero, so a future-dated snapshot had age
zero, passed the `<= maxAgeSeconds` check, and was treated as fresh.
A reader whose clock was behind the refresher's would have allowed
money writes on a snapshot it could not actually validate.

The gap was caught by
`test_reader_fails_closed_when_snapshot_is_future_dated` on the first
CI run against a real Redis. The test was written before the fix, and
it failed on the first run that had a real store to exercise. That is
the test suite doing what it exists to do: proving a property the ADR
asserts and the code did not have.

The fix is an explicit check in `FlagSnapshot::isWithinMaxAge()`:
a snapshot whose `refreshedAt` is greater than the caller's `$now` is
not authorization, regardless of its value. The reader fails closed.
The `ageSeconds()` clamp is retained, because age is still meaningful
as a non-negative quantity for logging and for the primary freshness
bound; the future-timestamp check is separate and comes first.

The batch history reflects this and four other defects found by the
tests after the initial C3.1 commit. Each was a real defect in the
implementation, not in the design, and each was caught before the
batch closed. The ADR describes the intended behavior; the commit
history describes what it took to make the code match it.

## Amendment: strict shared-snapshot record validation (batch 01)

The Redis reader must require all four fields emitted by publication:
`key`, `value`, `available`, and `refreshed_at`. The key must exactly match
the requested flag; value must be the string `0` or `1`; available must
be the string `1`; the timestamp must be a canonical non-negative decimal
integer representable by PHP without overflow. Missing or malformed fields
return an unavailable snapshot rather than receiving defaults.

HGETALL must return an associative array, as supplied by the supported
phpredis connection. Future timestamps and snapshots older than 90 seconds
remain rejected by the gate. A reader never rewrites the validation time.
No changes are made to publication Lua, lease ownership, or FINAL replay.

Real Redis regression tests cover invalid records and valid true/false
records. Lease release is asserted through EXISTS rather than the client's
GET missing-key return convention. The bundled CI log used false where the
old assertion expected null; the user's Windows run did not reproduce it.

Status: implementation prepared; acceptance tests and CI pending. The user
verified the preceding baseline locally on 2026-09-30: 244 tests, 767
assertions, no skips; Pint and PHPStan passed. This evidence does not establish
staging verification, operational completion, or live-money readiness.


## Single refresh correction (ADR-021)

--once now uses a bounded single attempt rather than supplying an immediately
true stop callback. It publishes once or returns failure, without waiting on a
contended lease or sleeping for polling/backoff. The long-lived loop is unchanged.
No claim of staging completion follows from this repair.
