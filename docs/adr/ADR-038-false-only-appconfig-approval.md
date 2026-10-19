# ADR-038: False-only staging AppConfig author/checker workflow

Status: prepared; complete local/CI acceptance and actual AWS verification pending.
Date: 2026-10-19. No provisioning, activation, execution or notification authorized.

## Context and scope

ADR-012 defines the AppConfig application, staging environment, strict boolean
profile and initial false hosted version. It creates no deployment. The roadmap
allows IAM author/deployer separation or Change Manager. AWS now documents Change
Manager as closed to new customers, so a new dedicated staging account must not
assume that service is available. Use ordinary Systems Manager Automation with IAM
separation. This first C4.3 batch covers only approved false-version submission.
A true candidate is rejected; broader flag changes require a separate reviewed batch.

No runtime PHP, ledger, idempotency, Redis, staff browser, workload credentials or
application activation setting changes. The shared freshness bound remains 90 seconds.
FINAL replay and denial without consuming new idempotency keys remain mandatory.

## Roles and identity

The new separate template accepts the staging account ID at deployment, fixes region
to af-south-1, and takes exact foundation AppConfig IDs and distinct Identity Center
role paths. Role trust derives the current account ARN and matches one exact SSO role;
no wildcard principal, foreign account, user-created role or Cognito token can assume
these roles. Identity Center's home region may differ from staging; its actual role
path is an input. No permission set or assignment is modified. Two unattached managed
policies allow only assumption of the new author/checker role, for later reviewed
Identity Center attachment. Federation MFA is an upstream prerequisite, not inferred
from aws:MultiFactorAuthPresent on a federated session.

The author may create hosted versions and start only the pinned numeric runbook
version. It cannot approve, deploy directly, delete versions, change profile/runbook
or chain into another role. The checker may inspect tagged executions and signal
approval/rejection, but cannot author, start executions, deploy or alter definitions.
Both receive narrowly scoped PassRole to the execution role with PassedToService=ssm,
including the dependent permission documented for inspecting executions; this does
not grant execution APIs. Mutating author/checker permissions are denied when disabled.

Only the SSM-trusted execution role may submit the deployment to the fixed application,
profile, environment and template-defined all-at-once strategy. Its AppConfig access,
execution metadata read, self PassRole and execution tagging are denied when disabled.
Trust checks source account and the same-account/region Automation execution ARN.
Human roles cannot tag/retag executions. The inspect script tags its own execution;
GetAutomationExecution and checker signals are scoped by that tag. The execution role
needs metadata/tag access to dynamic execution IDs in this account/region; it has no
SSM start, runbook edit, SNS, other workload or broad AppConfig mutation permission.

Different role paths are not proof of different humans. Before any activation, an
independent account owner must verify non-overlapping individual assignments,
prohibit shared accounts/credentials, MFA/session policy and audit attribution, and
remove broader direct AppConfig/SSM/PassRole paths from ordinary operator identities.
Administrators/provisioners/root with power to change IAM or definitions can bypass
these resource definitions. Account-wide guardrails and break-glass policy require
review of the actual organization/permissions, not an invented SCP attachment. Local
policy-contract tests are not AWS IAM simulation or account-wide enforcement evidence.

## Workflow and binding

ExecutionEnabled defaults false. IdentitySeparationAcceptance and
OperatorPermissionsAcceptance default pending; both must be explicitly attested
verified for the active IAM/script condition, with a matching CloudFormation rule.
These attestations record independent review; they are not automated proof. The
helper always emits false/pending, even if exports contain enablement fields. The script rejects disabled input before SDK creation.
The template creates definitions only: no deployment, association, schedule, webhook,
notification topic or invocation. An enabled deployment of this template is not
authorized by this batch.

The fixed Automation document has three steps:

1. inspectCandidate, Python 3.12, one attempt, 30 seconds. Read the actual execution
   from SSM and require Auto mode, exact execution/document/version, no parent or
   target fan-out, no truncated steps or overridden parameters. Interactive execution
   and manual step-input overrides deny. Tag only that execution, read the exact
   hosted version, verify returned application/profile/version/content type, bound
   content to 1,024 bytes, reject duplicate decoded keys and all values except the
   single exact flag set to JSON false, and compare SHA-256 of the original bytes.
2. independentApproval, aws:approve, one checker-role approval, 900-second timeout,
   failure aborts. The version, validated digest, fixed target and non-secret change
   ID identify the review. Approvers cannot be passed as execution parameters. No
   NotificationArn or SNS permission exists; review is out-of-band via scoped CLI; console listing privileges are not granted.
3. submitDeployment, one attempt, 30 seconds. Require Approved from the actual
   preceding step output and independently verify that SSM records one successful
   approval step ending within the last 60 seconds (aware UTC time; no future time).
   Repeat execution/mode/override checks and read/validate/hash the hosted version
   again before submitting. A changed byte, including newline normalization, denies.
   Existing version deletion/profile changes are also denied to both human roles.

Only ConfigurationVersion, CandidateSha256 and ChangeId are execution parameters.
No role, endpoint, resource, region, approval status, phase, payload or skip-step input
is exposed. ReviewedDocumentVersion is an infrastructure input pinned in IAM and
validated against actual SSM execution metadata; $DEFAULT/$LATEST are not accepted
for author invocation. A future authorized document update must review its actual
new numeric version and update the IAM pin consistently. Disabling IAM guards also
blocks historical enabled document versions; changing the default version alone
would not provide that protection.

SDKs use SSM service-role credentials and fixed official af-south-1 endpoints, no
static keys, no proxy override from the environment, connect timeout 2 seconds,
read timeout 5 seconds and one total attempt. There is no explicit retry of candidate
fetch or StartDeployment. SDK failures become generic errors without SDK payloads.
An uncertain start response is not safely retryable: inspect execution/CloudTrail/
AppConfig before any new request. No idempotency guarantee is claimed for AppConfig's
StartDeployment. Another execution always requires its own approval. A submitted
number is not a completed deployment; the operator must separately prove completion.

SSM metadata visibility/timestamps and numeric version/tag authorization are service
boundaries still requiring real staging tests. Missing or delayed metadata denies;
no cached success, softened time bound or blind retry compensates for it.

## Inputs, preparation and verification

Infrastructure preparation consumes reviewed foundation outputs and exact current
account SSO ARNs, rejects same/foreign/wildcard roles and invalid IDs, defaults version
1 for initial creation, and refuses overwrite. Candidate preparation validates a
bounded downloaded version file, numeric version and bounded non-secret ticket ID,
then emits only SSM input values. It makes no SDK call and supplies no approval.
Do not hash an author file unless its bytes have been verified against the hosted
version returned by AppConfig. Human review must confirm the displayed hash/target.

Tests use real hashing/parsing and fake external SDKs. They cover disabled behavior,
role separation, payload replacement, duplicate/true/oversized candidates, altered
metadata, interactive/targeted/overridden execution, stale/missing approval, scoped
trust and tagging, SDK timeouts/credentials/no retry, and exclusive helper output.
Embedded script must match its complete source. Full offline lint includes the new
template and all existing variants. No mock claims to validate AWS policy evaluation
or execute the aws:approve service action. Mandatory no-skip PHP/Redis, browser,
Pint/PHPStan, audits and both image checks remain part of complete local/CI acceptance.

Real account IAM/SSM approval rejection/expiry/direct-API denial, false deployment
completion, author/checker audit attribution and refresher observation are pending.
C4 approval operational completion, true flag authorization, SNS delivery, governance
outage/takeover drills, operational R1 and live-money readiness are not established.

## Primary sources

- https://docs.aws.amazon.com/systems-manager/latest/APIReference/API_StartChangeRequestExecution.html
- https://docs.aws.amazon.com/systems-manager/latest/userguide/automation-action-approve.html
- https://docs.aws.amazon.com/systems-manager/latest/userguide/automation-action-executeScript.html
- https://docs.aws.amazon.com/systems-manager/latest/APIReference/API_GetAutomationExecution.html
- https://docs.aws.amazon.com/service-authorization/latest/reference/list_ssm.html
- https://docs.aws.amazon.com/service-authorization/latest/reference/list_appconfig.html
- https://docs.aws.amazon.com/appconfig/2019-10-09/APIReference/API_GetHostedConfigurationVersion.html
- https://docs.aws.amazon.com/appconfig/2019-10-09/APIReference/API_StartDeployment.html
