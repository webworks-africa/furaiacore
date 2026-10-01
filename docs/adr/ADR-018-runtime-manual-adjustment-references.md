# ADR-018: Insert PT-15 references before posting

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Context and decision

Staff execution authorization passed local and CI checks (357 tests, 1,818
assertions, no skips). ExecuteAdjustment still posts its PT-15 journal and then
updates reference_kind/reference_id directly. Runtime furaia_app correctly lacks
journal UPDATE, so its full adjustment workflow remains incompatible with the
locked role. This is analogous to the verified internal-transfer linkage repair.

Add referenceKind/referenceId as trailing nullable JournalDraft parameters,
default null. Add the existing columns to Journal's fillable fields and PHPDoc.
PostgresPostingGateway includes them in the DRAFT INSERT before post_journal.
ExecuteAdjustment supplies maker_checker_case and the case ID and removes the
direct post-posting UPDATE. Deploy all four application files together.
No migration, privilege change or rewrite of historical journals. Existing
reference columns/index already exist. Reversal behavior is unchanged.

The application constructs trusted reference metadata. This batch does not add
an independent SQL maker-checker validation boundary or change the existing
reference schema. Other draft callers retain null references unless specified.
Operation linkage added in ADR-015 remains intact. post_journal remains the sole
posted-money write gateway; journal UPDATE/DELETE remain denied to runtime.

## Acceptance

Eleven mandatory real PostgreSQL tests create privileged fixture roles/accounts/
templates, then run adjustment proposal, approval and execution as furaia_app.
Setup reapplies grants and preflights SET ROLE; tested scopes assert current_user
and restore it after savepoint success/failure. No fake database or skipped
integration path. Fake governance is only used in automated tests.

Verify actual balanced PT-15 lines, posted projections/version, case references
and execution audit; strict terminal result replay with disabled money writes;
BLOCKED fresh-false and unavailable governance attempts with no posting and
same-row/key retry after recovery; suspended template and tampered payload
rejection; current staff revocation denial; direct reference UPDATE denial;
outer rollback; and optional-reference compatibility for existing draft callers.

The posting-failure test sets a fixture credit projection to PHP_INT_MAX before
execution, forcing a real post_journal bigint overflow after draft/line creation.
It checks FAILED with POST_FAILED prefix, no surviving draft/lines, and unchanged
fixture projections/versions. It does not weaken overflow validation. Fixtures
use PHP 64-bit, matching Windows x64 and CI. Tests require a disposable database.

Run focused adjustments, ledger/staff/governance/transfer regressions, Pint,
PHPStan, full suite without skips, locked audit and diff checks. Both CI jobs
remain required. Real Redis integration stays mandatory. Passing tests verify
these exercised paths, not perfect concurrency or live-money readiness.

## Remaining boundaries

ProposeAdjustment delegates to generic MakerCheckerService::propose without a
current staff authorization check. Generic proposal itself does not authorize.
KYC proposal performs its own check. The tested authorized PT-15 proposal path
is functional, but this batch does not establish proposal permission enforcement;
a separate proposal-authorization repair is required before staff endpoint
activation. The verified executor still checks current staff permission before
effects/replay, with its documented in-flight revocation limitations.

Recovery, audit-chain serialization, refresher --once, Cognito staff identity,
two-person AppConfig controls and staging outage/SNS evidence remain separate.
Keep staging desired counts zero. No resources, deployment, notification sends
or real-money activation are authorized here.


## Preparation evidence

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 toolchain. The focused
adjustment PHPUnit invocation failed before tests ran with the existing
AssertionSucceededSubscriber bootstrap error. PostgreSQL is unavailable here.
No passing or skipped database tests are claimed. Windows PHP 8.2 PostgreSQL
results and both CI jobs remain required acceptance evidence.


## Acceptance evidence — 2026-10-01

User-reported adjustments 18 tests / 185 assertions; regressions 209 tests / 878
assertions; full suite 368 tests / 1,985 assertions, no skips. Pint 336 files,
PHPStan, locked audit and diff checks passed. CI was confirmed green. This
supersedes preparation status; proposal authorization and staging remain
separate. ADR-019 subsequently prepares the shared proposal check.
