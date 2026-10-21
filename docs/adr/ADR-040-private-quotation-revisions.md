# ADR-040: private quotation lifecycle and immutable issued revisions (BF2a)

2026-10-20. Prepared for local PostgreSQL/Redis and mandatory CI. AWS deferred.

## Decision and batch boundary

BF1 user acceptance: 41 focused tests/188 assertions, full 651/4159, all existing
validators, container/browser checks and both CI jobs confirmed green. Reuse its
business/member locks, calculator, error envelopes, request IDs and existing
IdempotencyStore/AuditSink. No ledger, rail, provider, staff or identity redesign.

Split BF2 into BF2a private lifecycle and BF2b recipient capabilities/acceptance.
BF2b must implement enforced public rate limits and amend ADR-004 before exposing
recipient routes. Accepted quotation conversion remains BF3 with invoices. No
placeholder sharing/acceptance/conversion endpoints are registered in BF2a.

## Model and lifecycle

- bf_quotes: scoped aggregate, current_revision, optimistic version, optional
  business-scoped number and cancellation reason. DRAFT -> ISSUED -> DRAFT via
  explicit next revision; DRAFT/ISSUED -> CANCELLED terminal. No deletion API.
- bf_quote_revisions: composite quote/revision primary key, composite scope FK,
  full draft content and nullable immutable snapshot/issued_at pair. Revisions
  start at 1. PUT replaces draft content, not a partial merge. Revision creation
  copies previous inputs; editing remains explicit. No silent issued edit.
- bf_quote_counters: per-business monotonically incremented bigint. First issue
  assigns Q-000001, minimum six digits, without yearly reset. Reissues of a new
  revision retain the aggregate's number. Cancelled numbers remain reserved.
  Failed/rolled-back issue transactions never commit an assigned number; gaps
  can exist and are acceptable. Numbers are quotation references, not invoices
  or statutory tax numbers.

SQL trigger forbids update/delete of an issued revision (even by ordinary owner
DML), scope reassignment, changing an assigned aggregate number, version skipping,
invalid revision increments, and updates of a cancelled aggregate. Operator schema
owners remain capable of DDL: this is not protection against a compromised DBA.
No runtime DELETE or counter DML grants. Trigger functions are invoker functions;
number allocation and enabled-currency lock are SECURITY DEFINER, fixed pg_catalog/
pg_temp search_path, public-qualified relations, no dynamic SQL, PUBLIC revoked.
All standalone functions use CREATE OR REPLACE so migrate:fresh is repeatable.

Number function verifies current documents.issue membership, then INSERT/ON
CONFLICT increment locks the counter. Currency helper verifies current draft or
issue permission and locks the enabled currency row; runtime gains no UPDATE on
currencies. Existing grants and all monetary privileges remain as before.

## Document and arithmetic

A draft requires a currently active contact in exact tenant/business, configured
seller display_name, enabled currency and 1..100 bounded lines. Description is
plain text <=500; terms <=4000; request <=65536 bytes. A line selects nullable
configured tax_rule_id, never an arbitrary tax percentage. Quantity, unit price
and discount use BF1 exact-string/overflow/rounding rules. Currency has no implicit
FX. No tax-authority certification is claimed.

Issue re-resolves/locks current contact, settings and currency; the issue-time
snapshot freezes business/legal-entity references, seller profile, buyer profile,
terms, descriptions, selected tax labels/rates, exact calculation and exponent,
rule version, number and revision. Changes to contacts/settings thereafter never
alter that snapshot. A revision draft copies input IDs, so issue intentionally
uses the then-current contact/settings/tax configuration; dashboards must show
current data before issue and reload issued snapshot after issue. No receiving
account is selected or money collected by a quotation. Payment instructions are
plain document text, not approval to initiate a payment.

valid_until is exact UTC YYYY-MM-DDTHH:MM:SSZ; issue is denied at or after this
instant. GET derives expired from the selected issued revision and current time,
without rewriting history or changing aggregate state. Draft elapsed validity
can be edited but cannot be issued. Cancellation/revision invalidation of future
recipient acceptance will serialize on the same aggregate in BF2b. This batch
has no accept/reject state, recipient identity evidence or public capability.

## Authorization, replay and atomicity

All application entrypoints hold BF1 current business/member/customer scope locks
through the transaction. finance.view reads; documents.draft creates/replaces/
revises; documents.issue issues/cancels. No default wildcard, partner/staff bypass
or dashboard authority from a recipient token. Cross scope returns 404.

All writes require Idempotency-Key. Claim scope hashes tenant/business/customer/
action/resource; canonical object fingerprint preserves line order. Same key and
different payload ->409. FINAL returns original body (including original expired
value); GET computes current expiry. Current membership and existing resource
scope are checked before private replay. Currency/contact validation belongs to
new work, not replay of already-issued nonmonetary history. New issue serializes
aggregate then revision and counter. Lock timeout 3s; PostgreSQL deadlock/timeout/
serialization conflict ->503 retryable, transaction rolls back claim and changes.

Audit IDs/action/version only, never document/PII content or cancellation text.
Audit failure rolls back document, number allocation and claim. No outbox event
or notification is created until a real sharing workflow exists. No MoneyWritesGate
call, operation, journal, hold or rail instruction: all BF2a effects are nonmonetary.
Invoice/collection/refund and FINAL monetary replay rules remain unchanged.

## Acceptance and limitations

Focused tests cover exact issue totals and snapshots, immutable prior revisions,
cancellation/number retention, new revision issue, current grants/private replay,
cross tenant/business/contact, archived contact/disabled currency, exact inputs,
unknown tax/fields/bounds, fingerprints/version conflicts, exact expiry boundary,
audit rollback, actual response contracts, pagination/auth, runtime privileges,
and repeated fresh migration. Two real PostgreSQL sessions overlap issue
transactions: same business/different documents must wait on the counter, time
out boundedly, then retry to unique next number; different keys for same version
cannot issue twice. No simulated in-memory substitute or integration skip.

Run the batch verifier, then push and require both CI jobs. Author preparation
checks, user PostgreSQL acceptance and CI evidence must be recorded separately.
Passing tests do not prove tax compliance, provider integration, staging readiness
or live-money readiness. BF2b-BF8 remain separate work.
