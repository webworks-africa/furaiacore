# ADR-020: Bind resolution scope to the stored operation

Date: 2026-10-01
Status: Accepted; locally and CI verified; staging pending

## Context and decision

Proposal authorization passed local and CI checks (380 tests, 2,122 assertions,
no skips). ReconciliationException has no tenant/legal-entity columns; proposal
accepted caller scope and could create a case in that scope for a foreign
exception. Adding permissions alone did not bind the resource to the grant.

Operation-linked exceptions already reference a stored operation with tenant and
legal entity. Introduce ExceptionResolutionScope, resolving that operation under
row lock within a transaction. Null or missing operation fails with
EXCEPTION_SCOPE_UNAVAILABLE. When instruction_id exists, lock the instruction
and require its operation_id to agree, else EXCEPTION_SCOPE_LINK_MISMATCH.
For duplicate observations with an observation link, fail if its matching rail
instruction identifies another operation (EXCEPTION_SCOPE_AMBIGUOUS). A missing
observation fails closed. The existing unique(provider, provider_reference)
constraint is retained; tests do not drop it to fabricate multiple candidates.
The conflicting-link test uses distinct provider references, demonstrating an
exception whose chosen link disagrees with the observation's matching operation.

ProposeExceptionResolution locks the exception, resolves its operation and checks
caller tenant/legal entity against stored values. Mismatch throws
EXCEPTION_SCOPE_MISMATCH before case creation. Freeze expected_operation_id,
expected_tenant_id and expected_legal_entity_id alongside existing version/state/
evidence snapshots. Delegate to the shared proposal authorization service using
the derived scope. Existing public arguments remain compatibility assertions,
not authority to assign scope.

ExecuteExceptionResolution locks case, exception and scope records before calling
the verified generic executor. Require reconciliation kind/resource, payload
exception ID equal to case resource ID, and agreement between case scope, frozen
scope and current operation. Fail mismatched resource with
EXCEPTION_CASE_RESOURCE_MISMATCH, changed/missing frozen scope with
EXCEPTION_SCOPE_CHANGED. Checks precede new execution, retry and terminal replay,
so denials neither create an execution nor mutate an existing result. Existing
approved-state, payload-hash, current staff permission and frozen financial/
evidence guards still apply through the executor/resolver.

Wire new constructor dependencies in the complete provider factories. No schema
migration, new grant, historical financial rewrite or scope inference from an
untrusted evidence JSON field. Stored operation scope is authoritative for this
application path. Resolved exception replay remains available when scope is
unchanged and staff authorization permits it; scope drift blocks result access.

## Compatibility and unassigned exceptions

Existing approved payloads lacking the new fields fail closed. Do not silently
inject fields or recompute an approved hash. Repropose eligible operation-linked
OPEN exceptions and obtain fresh approval. Older approved cases remain inert
through this wrapper; this batch does not add a case supersession workflow.

Orphan observations and amended statement files have no reliable tenant link.
They remain OPEN and cannot be resolved through this workflow until a separate
trusted assignment process is implemented. A run's legal entity alone does not
identify a tenant. No default tenant, caller-selected assignment or backfill.
Engine/runner behavior and exception ingestion are unchanged.

## Acceptance

Twelve new mandatory runtime-role PostgreSQL tests assert SET LOCAL ROLE identity
and restore savepoint scopes; setup applies grants and preflights role switching.
Privileged fixtures create operations/exceptions/grants; proposal, approval and
execution use furaia_app. No fake authorization/database, skips or privilege
expansion. Existing resolution fixtures now link to stored operations, while
all previous assertions remain. Unscoped denial is explicitly covered separately.

Verify frozen scope and actual resolution/replay once, tenant/legal-entity caller
mismatch, orphan/amended/missing operation, scope drift before execution and
terminal replay, exception relink, case/payload resource mismatch, old unbound
approved payload, rollback, instruction/operation disagreement, conflicting
observation match and a generic approved case attempting foreign resolution.
JSON payload comparisons canonicalize keys before strict comparison.

Run focused reconciliation, staff/identity/adjustment/governance regressions,
Pint, PHPStan, full suite without skips, locked audit and diff checks, then both
CI jobs. Existing real Redis integration remains mandatory. Passing results
verify these paths, not every concurrent schedule.

## Limits and pending work

The generic proposal service authorizes caller ResourceRef; generic executor
callbacks are trusted internal capabilities. Actual reconciliation mutation must
go through ExecuteExceptionResolution. Do not expose generic arbitrary callbacks
or the low-level resolver as staff endpoints. This is application workflow scope
binding, not a database isolation boundary against a compromised runtime process.
Existing runtime operation/exception writes remain broad trusted capabilities.

Row locks stabilize the records read through this wrapper; they do not guarantee
revocation linearizability, prevent all phantom/new instruction races or prove
all engine match scopes. Global provider observation ingestion and multi-tenant
statement ownership need their own design before broader partner exposure.
Recovery, audit serialization, refresher --once, staff Cognito, two-person
AppConfig approval and staging outage/SNS evidence remain outstanding. Keep
staging desired counts zero. No resources, deployment, sends or live-money use.


## Preparation evidence

PHP syntax, Pint and PHPStan passed in the isolated PHP 8.3 toolchain. Focused
reconciliation PHPUnit failed before tests ran with the existing
AssertionSucceededSubscriber bootstrap error. PostgreSQL is unavailable there.
No passing or skipped database tests are claimed; Windows PHP 8.2 PostgreSQL
results and both CI jobs remain required acceptance evidence.


## Acceptance evidence

On 2026-10-01, local PostgreSQL acceptance passed: reconciliation 30 tests /
227 assertions; staff/identity/adjustment/governance regressions 258 / 1,309;
full suite 392 / 2,277, no skips. Pint (339 files), PHPStan, dependency audit
and diff checks passed. The user confirmed green CI on 2026-10-01.
Staging verification and the operational limits above remain outstanding.
