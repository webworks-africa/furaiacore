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
  BLOCKED, retryable, with no journal. KYC transitions and
  reconciliation resolution remain available while money writes
  are disabled. Committed.

## Not started

### C3 — AWS AppConfig adapter
Scope: implement `FlagSource` against AWS AppConfig. No changes to
the gate contract, no changes to C1 or C2 code. The AppConfig adapter
polls every 30 seconds, caches with a receipt timestamp, and exposes
the value plus age. A failed refresh throws
MoneyWritesGateUnavailableException, so the gate fails closed.

Names, already decided:
- AppConfig application: `furaia`
- Environments: `staging`, `production`
- Configuration profile: `monetary-flags`
- Flag key: `furaia.money_writes_enabled`
- Maximum snapshot age: 90 seconds

Do not add ECS, RDS, KMS, or Cognito code in C3. C3 is a single
adapter file plus a config binding plus tests.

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

### Operational R1 hardening
- Rate-limit enforcement behind the advisory headers.
- DR and backup exercises against RPO 5 min / RTO 2 h.
- Operations console, read-only first.

## External gates

Not engineering tasks. Blocked until decided:

- G01: issuer/sponsor structure.
- G02: e-money issuance, safeguarding, settlement ownership,
  accounting.
- Real KYC provider selection and contract.
- Real rail provider selection and contract certification.
- Live-money readiness evidence per Chapter 12 of the engineering
  specification.