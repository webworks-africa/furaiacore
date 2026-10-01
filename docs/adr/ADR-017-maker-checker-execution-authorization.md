# ADR-017: Reauthorize staff before maker-checker execution

Date: 2026-10-01
Status: Accepted; locally and CI verified, staging pending

## Context

Runtime KYC passed local and CI verification (340 tests, 1,587 assertions, no
skips). MakerCheckerExecutor checked approved state and payload integrity but
accepted any StaffPrincipal for effect execution and terminal replay. Revoked,
inactive or out-of-scope staff could invoke an approved case. The existing
PostgresStaffAuthorizationService already implements current staff status,
unrevoked grants, tenant/legal-entity scope, resource-specific grants, role
permission and proposer separation. Use that service rather than duplicate it.

## Decision and policy

Inject StaffAuthorizationService into the executor and its explicit service
provider factory together. Within the existing case-locked transaction, retain
case-state and payload-hash guards, then authorize before looking up an execution
or running any effect. Supported case kind/resource pairs and required actions:

| Case kind | Stored resource kind | Current permission |
| --- | --- | --- |
| KYC_TRANSITION | kyc_transition | APPROVE |
| MANUAL_ADJUSTMENT | adjustment_template | APPROVE |
| ADJUSTMENT | adjustment | APPROVE |
| RECONCILIATION_EXCEPTION_RESOLUTION | reconciliation_exception | RESOLVE |

ADJUSTMENT is the existing generic executor/test case. Production PT-15 uses
MANUAL_ADJUSTMENT and its stored adjustment_template scope. Unknown or mismatched
pairs fail closed with UNSUPPORTED_EXECUTION_CASE. Resource ID, tenant and legal
entity come from the locked case. Current grants and permissions are queried on
every invocation. No new EXECUTE permission, role grant, migration or seeding step.
Roles with APPROVE/RESOLVE authority remain trusted to execute in that scope.

Supply proposed_by as the separation context. The proposer cannot execute even
if their role has the action. The approving checker may execute; execution does
not require a third person and therefore decided_by is not a forbidden prior
actor. Another currently authorized non-proposer may also execute. This is a
maker/checker boundary, not a three-person or named-checker-only policy.

Denied authorization throws RuntimeException before execution lookup/creation
and outside the effect catch path. It is not recorded as an effect FAILED or
money-gate BLOCKED attempt and does not consume the execution key. Existing
BLOCKED, SUCCEEDED and FAILED rows remain unchanged. No new denial audit event
is added in this batch. Existing request/error reporting remains unchanged.

Terminal staff replay requires current authorization because it reveals prior
execution results. Authorization denial after revocation does not erase the
result or rerun effects. An authorized terminal replay bypasses the effect and
therefore still succeeds while money writes are disabled. Customer FINAL
idempotency paths, denied new command keys and the governance freshness bound
are unchanged. BLOCKED retries remain same-key/same-row after authority returns.

## Acceptance

Seventeen mandatory PostgreSQL test cases use the real authorization service and
SET LOCAL ROLE furaia_app. Setup reapplies runtime grants and preflights role
switching. Privileged fixtures create staff/grants/cases; runtime approval and
execution assert effective role. No fake authorization, platform skips or
privilege widening. Generic effect callbacks record calls without money writes.

Cover all four supported pairs, checker success/replay, revoked grant and key
reuse after restoration, suspended/disabled/missing staff, tenant/legal-entity
scope changes, auditor/admin denial, permission removal, proposer denial,
resource-bound grants, RESOLVE distinct from APPROVE, unsupported kind/resource,
revoked SUCCEEDED/FAILED replay and denied BLOCKED retry preserving its row.
Existing ManualAdjustmentTest strengthens actual PT-15 replay by disabling the
gate between first execution and replay; posting retains its existing privileged
fixture/runtime context. It does not prove PT-15 runtime-role compatibility.

Run focused staff tests, KYC/adjustment/reconciliation/governance regressions,
Pint, PHPStan, full suite without skips, locked audit and diff checks. Both CI
jobs must pass. Real Redis integration remains mandatory in CI. Tests establish
these observed paths, not perfect authorization under every concurrent schedule.

## Limits and remaining work

StaffPrincipal still comes from existing authentication; this service change does
not implement Cognito, validate credential/session revocation independently or
provide a database security boundary against a compromised runtime process.
Staff/grant/permission reads use the existing authorization service without
additional row locks. Revocation committed before those reads is observed; a
revocation racing after the reads is not guaranteed to interrupt an in-flight
effect. Do not describe this as linearizable revocation. Case state/hash guards
still precede authorization; this batch does not redesign error disclosure.

The executor accepts a trusted internal effect callback. Kind/resource validation
here is not independent validation of callback semantics. Existing trusted
wrappers and frozen-field checks remain necessary. PT-15 additionally performs
journals reference UPDATE after posting, denied under runtime; repair insertion
of those references and test its workflow separately before activation.

Outbox/rail recovery, concurrent audit-chain serialization, refresher --once,
Cognito, two-person AppConfig approval and staging outage/SNS evidence remain.
Keep staging desired counts zero. No resources, notification sends, deployment
or real-money activation are authorized by this batch.


## Preparation evidence

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 preparation toolchain.
The focused staff PHPUnit invocation failed before tests ran because
AssertionSucceededSubscriber was missing/not an interface. PostgreSQL is not
available there. No passing or skipped database tests are claimed. Windows
PHP 8.2 PostgreSQL results and both CI jobs remain required acceptance evidence.


## Acceptance evidence — 2026-10-01

The user reported staff 39 tests / 275 assertions; regression tests 214 / 802;
full suite 357 tests / 1,818 assertions, no skips. Pint 335 files, PHPStan,
locked audit and diff checks passed. Both CI jobs were confirmed green. These
results supersede preparation status, not the operational limits above.
