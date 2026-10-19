# ADR-012: Dedicated private AWS staging foundation

Date: 2026-09-30
Status: C4.1 locally and CI verified; staging operational verification pending

## Context and authorization

The user specified a dedicated staging AWS account, new infrastructure,
account ID supplied at deployment, private API access, authenticated reviewer
access and private RDS/Redis. Preparing complete IaC and local validation is
authorized. No resource creation, external account changes, deployments,
real-money activation or notification sends are authorized.
Laravel 12 upgrade Batch 03 passed local checks and CI, as confirmed by the user.

## Decision

Use CloudFormation JSON with two stacks: foundation and workloads. Pin the
region to af-south-1 and check supplied account ID against AWS::AccountId.
Build for Linux/x86_64 with digest-resolved PHP/Composer images and the
reviewed composer.lock. Runtime tasks execute as UID/GID 1000.

Four isolated subnets span two supplied availability zones. There is no IGW,
NAT, public task address or public ALB. Seven interface endpoints in both
application subnets provide ECR API/DKR, Logs, Secrets Manager, AppConfig
Data, SSM and SSM Messages. An S3 gateway endpoint allows ECR layer reads.
The supplied regional S3 prefix-list ID permits HTTPS egress to that endpoint.
RDS PostgreSQL 17 and Redis OSS 7 use only the two data subnets.

Reviewer access uses a private EC2 SSM relay with no inbound rules. A custom
Session document fixes the internal ALB hostname and remote port. The
reviewer policy allows this instance/document only and must be assigned to
an MFA-protected staging IAM Identity Center permission set. That assignment
is an explicit provisioning input, not created here. No SSH key is used.
The relay security group cannot reach RDS/Redis. Application bearer-token
checks still apply after tunnel authentication. Port forwarding payloads
cannot be session-logged; CloudTrail records control-plane actions. Verify
session identity/termination permissions with the actual federated principal.

The tunnel is encrypted to the relay. Relay-to-ALB and ALB-to-API use HTTP
inside the isolated network. This is not end-to-end TLS for HTTP. Internal
HTTP TLS would require separately managed certificates/hostname inputs and
is not claimed by this batch. RDS uses verify-full with the included official
RDS CA bundle; Redis uses TLS with its platform certificate trust store.

RDS uses Multi-AZ, encryption, seven-day automated backups, deletion
protection and snapshot-on-delete. Redis uses two nodes, automatic failover,
TLS, AUTH, encryption, noeviction and seven-day snapshots. Redis snapshots
are not financial backups or durable governance authority.
ECR is immutable, encrypted and scans on push. Secrets and keys are retained.
A CloudTrail bucket is private, encrypted, versioned and retains events for
365 days; the trail covers management events and validates log files.
ECR, logs and audit storage retain resources on replacement/deletion.

Separate API, worker, refresher, migration and bootstrap task/execution roles
are defined. Task roles have no AWS API privileges except the refresher's
scoped AppConfig Data reads. Execution roles can pull only this repository,
write only this log group, and retrieve only workload-specific secrets.
Admin DB secret is available only to bootstrap; migrator secret only to
migration/bootstrap. The app role receives neither. SDKs use workload
credentials. No SNS publishing permission is introduced by C4.1.

The AppConfig foundation defines application furaia, environment staging,
profile monetary-flags, strict boolean schema and an initial false hosted
version. It intentionally has no AppConfig Deployment resource. An approved
false-version deployment must precede activation; author/deployer separation
and two-person approval are prepared in ADR-038 as a disabled false-only workflow;
actual account identity/approval/false-deployment evidence remains pending. Governance freshness
stays exactly 90 seconds. Refresher services run the long-lived command,
never --once, and two replicas can later exercise lease takeover.

API uses Apache and /up liveness. The worker runs actual outbox dispatch,
hold expiry and maker-checker expiry, each with a bounded child process;
ECS supervises it. Scheduler/daily reconciliation orchestration remains a
later operational batch. Worker heartbeat is written only after successful
cycles. Refresher health proves child-process liveness only, not loop progress
or fresh publication. Snapshot freshness rejection and C3.2 alarms remain
separate. No health probe makes AWS calls. Logs are JSON stderr in one shared
group; CLI status/access logs may be plain text, which do not match JSON metric
filters. Blocking log delivery favors audit visibility and may block workloads
during a log outage; exercise that failure mode in staging.

## Deployment blockers and limits

All ECS desired counts default zero. A CloudFormation rule requires explicit
RuntimeAcceptance=verified before any count is nonzero. This is an operator
attestation and not a substitute for test evidence.

Existing grants deny writes required by PostgresBalanceGateway and
HoldExpiryService to account_balances. ADR-013 prepares a zero-only initializer
and limited synthetic onboarding grants; commit d24a3f1 passed local/CI.
ADR-014 prepares controlled hold transitions and submission/expiry serialization;
actual local database and CI acceptance remain pending.
Governed KYC and journal update permissions still need runtime-role review.
Do not fix this by granting posted-balance UPDATE or supplying migrator
credentials to API/worker. Resolve through a separate related ledger/runtime
batch and exercise entire workflows on furaia_app before activation.

Existing outbox leases have no expired-LEASED reclamation; committed inbox
state before rail submission may strand retries after a crash. Worker time
bounds do not resolve these financial recovery defects. The existing
GovernanceRefreshFlagCommand --once path requests stop before any cycle;
C4.1 does not use it. These are explicit remaining acceptance items.

No code weakens the financial database role, changes ledger posting,
idempotency, callbacks, hold semantics or the existing test assertions.
Sandbox customer tokens are enabled only inside this isolated staging
network. Staff synthetic authentication defaults disabled pending Cognito.
This foundation is not evidence of live-money readiness.

## Verification

cfn-lint 1.57.1 passed both stacks for af-south-1 with no errors/warnings.
Nine offline security contract tests passed. Bash entrypoint syntax and
Python compilation passed. The included CA bundle was downloaded over HTTPS
from AWS's published truststore. User-run PHP syntax, Docker image build/smoke checks, Pint (327 files),
PHPStan and the full application suite passed (287 tests, 912 assertions,
no skips). The user confirmed C4.1 CI green on 2026-09-30. The smoke
runner uses --init to match ECS initProcessEnabled; current, stale and
future worker heartbeat and live refresher PID checks passed. This
preparation workspace itself has no PHP or Docker. No account/API/resource validation
has been performed against a staging account.

## References

- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-elasticache-replicationgroup.html
- https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.SSL.html
- https://docs.aws.amazon.com/systems-manager/latest/userguide/session-manager-schema.html
- https://docs.aws.amazon.com/AmazonECS/latest/developerguide/ecs-iam-role-overview.html
- https://docs.aws.amazon.com/AmazonECS/latest/developerguide/healthcheck.html
