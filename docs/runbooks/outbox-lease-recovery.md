# Outbox lease recovery

## Safe change order

This batch passed local and CI acceptance; it is not authorization to deploy staging.
Use a disposable local PostgreSQL test database for acceptance; test migrations
rebuild tables. Do not run the suite against a shared or production database.

1. Before a later authorized deployment, stop every old outbox worker and wait
   for in-flight consumers to finish. Record any unresolved provider outcomes.
2. Take the required database backup and inspect LEASED rows and attempts. Old
   both-null leases are intentionally eligible for recovery by the new worker.
3. As the migrator, run `php artisan migrate --force` with the new code present.
   Reapply runtime grants according to the existing provisioning runbook if
   needed; this change adds no new runtime privileges.
4. Configure OUTBOX_LEASE_SECONDS (default 300) above the measured, bounded maximum
   consumer duration plus safety margin. Audit HTTP/provider timeout and retry
   settings. Longer durations delay recovery; shorter ones increase overlap.
5. Run required checks and review dead letters. Start only the new worker version
   after explicit deployment authorization. Never mix old and new workers.
6. Verify runtime role, due-row dispatch, current leases, expired-row recovery and
   stale-owner fencing in staging. Record observed times, tokens, attempts and
   consumer outcomes without exposing payload secrets.

For local application use outside tests, `php artisan migrate` applies the new
columns; it is not needed before the test suite's own database migrations.
Do not manually run outbox-publish as a probe: it invokes configured consumers.

## Evidence to collect in staging later

- Terminate a worker after its claim commits, prove the row remains LEASED until
  expiry, then a new token holder recovers it and increments attempts.
- Prove an active lease is not stolen and two workers do not wait on a locked
  eligible row. Bound all drills and clean up test events deliberately.
- Let a deliberately bounded slow synthetic consumer outlast a test lease;
  verify old completion cannot overwrite the replacement's state. Consumer
  effects must deduplicate independently; outbox fencing is not exactly once.
- Exhaust retries/claims and confirm dead-letter visibility and manual review.
- ADR-023 prepares rail committed-inbox recovery under declared idempotency and
  retention guarantees; its local/CI acceptance remains pending. Separately test
  it with recorded provider evidence and bounded process-kill drills. Successful
  generic outbox recovery does not establish provider outcome safety.

No real-money traffic, provider sends or external-account changes are authorized
by this runbook. Preserve customer FINAL replay and all gate freshness rules.

## Diagnosis and rollback

Inspect id, status, attempts, available_at, lease_token, lease_expires_at and
published_at. Use database clock for expiry comparison. A zero dispatch count can
mean no eligible rows, locked rows skipped, exhausted rows dead-lettered, expired
pre-dispatch ownership or a consumer failure; it is not a service-health proof.

Report consumer errors remain visible. Do not clear inbox claims or reset attempts
blindly. Recovering an outbox row alone cannot resolve uncertain rail outcomes. ADR-023
prepares bounded SUBMITTING retry but denies unsupported/expired guarantees;
UNKNOWN requires separate outcome handling through the rail runbook.

Before rollback stop all workers and resolve/reconcile in-flight consumer outcomes.
The migration down removes ownership data; old code again lacks expiry recovery.
Do not downgrade with active consumers or pretend dropping columns preserves safety.
