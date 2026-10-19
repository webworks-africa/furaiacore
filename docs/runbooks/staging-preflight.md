# Staging preflight and evidence handoff

Status: offline preparation only. No account resources, IAM assignments, uploads,
notifications or deployments are authorized by this document or its report.
C4.3a user local acceptance and both CI jobs were confirmed green. Staging evidence
is still pending. Use ADR-012 and ADR-038 with the component runbooks.

## Batch acceptance

Run infrastructure/tests/verify_staging_preflight.ps1 in Windows PowerShell with
the existing PostgreSQL, real Redis and Docker Linux setup. It runs focused Python
contracts followed by the complete prior fail-fast acceptance chain: browser/Node,
PHP regressions/full no-skip suite, Pint, PHPStan, infrastructure lint/contracts,
audits and isolated image checks. No AWS credentials or SDK calls are needed.
CI's existing infrastructure discovery runs these contracts on every push; both
CI jobs must pass for the committed batch. Do not bypass real Redis or browser tests.

## Offline input review

The tool reads only the six checked-in staging templates and local explicit
CloudFormation parameter arrays. Parameter names are foundation, staff-identity,
staff-key-publisher, staff-session-broker, appconfig-approval and workloads.
Supply each selected file as one --parameters NAME=PATH argument. Paths with spaces
must be quoted as a whole argument. Run --help for syntax.

Required account ID is supplied by the operator. An inventory without parameter
files is useful before provisioning: run Python infrastructure/staging_preflight.py
with --account-id and the reviewed 12-digit account ID, optionally --output with a
new local report path. No account ID is hard-coded or inferred. It will report
missing inputs and return 1. Some outputs cannot exist until authorized earlier
stacks are provisioned; the missing list is expected, never an instruction to
invent IDs or silently reuse another account's infrastructure.

| Exit | Meaning |
| --- | --- |
| 0 | All six templates have locally complete inputs with the implemented disabled-input checks; NOT AWS validation or deployment authorization |
| 1 | Structured report produced, but required inputs are missing or checks fail |
| 2 | Malformed/unknown/duplicate input, secret parameter, unreadable file or exclusive output creation failure |

Only explicit ParameterKey/ParameterValue string rows are accepted. Previous-value
rows, duplicate JSON keys/parameters, unknown fields, oversized files and NoEcho
values are rejected. Secret references belong in the established parameter fields;
never pass secret contents. Reports contain parameter names, error categories and
source/resolved-input SHA-256 digests, not input values, local paths or account ID.
Hashes are review bindings, not cryptographic proof of provenance. Protect reports
and parameter files as operational metadata; keep them outside git and release ZIPs.
The report refuses overwrite. Re-run into a new path after any source/input change.

Checks include declared patterns/allowed values/lengths/integer bounds; required
inputs/defaults; selected-account ARN/image scope; immutable image digest; canonical
IPv4 subnet containment/non-overlap; two distinct syntactically regional AZ names;
matching pool/client/AppConfig IDs across provided stacks; different author/checker
role paths; zero workload counts, false enablement flags and pending attestations.
This batch intentionally reviews disabled definitions only. It rejects even a
previously reviewed enabled HTTPS/key/session input: later activation needs its own
reviewed change set and existing component-specific validators. Reports never
mark operational evidence verified and cannot be used to activate anything.

It does not implement the CloudFormation Rules/intrinsic-function engine or AWS IAM
policy evaluation, resolve SSM parameters, inspect remote state, prove DNS/TLS,
check current engine patches/orderability/quotas/costs, compare CIDRs to real networks,
verify image scan results or authenticate people. Run validate_staging.py too; actual
account/region/service checks require a later authorized read-only AWS session.
Do not use a zero exit as a substitute for those checks or review a changed input
file against an old report. Digest review should use the same checked-out source.

## Provisioning dependency order and stop points

Every row below is a future separately authorized action. No executable deployment
commands are supplied. Review expected costs in staging-foundation.md and the
component runbooks; an offline report is not a current pricing quote.

| Phase | Inputs and review | Stop/evidence before advancing |
| --- | --- | --- |
| Account review | Dedicated staging account/af-south-1; AZs, subnet connectivity plans, service availability, patched orderable engine minors, quotas, budget and owners | Independent change-set/provisioning permissions review; no application principal can provision |
| Disabled foundation | Foundation parameters; planned private reviewer hostname/certificate and Identity Center access reviewed separately | Actual private placement, encryption, protected RDS/Redis, endpoint policies, relay identity and no public data-plane access |
| Staff definitions | Exact managed-login redirect/logout/origin; Cognito pool, key publisher and session broker references | Keep publisher, broker, staff HTTP and workload activation disabled; verify cross-stack identity, KMS/S3 and private invocation controls |
| Approval definitions | AppConfig foundation IDs; exact author/checker Identity Center paths; reviewed numeric document version | Keep ExecutionEnabled false and both attestations pending; independently verify distinct humans and broader alternate permissions before any later activation |
| Image and zero-count workloads | Reviewed source/lock/base digests/CA; authorized build, scan and ECR push; generated exact secret/output references | Immutable current-account image, zero counts, disabled inputs and independently reviewed task roles/network placement |
| Database initialization | Separate authorized bootstrap and migration tasks with correct credentials, private subnets and security groups | Exit codes, schema/grants and real locked-runtime positive/negative flow evidence; investigate partial bootstrap rather than rerun blindly |
| Controlled activation | Explicit authorization and evidence for each component-specific flag, definition version and attestation | Real trusted-key rotation/current session validation; independent false approval and completed false deployment; refresher first, then API/worker only after prerequisites |
| Operational drills | Approved bounded outage/recovery plan, owners and rollback/abort criteria | Real Redis lease takeover/stale rejection/recovery, disabled-gate FINAL replay/new-key preservation, audit/outbox/rail recovery and backup restore |
| Alerts | Authorized SNS topic, confirmed email recipient/subscription and scoped probe task/endpoint | Actual received probe and CloudWatch alarm delivery; do not mark C3.2 operational from fake transports or template lint |

Foundation deployment creates billable resources even with service counts zero.
Do not confuse disabled application flags with a free infrastructure dry run.
The reviewed optional private HTTPS mode must be selected before real browser SSO;
localhost HTTP tunneling is not proof of the real private TLS/callback path.

## Evidence record

For each report requirement, retain: requirement ID, pending/verified/failed status,
account/region and exact source commit/template/input digests, responsible owner,
independent reviewer, UTC execution time, sanitized observed result and reference
to durable evidence. A missing artifact remains pending; a failed check remains
failed until the defect is fixed and rerun. No credentials, bearer/refresh tokens,
secret values, raw SDK bodies or customer data belong in evidence. Do not fabricate
an evidence link or mark a requirement verified merely because a local test passed.

Runtime onboarding/holds/transfers/KYC/manual-adjustment, maker-checker and recovery
code was accepted in earlier local/CI batches; actual staging execution under the
locked role remains required. Local code acceptance, staging verification and
live-money readiness are separate statuses. Rate enforcement/ADR-004, monitoring,
restore drills, real KYC/rail and live-money authorization remain outstanding.
