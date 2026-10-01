# ADR-016: Runtime column grants for governed KYC

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Context and decision

Internal-transfer repair passed local and CI checks (325 tests, 1,400 assertions,
no skips). ApplyKycTransition already locks the customer, validates frozen state,
optimistic lock version, reason/target and evidence, then atomically updates state,
kyc_lock_version and kyc_evidence_sha256 and appends audit. Runtime customer grants
allow state/risk_tier/kyc_version from synthetic onboarding but omit the two
additional governed KYC columns. The approved effect fails with permission denied.

Add UPDATE (kyc_lock_version, kyc_evidence_sha256) ON customers TO furaia_app in
the complete runtime grants file. No migration, whole-table UPDATE, new database
function or application behavior change. Existing synthetic onboarding permissions
and all other grants remain unchanged. Identity, tenant, legal entity and customer
ID updates and customer DELETE remain denied. State was already writable.

The column grants are runtime application capabilities, not a database maker-checker
enforcement boundary. A compromised runtime process can directly change these
columns, just as it can already change state. Existing trusted application guards
continue to control normal transitions. Evidence is a freeze token; it does not
prove external provider verification or independently authenticate evidence storage.
The text kyc_version label remains distinct from the integer kyc_lock_version.

## Acceptance

Fifteen mandatory real PostgreSQL tests run proposal, approval and execution as
furaia_app. Fixture staff/grants/customers use the schema-owner test connection;
application service calls assert current_user, and savepoint scopes restore roles.
Setup reapplies grants and preflights SET ROLE so missing membership cannot satisfy
negative privilege tests. No skips, fake database or relaxed guard assertions.

Cover accepted/rejected evidence and suspension, self-approval and tenant denial,
tampered frozen payload, state/lock/evidence drift, unreachable transition, exact
execution replay, KYC while money writes are disabled, rollback of customer/effect
execution/audit and continued identity/scope UPDATE and DELETE denial. Success
also checks unchanged risk and text KYC label and a committed audit event.
Existing Identity/Staff tests and onboarding regressions remain required, followed
by Pint, PHPStan, full suite without skips, audit, diff check and both CI jobs.
Real Redis integration remains mandatory; fake governance is used only in tests.

## Existing authorization gap and operational limits

Inspection found MakerCheckerExecutor validates the approved case and frozen
payload but does not reauthorize the executing StaffPrincipal against current
grants/status/scope. ExecuteKycTransition delegates directly to it. No KYC HTTP
execution endpoint was found. This grant repair does not resolve that separate
staff boundary; require an explicit execution authorization repair before adding
staff execution endpoints or enabling staging workflows. Passing tests of current
proposal/approval guards must not be described as complete staff authorization.

Cognito, two-person AppConfig control, recovery, audit serialization, refresher
--once and staging outage/SNS evidence remain separate. Keep workload desired
counts zero until all activation prerequisites pass. No AWS resource creation,
notification sends, deployment or live-money feature is authorized here.

## Applying and reverting

Apply the complete release grants as the schema owner after migrations using
php artisan furaia:apply-grants. CI/bootstrap already consume the same SQL file.
There is no schema migration to apply. To revert only this grant change, a schema
owner can REVOKE UPDATE (kyc_lock_version, kyc_evidence_sha256) ON customers FROM
furaia_app; governed KYC then again fails under runtime. Reapplying old grants
alone does not revoke permissions, so it is not a rollback procedure. Do not use
that incompatible state to activate workloads.


## Preparation evidence

PHP syntax, Pint and PHPStan passed with the isolated PHP 8.3 toolchain. The
focused PHPUnit invocation failed before test execution because
AssertionSucceededSubscriber was missing/not an interface. PostgreSQL is not
available in that environment. No passing or skipped database tests are claimed;
Windows PHP 8.2 local results and CI remain required.


## Acceptance evidence — 2026-10-01

The user reported Identity/Staff/onboarding 80 tests / 466 assertions; full suite
340 tests / 1,587 assertions, no skips; Pint 334 files, PHPStan, locked audit and
diff checks passed. CI was confirmed green. This supersedes preparation status,
while staff execution authorization and staging remain separate requirements.
ADR-017 subsequently prepares the execution authorization repair.
