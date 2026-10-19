# AppConfig false-only author/checker preparation

This is an offline preparation batch. Do not provision, attach policies, assign users,
enable execution, start Automation, approve a request, deploy a version or send any
notification. The only executable commands below are local validation/preparation.
Actual AWS operations require separate explicit authorization. See ADR-038.

## Complete local Windows acceptance

Use the existing PostgreSQL test setup, real Redis (locally 127.0.0.1:6380), PHP,
Composer, Node 24/npm, Python requirements and Docker Linux engine. Keep the test
connection in this PowerShell session, including REDIS_URL empty and REDIS_SCHEME=tcp
when using the unauthenticated local Redis container. No SDK install or AWS login is
needed for the Python unit tests: only external service boundaries are faked.

```powershell
cd C:\Users\user\furaia
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_appconfig_approval.ps1
```

The fail-fast script runs focused approval contracts and all offline templates,
then delegates to complete browser/Node, staff/governance, Pint, PHPStan, full
no-skip PHP suite, fresh audits, whitespace and mandatory isolated image checks.
No failed or skipped integration test is accepted as completion. Review the manifest
AppConfig-Approval-FILES.txt only, then commit/push and require both CI jobs green for
the exact commit before advancing. Never stage caches, run-failed.txt, unexpected
untracked files, generated parameters or credentials.

## Inputs required before provisioning, not needed to run local tests

| Input | Required evidence/source |
|---|---|
| ExpectedAccountId | Dedicated staging account ID; region fixed to af-south-1 |
| Three AppConfig IDs | Reviewed foundation outputs AppConfigApplicationId, AppConfigEnvironmentId, AppConfigProfileId |
| AuthorSsoRolePath | Exact existing AWSReservedSSO role path derived from reviewed current-account role ARN |
| CheckerSsoRolePath | A different existing AWSReservedSSO role path; actual home region/path, not an assumed one |
| Human assignments | Independent owner verifies separate named individuals, no group overlap/shared accounts, upstream MFA and auditable sessions |
| Broader permissions | Inventory parent permission sets, roles, boundaries/SCPs and provisioning/break-glass access; ordinary operators must not have alternate direct deployment/approval paths |
| ReviewedDocumentVersion | 1 on initial creation; exact newly reviewed numeric version on later document updates |
| ExecutionEnabled | false in prepared parameters; any future enabled change needs explicit approval |
| IdentitySeparationAcceptance / OperatorPermissionsAcceptance | pending until independent human-assignment and broader-permission evidence is verified; both guard active IAM/script permissions |
| Provisioning ownership | Independent IAM/SSM definition owner and reviewed change set; these operators cannot modify definitions |
| Evidence retention | Existing CloudTrail/history retention and sanitized ticket evidence ownership; review actual SSM retention limits |

The template creates three separate roles, two unattached assumption policies, a
false-only Automation document and an all-at-once strategy. It does not alter the
foundation, parent Identity Center permission sets, runtime/refresher roles, network,
AppConfig profile or hosted versions. There is no automatic deployment or SNS hook.
An account owner must separately attach the right customer-managed policy reference
to each reviewed Identity Center permission set, with disjoint human assignments;
never directly edit protected AWSReservedSSO role policies. No attachment is performed
here. Upstream session revocation may not invalidate already issued role credentials;
prove this behavior and the intended session limits before activation.

The helper reads existing local exports; it does not retrieve them or validate an
account through STS. For flags and exact argument names, run:

```powershell
python infrastructure/prepare_appconfig_approval_parameters.py --help
python infrastructure/prepare_appconfig_change.py --help
```

The infrastructure helper accepts reviewed --foundation-outputs, --account-id,
--author-role-arn, --checker-role-arn and --output, and refuses overwrite. It emits
only disabled parameters and role paths in the supplied account. No production ARN
or account is inferred. The change helper accepts --candidate-file,
--configuration-version, --change-id and --output; it hashes the exact downloaded
hosted bytes and rejects every true/non-boolean/extra/duplicate/oversized payload.
Generated inputs contain no credential or approval capability. Do not commit them.

## Provisioning/activation sequence for a later authorized session

1. Establish foundation and existing CloudTrail/evidence ownership first. Inventory
   actual account permissions. Verify SSM Automation/Python 3.12/AppConfig availability
   and quotas in this staging account/region. Change Manager availability is not assumed.
2. Independently review the disabled approval change set, source/embedded-script match,
   trust/permission policies, target IDs and distinct human assignments. Provision
   definitions only after explicit authorization; the default is disabled.
3. Review managed-policy references and Identity Center assignments separately. Confirm
   the two role ARNs differ and the people who can assume them do not overlap. Role
   names alone cannot prove that fact. Check MFA, shared identities and session evidence.
4. Before any enabled update, verify ordinary operators lack alternate IAM/AppConfig/SSM
   routes. Document administrator/provisioner/root exceptions and break-glass ownership.
   This template is not an account-wide SCP or a defense against an IAM administrator.
5. An explicitly approved activation must review the new numeric SSM document version
   and set ReviewedDocumentVersion consistently with the created version and IAM pin.
   Updating document content with NewVersion increments its version. Do not rely on
   $DEFAULT or $LATEST. Keep application/staff/workload flags and counts unchanged.
6. Under the author role, obtain the exact hosted false-version bytes and metadata,
   prepare the version/hash/change inputs offline and start only that numeric document
   version in Auto mode, with no tags, targets, parent automation or input overrides.
   The inspect script validates the live execution and tags only itself before reading
   the candidate. It has no notification topic; share the execution ID out-of-band.
7. The separate checker inspects only the tagged execution and exact numeric document,
   version/target/hash/change. Use the scoped CLI to signal Approve or Reject at independentApproval. Console
   listing/read permissions are not granted and may require separate review. No auto
   approval, notification send or statement of approval in a local file substitutes.
   Only the selected checker role is an Approver; author SendAutomationSignal is denied.
8. A successful approval must be visible in service metadata within 60 seconds of its
   UTC completion. A delayed/missing/future timestamp denies. Submission rereads exact
   bytes/hash and returns a number/status=submitted, not deployment completion.
9. Prove AppConfig GetDeployment reaches completion for the exact false version and
   the existing refresher publishes/reads false under its locked role. Preserve the
   90-second freshness bound and FINAL replay while the gate is disabled. Do not
   confuse approved false publication with authorization to set the flag true.

Do not execute these AWS steps now. The local verifier never invokes them.

## Required later staging negative tests and evidence

- Disabled invocation makes no AppConfig/SSM script API calls; mutation IAM guards
  deny. Disabling after an enabled version must also block older document versions.
- Author cannot approve, deploy/stop directly, edit the document/profile, delete a
  candidate or assume the checker/executor role. Checker cannot author, start an
  execution, deploy directly or modify definitions. Parent SSO/broader roles must
  not supply alternate paths. SDK local policy matching is not AWS IAM evaluation.
- Wrong checker, rejection, no approval/expiry, interactive start, manual step signal,
  old/unreviewed document version, nested/fan-out/retargeted execution, overridden
  parameters and missing/tagged-other execution access deny. Prove SSM numeric version,
  PassRole and request/resource-tag behavior using actual identities and CloudTrail.
- True or malformed/oversized/duplicate candidate, wrong profile/version/metadata,
  digest mismatch and changed bytes after review cannot submit. Independently verify
  the bytes and displayed approval request; a caller-supplied hash alone is not approval.
- GetAutomationExecution availability/metadata propagation, AppConfig read errors,
  concurrent deployments, throttling and uncertain StartDeployment outcomes never
  produce false success or automatic retries. After a timeout/unknown result inspect
  execution, CloudTrail and AppConfig before a fresh request. No exactly-once promise.
- Approval wait is bounded to 900 seconds and each script to 30, with one attempt.
  Confirm approval freshness and normal scheduling within its 60-second post-approval
  bound. If service propagation cannot satisfy it, investigate in this batch; do not
  quietly soften the bound or accept cached approval.
- Record sanitized execution/document/version/hash/change ID, distinct human audit
  attribution, policies reviewed, AppConfig deployment number/final state and false
  refresher observation. Retain according to reviewed account policy. Do not store
  credentials, raw SDK error bodies or unrelated execution data in tickets.

## Cost estimate and status

At AWS's published Automation rates checked during preparation, three steps cost
US$0.006, plus US$0.00003 per executeScript second. Two scripts using their full
30-second bounds would add US$0.0018: budget roughly US$0.01 per attempted full
execution, before AppConfig requests, CloudTrail/storage, taxes or region-specific
changes. Approval waiting has no script-duration charge. Failed/aborted steps may
still be billed. No additional compute, private endpoints or notification service
is introduced; validate actual account/region pricing and quotas before provisioning.
Source: https://aws.amazon.com/systems-manager/pricing/

Code/local/CI acceptance is separate from actual AWS verification. Approval operational
completion, future true changes, C3.1/C3.2 drills/confirmed SNS delivery, enforced
limiting/monitoring and live-money readiness remain pending.
