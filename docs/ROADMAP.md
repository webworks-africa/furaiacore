# Furaia roadmap

This file tracks the operational R1 backlog and the C-series
deployment work. It is the entry point for anyone resuming work on
this repository. Update it whenever a batch is completed.

## Completed

### Synthetic money-processing core
- Ledger with `post_journal` as the only money-write gateway.
- L01–L05 invariants.
- Internal transfer, collection, payout with idempotency and typed
  errors.
- Holds with UNKNOWN-aware expiry.
- Fake rail adapter with HMAC callbacks.
- Outbox at-least-once with inbox dedup and dead-letter.
- Immutable audit hash chain.
- Reconciliation engine, exceptions, runner, daily equation.
- Sandbox identity with ownership enforcement.
- Staff permission model with roles, grants, separation-of-duties.
- Maker-checker with frozen payloads and guarded execution.
- Reconciliation exception resolution via maker-checker.
- PT-15 manual adjustment with approved templates.
- Customer onboarding, synthetic KYC, account opening with product
  policy registry.
- Manual KYC state transitions via maker-checker.
- HTTP hygiene: X-Request-Id, rate-limit headers (advisory), uniform
  error envelope.

### Deployment governance
- C1: MoneyWritesGate contract, local config source, gate tests.
  Committed.
- C2: money-writes gate wired into money commands. Every money
  command consults the gate as its first in-transaction step:
  internal transfer, payout, collection, PT-15 execute. FINAL
  idempotency claims replay without consulting the gate. A denied
  new request rolls back with no claim committed and no key
  consumed. A PT-15 execution blocked by the gate is recorded as
  `MakerCheckerExecutionState::BLOCKED`, retryable, with no journal,
  by way of a new `BLOCKED` state added to `maker_checker_executions`
  in migration `2026_09_28_000002_add_blocked_state_to_maker_checker_executions`.
  KYC transitions and reconciliation resolution remain available while
  money writes are disabled. Committed.
- C3: AWS AppConfig flag source for the money-writes gate. Adds
  `aws/aws-sdk-php` pinned at `3.372.0`. `AppConfigClient` contract in
  the domain layer; `AwsSdkAppConfigDataClient` in
  `Infrastructure\Governance` is the only class that imports the AWS
  SDK. `AppConfigFlagSource` implements `FlagSource` with on-demand
  refresh and fail-closed behavior. See ADR-007. Committed.

## Not started

### C3.1 — AppConfig polling and shared cache
Not started. Depends on the C3 adapter. Two options, not yet chosen:

- A scheduled `php artisan governance:refresh-flag` command with a
  shared bounded cache (Redis or the database), or
- The AppConfig Agent sidecar with a local HTTP endpoint, which the
  `AppConfigClient` implementation would read from instead of calling
  the AppConfig Data API directly.

Until one of those lands, `AppConfigFlagSource` provides on-demand
refresh with an in-object cache only. It does not provide a shared
cache across PHP web workers or across ECS tasks, and a fresh worker
starts with no validated value. See ADR-007, "What this ADR does not
cover."

### Cleanup: remove the vestigial User model

`App\Models\User`, the `users` table, the `UserFactory`, and the
`config/auth.php` binding that points at them are inherited from the
Laravel skeleton and are not used. The repo's authentication
boundaries are `SandboxAuthMiddleware` and `StaffAuthMiddleware`,
neither of which uses Laravel's auth guard.

Not urgent. The advisory triage in ADR-008 does not depend on this
cleanup. Schedule when there is a clear reason to, or when the
Sanctum middleware registration is reworked.

### C4 — AWS deployment controls and staff identity
Scope (each sub-item is its own batch and its own ADR):
- ECS Fargate task definitions for API and workers with
  least-privilege task roles.
- RDS PostgreSQL in af-south-1.
- Secrets Manager bindings.
- KMS envelope encryption for sensitive columns and provider
  secrets.
- Amazon Cognito staff user pool (OIDC, passkeys with user
  verification). Replace `StaffAuthMiddleware` to resolve a
  `StaffPrincipal` from Cognito. Map Cognito subject to the existing
  staff permission model. Token groups alone must never authorize
  money actions.
- Two-person approval for AppConfig changes: IAM separation between
  config authors and config deployers, or AWS Change Manager in
  front.

### Laravel framework advisory triage
Completed. See ADR-008.

Three advisories against `laravel/framework` v11.56.1 are triaged as
not reachable from current application code, with a recorded
uncertainty on the email advisory. `composer audit` runs non-blocking
in CI. The Laravel 12 upgrade is scheduled before operational
deployment; an end-of-life framework is a standing risk independent
of whether any one advisory is currently reachable.

Full reachability investigation, owner, and review date are in
ADR-008.

### Testing discipline for guards and fail-closed branches
Not started. Applies to all future batches.

Every guard has a positive test (fires when it should) and a negative
test (does not fire when it should not). Every branch that fails
closed is exercised in both directions.

### Operational R1 hardening
- Rate-limit enforcement behind the advisory headers.
- DR and backup exercises against RPO 5 min / RTO 2 h.
- Operations console, read-only first.
- Alarm and monitoring on repeated `MONEY_WRITES_GATE_UNAVAILABLE`
  outcomes from the money-writes gate.

## External gates

Not engineering tasks. Blocked until decided:

- G01: issuer/sponsor structure.
- G02: e-money issuance, safeguarding, settlement ownership,
  accounting.
- Real KYC provider selection and contract.
- Real rail provider selection and contract certification.
- Live-money readiness evidence per Chapter 12 of the engineering
  specification.