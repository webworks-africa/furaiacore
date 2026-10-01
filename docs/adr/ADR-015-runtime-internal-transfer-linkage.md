# ADR-015: Link internal transfer journals at insertion

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Context

The runtime-holds batch passed local and CI checks. Inspection still finds
PostInternalTransferHandler updating journals.operation_id after post_journal.
furaia_app has SELECT/INSERT on journals and explicitly lacks UPDATE/DELETE.
The transfer therefore fails under the staging runtime role, even though
privileged existing tests pass. Granting journal UPDATE would expand the runtime
ledger mutation surface and conflict with the existing append-only boundary.

## Decision

Add nullable operationId as the last optional JournalDraft constructor parameter,
default null. PostgresPostingGateway includes it in the initial DRAFT INSERT.
The internal transfer handler supplies the operation ID it just created and
removes its post-posting UPDATE. The operation, linked journal and lines,
post_journal projection updates, outbox/audit and FINAL idempotency response
remain inside the existing outer transaction. No migration or grant change.
The existing unique (operation_id, posting_kind) constraint continues to apply.

Other draft callers retain null linkage unless they explicitly supply an ID.
Reversal behavior is unchanged. Existing historical journal rows are not rewritten.
No database authorization or relational validation is added for operation_id;
as before, the application constructs trusted linkage metadata and runtime
INSERT already permits this column. This repair does not introduce a new
per-customer database security boundary or independently validate posting kind
against operation state. post_journal remains the posted-money write gateway.

## Acceptance

Eight new mandatory real PostgreSQL tests use SET LOCAL ROLE furaia_app and
assert effective role identity before running HTTP requests. Privileged fixtures
are created first; grants are reapplied, and role switching is preflighted so
negative DML tests cannot pass because SET ROLE failed. Savepoint scopes restore
the role even after failure. No platform skips or fake database are used.

Verify linked POSTED PT-01 journal, full-balance transfer, source/destination
projections, outbox and audit; FINAL replay and conflicting payload while the
gate is disabled; denied-key reuse after re-enabling; unavailable governance
without a claim; insufficient-funds rollback; source ownership denial; outer
rollback of ledger and side effects; and continued denial of direct posted
journal linkage/reason UPDATE. JSON object keys are sorted before strict replay
comparison, preserving strict values/types. Automated governance uses a fake
flag source only; production bindings and the 90-second freshness bound are
unchanged. Existing real Redis integration remains mandatory in CI.

Run focused transaction tests, posting and rail regressions, Pint, PHPStan,
full suite without skips, locked dependency audit and diff checks. Both existing
CI jobs must pass on the pushed commit before marking this batch code verified.
Preparation static checks do not prove PostgreSQL execution or concurrency.

## Preparation checks

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 preparation toolchain.
The focused PHPUnit invocation failed before tests ran because
AssertionSucceededSubscriber was missing/not an interface. PostgreSQL is also
unavailable in this preparation environment. These are reported limitations;
no automated workflow execution is claimed. The Windows PHP 8.2 PostgreSQL
results and CI remain required acceptance evidence.

## Deployment and remaining work

Deploy the DTO, posting gateway and handler together after acceptance. No schema
change or resource creation is needed. Keep staging desired counts at zero until
all runtime and C4 acceptance prerequisites are satisfied. Governed KYC grants,
outbox lease and rail submission crash recovery, audit-chain serialization,
staff identity, two-person AppConfig approval, refresher --once and operational
outage/recovery/SNS evidence remain separate work. No AWS calls or deployment
are authorized by this preparation batch.


## Acceptance evidence — 2026-10-01

User-reported local acceptance: transactions 16 tests / 163 assertions;
ledger/rail 40 tests / 356 assertions; full suite 325 tests / 1,400 assertions,
no skips. Pint 333 files, PHPStan, locked audit and diff checks passed. The user
confirmed green CI. This supersedes the preparation status; staging and
live-money readiness remain unverified.
