# Private staging foundation: preparation and provisioning order

Status: templates prepared; offline lint/security checks passed. Docker/PHP,
local container/application tests and C4.1 CI passed, confirmed by the user. Nothing has been provisioned.

## Files and validation

CloudFormation: infrastructure/cloudformation/staging-foundation.json and
staging-workloads.json. Container: root Dockerfile/.dockerignore and files
under infrastructure/container. Requirements: infrastructure/requirements.txt.
Offline tests: infrastructure/tests/test_staging.py. Bounded container checks:
infrastructure/tests/check_container.py. Local workload input generator:
infrastructure/prepare_workload_parameters.py. Design and blockers: ADR-012.

No AWS credentials are required for local validation. Do not run deployment
commands during this batch. Do not commit any .env, secret values or generated
credential files. All parameter fields below are deployment inputs, not
substitution placeholders embedded in templates.

## Required inputs before any deployment

| Input | Source / constraints |
| --- | --- |
| ExpectedAccountId | Dedicated staging account ID, 12 digits; never production |
| Region | af-south-1, enabled in the staging account |
| AvailabilityZones | Two distinct available AZs in that account/region |
| Four subnet CIDRs and VpcCidr | Defaults 10.42.0.0/16 with app .10/.11 and data .20/.21 /24s; validate non-overlap with future connectivity |
| DbEngineVersion | Exact currently patched supported PostgreSQL 17 minor; verify orderable Multi-AZ db.t4g.small availability |
| RedisEngineVersion | Exact currently patched supported Redis OSS 7 minor; verify cache.t4g.small availability |
| S3PrefixListId | af-south-1 managed S3 prefix list, queried read-only |
| RelayAmi / RelayInstanceType | Default latest AL2023 x86_64 SSM AMI parameter and t3.micro; record resolved AMI, verify current SSM Agent >=3.1.1374.0 |
| Workload foundation outputs | VPC/subnets/SGs, cluster, target group, repository, secret/key ARNs, DB/Redis hosts and AppConfig IDs |
| ImageUri | Scanned digest in dedicated account ECR; no mutable tag |
| Base image digests | Resolve PHP 8.2 Apache Bookworm and Composer 2.8 image digests, record with release |
| Reviewer access assignment | MFA-protected staging Identity Center users/groups and permission set to attach ReviewerPolicy; confirm federated session prefix/termination rights |
| Provisioning principal | Reviewed permissions for CFN/IAM/KMS/EC2/RDS/Redis/ECR/Logs/SSM/AppConfig/S3/CloudTrail; application/reviewer roles cannot provision |
| RuntimeAcceptance | pending until locked-role workflows and prerequisite evidence pass |
| Desired counts | Defaults all zero; later API=1, worker=1, refresher=2 for takeover exercises |
| Approval and operational ownership | Named account administrator, infrastructure approver, AppConfig author/checker, approval-definition owner and outage-test owner |

The account must support service-linked roles and have sufficient quotas.
Check private endpoint availability and policies in af-south-1 before
provisioning. Endpoint policies currently rely on IAM for API authorization;
security groups restrict endpoint reachability. Review organization SCPs.
Public DNS API hostname or TLS certificate is not required for the initial
fixed SSM tunnel. The private HTTP segments are documented in ADR-012.

## Provisioning order (requires later explicit authorization)

1. Confirm the account/region and approvals, budget, ownership and IAM Identity
   Center access. Review a foundation change set including IAM changes, subnet
   placement, encrypted resources, retention and deletion protections. This
   review does not itself authorize execution.
2. After authorization, provision foundation. It creates private infrastructure
   and generated encrypted secrets, but no running application services. Obtain
   outputs using describe-stacks. Never print or export secret contents into
   tickets, source or command history.
3. Attach ReviewerPolicy to the approved staging permission set. Confirm the
   relay registers in SSM and review CloudTrail. A private relay has no SSH or
   database access. Test a fixed API tunnel after an API target becomes healthy.
4. Build from the reviewed source/lock, recording base image digests and CA
   bundle hash. Inspect dependencies, scan the resulting image and review scan
   findings. Push only after separate authorization; record ECR ImageUri digest.
5. Generate workload parameters locally from exported foundation outputs:
   run infrastructure/prepare_workload_parameters.py --help for required flags.
   It validates the image account/region/digest and defaults all counts zero.
   Provision workload task definitions/services at counts zero after authorization.
6. Run BootstrapTask once in application subnets with MigrationSg, public IP
   disabled. It receives only admin and new role passwords, provisions restricted
   furaia_app/furaia_migrator and pgcrypto, then exits. Exit 0 must be recorded.
   It refuses to rerun if either role already exists; a partial/manual setup needs
   investigation rather than blind retries or password resets.
7. Run MigrationTask once with the same network placement. It applies migrations
   then runtime grants using only the migrator secret. Record task exit status.
   It never calls migrate:fresh or seeds financial data automatically. Review
   staging fixture/onboarding setup separately; empty databases lack currency,
   legal entity/chart and product data required for meaningful financial flows.
8. Earlier local/CI batches addressed the identified ADR-012 runtime-role defects.
   Prove the accepted implementation in actual staging: onboarding,
   account opening, holds, posting, payouts, callbacks, idempotency replay,
   reconciliation and staff workflows on furaia_app. Negative role permission
   tests alone are not sufficient. Capture application and database evidence.
9. Before the initial false AppConfig deployment, use the separate disabled
   author/checker foundation and preparation requirements in
   docs/runbooks/appconfig-false-approval.md (ADR-038). It does not deploy on
   provisioning. Activation, distinct human assignments, actual IAM/SSM controls
   and false deployment completion need independent review and separate explicit
   authorization; do not bypass this path with a direct deployment command.
10. Only after those prerequisites and deployment authorization, attest
    RuntimeAcceptance=verified and set desired counts. Start refresher first,
    check Redis publication and its 90-second age bound; then worker/API.
    Use two refresher replicas to test lease takeover. IAM denies AppConfig
    access for API/worker; only refresher can fetch the configuration.
11. Exercise dependency outages, stale/future/malformed data, standby takeover,
    fail-closed new commands, FINAL replay and recovery. Verify every claimed
    operational outcome; do not infer it from process health or template lint.
12. Provision/configure existing C3.2 alarm definitions separately once the SNS
    topic and confirmed email subscriber are supplied. SNS probe requires a
    separately scoped one-off verification role/task and private SNS endpoint;
    API/worker/refresher roles in C4.1 intentionally have no SNS publish rights.
    Actual SDK and CloudWatch alarm deliveries and received email must be
    evidenced before C3.2 operational completion. No sends are authorized now.

## Authenticated reviewer access after provisioning

Use AWS CLI v2, Session Manager plugin and the approved Identity Center profile.
The operator supplies profile, Relay output and ApiTunnel document output to
aws ssm start-session. Supply localPortNumber only; remote hostname/port is
fixed by the document. Browse http://localhost:8080/up or use a local API
client. Financial endpoints require separately issued short-lived sandbox
bearer tokens. Staff endpoints remain disabled until dedicated Cognito work.

The reviewer policy supplies no shell, RunCommand, DB, Redis or secret access.
Permission-set assignment, session identity/termination, MFA, CloudTrail
StartSession records and session timeout behavior must be verified with real
reviewer identities. SSM port forwarding does not record request payloads.
Application audit and request IDs remain separate evidence.

## Health, logging and recovery

API /up is liveness, not proof of database/Redis readiness. Worker heartbeat
must come from a completed dispatch/expiry cycle; stale and future heartbeats
fail its health check. Maximum three commands of 60+5 seconds each fit its
240-second health bound/start period. ECS stop timeout is 120 seconds.
Refresher health tests live child PID only; alerting on publication freshness
and log pipeline failure must be separately verified. PID health cannot prove
progress. Graceful SIGTERM/lease release and forced expiry takeover require
staging tests, not just shell traps.

Structured Laravel logs go to stderr with Monolog JsonFormatter; API access
and CLI status logs may be plain text. One shared log group allows C3.2 metrics
to aggregate events. The container awslogs driver is blocking; test outage
behavior. Account management events are recorded in CloudTrail, not the
immutable application audit chain. No deployed recovery/RPO/RTO claim is made.

ADR-022 outbox expiry recovery and token fencing passed local and CI acceptance;
process-kill staging drills remain required. Stop old workers before its
migration/code switch; mixed versions are unsafe. ADR-023 prepares conservative
rail SUBMITTING recovery and atomic inbox completion, now locally and CI verified;
independent provider/process-kill evidence remains pending. ADR-024 prepares audit
serialization; stop old writers before its migration and code switch. Audit
contention/deadlock and rollback drills remain required in staging. UNKNOWN/manual resolution,
callback ordering and finality require separate work before real rail activation.
Do not label the supervised worker financially crash-safe from these checks.
ADR-021's bounded --once repair passed local and CI acceptance. --once is a diagnostic single
attempt, not the supervised workload or proof of staging freshness/takeover.
Do not schedule repeated one-shot invocations to replace session-preserving
supervision. The upstream polling interval still governs the long-lived worker.

## Expected costs and budget assumptions

Planning allowance: USD 400-750/month for continuously running small staging,
730 hours/month, API=1, worker=1, refresher=2, Multi-AZ RDS and two Redis nodes.
This is an engineering budget estimate, not a retrieved af-south-1 quotation.
Approve a region-specific AWS Pricing Calculator estimate before provisioning.
No pricing/usage API was called against the account. Taxes/support and traffic
spikes are excluded. Idle zero-count services still incur infrastructure costs.

| Component | Cost drivers / rough budget allowance per month |
| --- | --- |
| Private endpoints | 7 endpoints x 2 AZs x 730 hours x regional rate + processed GB; allow $150-250 |
| RDS | Multi-AZ db.t4g.small, 30 GB gp3, backup excess/storage growth; allow $100-180 |
| Redis | Two cache.t4g.small nodes, snapshots; allow $60-120 |
| Fargate | Four 0.25-vCPU / 0.5-GB tasks x 730 hours x CPU/memory rates; allow $40-80 |
| Internal ALB | ALB hours and LCUs; allow $25-45 |
| Relay and ancillary services | t3.micro/EBS, logs, ECR/S3, KMS, secrets and AppConfig; allow $25-75 |

Line-item allowance range totals $400-750. Log ingestion, database burst
credits, storage autoscaling to 100 GB, snapshots retained after deletion,
interface endpoint processing and image/log retention can increase costs.
There are no NAT, public IPv4 API or Client VPN endpoint charges in this design.
Stopping tasks does not stop endpoint/RDS/Redis/ALB/relay charges. Multi-AZ is
intentional to support staging failure exercises. Decide any cheaper topology
as a reviewed change rather than silently disabling these controls.

Pricing references, checked 2026-09-30:
https://aws.amazon.com/fargate/pricing/
https://aws.amazon.com/rds/postgresql/pricing/
https://aws.amazon.com/elasticache/pricing/
https://aws.amazon.com/vpc/pricing/
https://aws.amazon.com/elasticloadbalancing/pricing/

## Cleanup

Deletion protection on RDS/ALB must be explicitly reviewed and removed before
stack deletion. RDS/Redis snapshots and retained ECR/secrets/KMS/log/S3 objects
can keep billing after stack deletion. Inventory retained resources and verify
backup requirements before any removal. No cleanup or deletion is authorized
by this preparation batch.


## Conditional staff-key distribution preparation

ADR-031 and [the staff-key sharing runbook](staff-key-task-sharing.md) add optional
API-task receiver/mount/IAM and gateway-policy definitions. Both enablement inputs
default false; all workload counts stay zero and staff HTTP/session checks remain
disabled. Provisioning must first create zero-count reviewed workloads to obtain
the generated API reader role name, then review the exact endpoint allowance,
publisher activation and finally workload activation under separate authorization.
The workload helper can accept `--staff-key-outputs`; it validates reviewed exports,
refuses overwrite and ALWAYS writes counts zero, acceptance pending and key sharing
false. Inspect that runbook's additional inputs, shared task IAM/network boundary,
headroom/cost drivers and actual staging evidence before deployment.

## Prepared private staff session invocation

ADR-033 adds a separate optional Lambda interface endpoint with API-only TCP 443,
exact role/function policy and endpoint-pinned API Invoke permission. Defaults
remain disabled and service counts zero. Use the staged order in
`private-staff-session-invocation.md`: obtain the zero-count API role first,
create the reviewed endpoint next, then opt in to the workload grant using its
actual ID. Managed login remains, HTTP/session activation and actual staging
verification remain pending. The endpoint has per-AZ hourly/data charges even
when workloads and broker execution are disabled. No resources are created now.


## Prepared private reviewer HTTPS option (ADR-035)

The original fixed HTTP tunnel is only a disabled-HTTPS preparation path. The
new default-disabled ReviewerHttpsEnabled option prepares exact-host internal
ALB TLS/private DNS and fixed local/remote 443 SSM access; enabled mode removes
HTTP listener/document/relay rules. Review existing certificate/account/domain
and exact Cognito redirect inputs via private-reviewer-https.md before any
separately authorized deployment. Staff authentication/counts remain disabled.
Do not treat localhost HTTP as a managed-login callback or claim reviewer SSO
operational from these templates. PKCE and actual staging evidence remain pending.

## Consolidated offline preflight

Use docs/runbooks/staging-preflight.md and infrastructure/staging_preflight.py to
inventory required inputs and review disabled parameter sets. Report completion
never authorizes provisioning or substitutes for actual AWS and runtime evidence.
