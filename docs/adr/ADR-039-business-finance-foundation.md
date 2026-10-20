# ADR-039 — Sandbox Business Finance boundary and exact document calculations

Status: BF1 prepared; user local and CI acceptance pending. AWS deferred.

## Decision

Add Domain/BusinessFinance inside the Laravel modular backend. Use existing
SandboxPrincipal, currency registry, IdempotencyStore and AuditSink contracts.
Collections/ledger, outbox/inbox and maker-checker stay authoritative for their
existing responsibilities. No document activity posts a journal or changes a
balance, and invoice allocation must never repost a collection in later batches.

Business identity/membership/explicit current permissions/approved receiving-account
associations are provisioned by reviewed operators. No customer can promote a
personal identity, auto-link another business or grant themselves finance access.
Scope includes tenant, legal entity, business and owner/member customer identities.
Application services enforce scope and current state even when invoked without
HTTP. The module is sandbox-only; no partner/public/staff authorization shortcut.

Runtime is SELECT-only on boundary/approval tables. Lock-only SECURITY DEFINER
functions, fixed search_path and PUBLIC EXECUTE revoked, retain shared row locks
through the authorized transaction without granting membership UPDATE to runtime.
Runtime gets only content/version/archive UPDATE columns for mutable BF1 tables.
This matches the existing locked-role approach without expanding money privileges.
Busy/serialization/deadlock SQL states roll back and return a retryable domain 503;
per-statement lock waits are bounded to 3 seconds, prior session setting restored.

Settings/contact mutations require existing transactional idempotency and optimistic
version checks. Fingerprints sort object keys, preserve lists and normalize UUID
scope case. Current authorization precedes replay; grant revocation denies private
historical response retrieval. Sensitive audit contains IDs/actions/version only.
Contacts archive instead of delete. Nonmonetary features remain usable when money
writes are disabled/unavailable. Actual future initiation/refund uses existing gate
and FINAL-replay/new-key semantics, not a duplicate money gateway.

Exact calculation version BF1-HALF-UP-LINE-v1 uses the already installed/locked
Brick Math library. Integer minor-unit strings, decimal quantity/percentage strings
up to six fractional places, enabled registry currency/exponent, no float/FX. Round
per-line gross, discount and exclusive tax HALF_UP to integer minor units, then sum
rounded values. Bounds and worked example are in business-finance/implementation-plan.md.
Configurable tax identifiers/rates are descriptive and do not certify tax compliance.

Future immutable quote/invoice revisions snapshot inputs, seller/buyer, currency
exponent, calculation version and outputs. Invoice document status is separate from
collection status. Acceptance targets an exact revision. Credits do not move money;
refunds are separate controlled operations. Public links later require high-entropy
hash-only tokens, redaction and enforced rate limits before activation.

## Consequences / acceptance

BF1 has seven OpenAPI-described sandbox operations. No public checkout, issued
invoice/PDF, notification delivery, partner scope, staff oversight or real rail/KYC
integration is claimed. BF2 conversion waits for working invoice issuance in BF3.
Current missing staff APIs, enforced limiter, scheduling/recovery/monitoring and
frontend workflow mapping remain in the backend roadmap; AWS is deferred, not the
only outstanding item. Contracts and tests ship with code/grants/migration together.

Acceptance requires exact arithmetic boundaries, cross-tenant/business/current-grant
and receiving-account denial, archive/history, version/fingerprint conflicts,
transaction rollback, real furaia_app permissions and actual two-session locking.
Official OpenAPI document/component/route and actual response validation are required.
Focused tests then Pint/PHPStan, full no-skip suite with real Redis, dependency
checks and both existing CI jobs must pass before advancing. Preparation environment
blockers are reported; they are not local/CI acceptance or staging evidence.
