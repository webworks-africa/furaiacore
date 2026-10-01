# ADR-013: Runtime onboarding without direct balance writes

Date: 2026-09-30
Status: Locally and CI verified (commit d24a3f1); staging verification pending

## Problem

The full existing suite passed using its schema-owner default connection.
Its isolated negative privilege tests did not prove complete runtime workflows.
OpenAccount directly inserted account_balances even though furaia_app cannot
INSERT there. Its account SELECT FOR UPDATE also requires UPDATE privilege in
PostgreSQL. Customer creation/opening/verification lock customers, and synthetic
verification updates state, risk_tier and kyc_version without runtime grants.
Sandbox token resolution lacked SELECT. These are staging activation blockers.

## Decision

Keep account_balances read-only for furaia_app. Add a SECURITY DEFINER function
owned by the migration/schema owner with a fixed pg_catalog, pg_temp search path;
all application relations are public-qualified. Revoke PUBLIC execution and grant
only furaia_app execution through the existing grants file. No runtime credentials
may own this function or tables; migrations must run using the schema owner.

The function accepts account, tenant and customer IDs, validates matching OPEN
CUSTOMER ownership and product association, and locks the account. It inserts
only posted_minor=0, reserved_minor=0, version=0. Existing projections are untouched.
A missing projection for an account with any journal line is rejected rather than
reconstructed as zero. The function has no amount parameter and never changes an
existing balance. post_journal remains the only posted-money mutation gateway.
This initializer is not a recovery/rebuild tool. Execution privileges do not provide
per-customer database isolation: the application remains the authenticated ownership
boundary, as in existing account INSERT permissions.

OpenAccount holds the customer lock before checking or creating an account, which
serializes per-owner opening. Remove its redundant account SELECT FOR UPDATE,
requiring no new accounts UPDATE permission. Account insertion and projection
initialization share the caller transaction, preserving rollback and replay behavior.

Grant only UPDATE(state, risk_tier, kyc_version) on customers for existing synthetic
verification. PostgreSQL permits row locking with a column UPDATE grant. Identity,
tenant, legal entity, creation metadata, KYC evidence and lock version are not newly
writable. Grant SELECT on sandbox_tokens for existing authentication; do not add token
issuance/revocation privileges. Governed KYC remains a later related repair.

## Tests and acceptance

Ten mandatory PostgreSQL tests apply the repository grants as the schema owner,
then execute requests or SQL inside SET LOCAL ROLE furaia_app with current_user
assertions. Each role scope is bounded by a transaction/savepoint and restores the
session role, including after errors. This validates actual PostgreSQL permissions,
not a mocked DB layer. It is not a separate-login credential/TLS integration test.
Role absence or inability to SET ROLE is a setup failure, never a skip.
A successful role switch is required before every test, so negative DML tests
cannot mistake a role-switch 42501 for a write-permission denial. Existing CI creates
the role; real Redis integration and fail-on-skipped remain unchanged.

Coverage: HTTP creation/replay, verification, account opening/replay, zero balance,
KYC requirement, other-tenant rejection, wrong-owner initialization, nonzero existing
projection preservation, ledger-history rejection, direct projection DML denial,
identity UPDATE denial, definer owner/search-path/PUBLIC ACL and non-superuser role,
and transactional account/projection rollback.

Run focused onboarding and posting invariants, then Pint, PHPStan, full suite and
blocking composer audit. CI must pass on the pushed batch. No checks have run with
PHP/PostgreSQL in this preparation workspace; actual local results are required.
No passing test proves all concurrency scenarios or live-money correctness.

## Remaining blockers

Hold reserve/capture/release/expiry still require a controlled projection path.
Governed KYC evidence/lock-version updates and journal linkage require separate
runtime-role verification. Expired outbox lease recovery and rail inbox crash gaps
remain. C4 identity/change approvals, staging outages/takeover/recovery and real SNS
email delivery remain pending. ECS desired counts stay zero. No resources, external
accounts or notifications are created by this batch.

## Rollout and rollback

Migrate with the schema-owner connection and reapply the full runtime grants file.
Deploy the migration before the updated application. Do not roll the migration back
while this application version is in use. The migration down removes only its function,
never balance rows. Application rollback restores the prior known runtime incompatibility;
it is not an acceptable activation workaround. Column/token grants are maintained by
the explicit grants file; reverting requires an intentional reviewed privilege change.


## Local test role switching

A non-superuser schema-owner login needs permission to SET ROLE furaia_app for
these tests. Confirm session_user and current_database from Laravel first. Only
in the local test cluster, an administrator may grant furaia_app membership to
that schema-owner login. Never grant the schema-owner role to furaia_app; never
make furaia_app a superuser or table owner. This is test harness access, not an
application deployment grant, and must not be added to the runtime grants file
or staging bootstrap. After testing, an administrator can revoke that membership
if it was newly added solely for the tests. Existing memberships must not be
removed blindly. CI's schema-owner superuser can already SET ROLE.

The user's initial run was blocked by missing role-switch permission. Seven
workflow tests errored; negative permission results from that run do not prove
runtime DML denial. PHPStan also flagged the rollback test's unreachable failure
statement after its unconditional throw; that redundant statement is removed.
No onboarding runtime verification is claimed until the corrected tests pass.


## Verified baseline

The user confirmed commit d24a3f1 locally and CI verified. Focused onboarding:
16 tests, 142 assertions; posting invariants: 7 tests, 8 assertions; full suite:
297 tests, 1,022 assertions, no skips, exit code zero. Pint passed 329 files,
PHPStan and composer audit passed. After the test-only role membership was
configured, runtime workflow tests executed as furaia_app. This verification
supersedes the initial blocked run described above; it is not staging evidence.
