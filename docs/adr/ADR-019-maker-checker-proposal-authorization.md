# ADR-019: Authorize the shared maker-checker proposal path

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Context and decision

PT-15 runtime references passed local and CI checks (368 tests, 1,985 assertions,
no skips). ProposeAdjustment and ProposeExceptionResolution delegate to generic
MakerCheckerService::propose, which created cases without current authorization.
KYC proposal independently checks PROPOSE, but generic/direct proposal callers
could bypass that application check.

Use the existing StaffAuthorizationService in MakerCheckerService::propose to
require StaffAction::PROPOSE for ResourceRef(resourceKind, resourceId, tenantId,
legalEntityId). Authorize before canonical payload hashing and case creation,
inside a DB transaction. Denial throws the existing Authorization denied reason;
no case or other side effect is created. No role permissions, grants, schema,
constructor signature or binding changes. Current maker/checker separation,
execution authorization, frozen payloads and money-write gate behavior are retained.
KYC retains its earlier check because it guards its wrapper's customer access;
shared authorization also checks the delegated call.

This generic service remains capable of future resource kinds with explicitly
configured PROPOSE permission. Execution still separately rejects unsupported
case/resource pairs per ADR-017. This batch does not add generic payload semantic
validation or allow new kinds to execute. Proposer identity and scope are stored
only after the existing authorization service permits the requested resource.

## Test acceptance

Twelve mandatory PostgreSQL runtime test cases exercise the real shared service
and real adjustment wrapper. Fixtures are privileged; proposal calls use
SET LOCAL ROLE furaia_app with effective-role assertions and savepoint restoration.
Setup reapplies grants and preflights role switching. No fake authorization,
database or platform skips. Positive generic cases cover all four current
execution-supported resource types with actual proposal roles. Generic payloads
are test fixtures, not independent KYC/reconciliation semantic validation.

Cover actual adjustment frozen case creation, grant revocation and restoration,
suspended/disabled/missing staff, wrong tenant/legal entity, auditor/admin denial,
removed role PROPOSE permission and resource-kind/ID restrictions. Denied calls
must leave cases, executions, journals and audit unchanged. Existing wrapper
validation, approval, execution/replay and PostgreSQL grant tests remain required.
The earlier execution fixture gains RECONCILIATION_ANALYST alongside its existing
FINANCE_CONTROLLER test grant so KYC/reconciliation proposal fixtures genuinely
have PROPOSE rights. No existing assertion is removed or production seed changed.

Run staff tests first, adjustment/KYC/reconciliation/governance regressions,
Pint, PHPStan, full suite without skips, locked audit and diff checks, then both
CI jobs. Existing real Redis integration stays mandatory in CI. No migration
or local production permission update is needed.

## Scope limitations and remaining work

ResourceRef is supplied by trusted application wrappers. Adjustment validates
its template legal entity/currency; KYC derives scope from its customer row.
ReconciliationException has no authoritative tenant/legal-entity columns and
ProposeExceptionResolution accepts supplied scope. This repair checks a current
staff grant in that supplied scope, but cannot prove the exception belongs to it.
Require authoritative exception resource scope before exposing staff resolution
endpoints. This is a distinct isolation repair, not resolved by green permissions
tests. Existing wrapper preauthorization reads/errors are unchanged.

StaffPrincipal authentication, Cognito, credential lifecycle and database role
mutation isolation are unchanged. Existing authorization reads do not lock grant
or permission rows; concurrent revocation after reads may race an in-flight
proposal, as documented for execution. No linearizable revocation claim.

Recovery, audit-chain serialization, refresher --once, Cognito, two-person
AppConfig controls and staging outage/SNS evidence remain. Keep staging desired
counts zero. No resources, notifications, deployment or real-money activation.


## Preparation evidence

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 toolchain. The focused
staff PHPUnit invocation failed before test execution with the existing
AssertionSucceededSubscriber bootstrap error. PostgreSQL is unavailable there.
No passing or skipped database tests are claimed; Windows PHP 8.2 PostgreSQL
results and both CI jobs remain required acceptance evidence.


## Acceptance evidence — 2026-10-01

User-reported staff 51 tests / 412 assertions; regressions 225 / 969; full suite
380 tests / 2,122 assertions, no skips. Pint 337 files, PHPStan, locked audit and
diff checks passed. CI was confirmed green. This supersedes preparation status.
ADR-020 subsequently prepares operation-derived resolution scope checks; no
operational or live-money readiness is established by these tests.
