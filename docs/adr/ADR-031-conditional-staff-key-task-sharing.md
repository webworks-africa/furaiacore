# ADR-031 — Conditional ECS staff-key sharing and reader permissions

Status: prepared; local and CI acceptance pending. No AWS resources deployed.
Date: 2026-10-02

## Context

ADR-028–030 prepare the bounded receiver, trusted publisher and supervised image.
The private staging endpoint currently permits ECR layer reads only. The API
needs a current local bundle on each task, with explicit startup ordering and
without obtaining publisher writes or unrelated worker permissions.

## Decision

`StaffKeysEnabled=false` remains the workload default. When false, CloudFormation
removes the receiver, shared volume, API mount/dependency and reader managed-policy
attachment. All service counts remain zero. When explicitly enabled later, one
essential `staff-key-receiver` container uses the API's immutable image digest and
runs the real `staff-keys` command as UID/GID 1000. It receives no APP_KEY, database,
Redis or fake-rail secrets. It logs through the existing group with its own stream
prefix, uses init processing, and has a 30-second stop timeout.

The task-local `staff-keys` volume mounts at the exact Dockerfile VOLUME directory:
receiver read/write, API read-only. The image prepares ownership/mode 1000/0700.
Actual Fargate initialization remains required evidence, even though isolated
Docker sharing was verified in the preceding batch. Every replacement task starts
with a new empty volume; no durable shared/EFS cache or key timestamp restamping
is introduced. PHP health validates original publisher time and actual RSA keys,
with the existing maximum age of 3,600 seconds. Governance remains at 90 seconds.

The API depends on receiver HEALTHY. The receiver's StartTimeout is 120 seconds
(the container whose status is awaited), and its health interval/timeout/retries/
start period are 30/5/3/60 seconds. This dependency applies at task startup only.
After startup, essential-container health contributes to ECS task health and
service replacement. Health detection/replacement is not instantaneous; the
prepared verifier independently rejects expired bundles on use. Staff HTTP and
online Cognito session checking still remain disabled. No availability or
revocation timing guarantee is claimed without staging measurement.

## IAM and network boundaries

ECS provides a task IAM role, not independent IAM roles for containers in a task.
Both API and receiver therefore share the API task role and task ENI/security
group. A read-only mount is a filesystem restriction, not IAM or network isolation.
The receiver has no injected application secrets, but shares the task's network
reachability. This is acceptable for distribution of public signing keys within
the API task boundary; it must not be reused to distribute private signing keys.

A conditional managed policy grants only:

- `s3:GetObject` for the account-derived bucket's fixed `staff/cognito-jwks.json`.
- `kms:Decrypt` for the exact UUID-derived key ARN in the guarded staging account
  and af-south-1, only via regional S3 and the exact object encryption context.

No bucket listing, version reads, writes/deletes, direct KMS decrypt, secret reads,
AppConfig or SNS permissions are added. The managed policy is referenced by the
role's conditional ManagedPolicyArns, creating a CloudFormation creation dependency
before the task/service references the role. It does not have a separate Roles
attachment resource whose creation might race service startup. IAM propagation
and actual allowed/denied requests remain staging checks. Worker, refresher,
migration, bootstrap and execution roles keep their existing permissions.

Publisher S3 Bucket Keys remain disabled. Enabling them would replace the object
ARN encryption context with the bucket ARN and cause this narrow decrypt grant to
fail. Do not broaden the condition to repair that failure without design review.

The foundation independently defaults `StaffKeyReadsEnabled=false`. When enabled,
its existing S3 gateway policy adds one exact-object GetObject allowance using
`Principal: *` plus exact `aws:PrincipalArn` for the generated API task role name.
The account and region are derived from guarded deployment pseudo parameters.
ECR layer access stays intact; no routes, endpoints, public IPs or internet egress
are added. Endpoint allowance and IAM permission are both required. No new bucket
policy grant or cross-account access is introduced.

## Deployment inputs and ordering

The workload requires the reviewed StaffPoolId and publisher KMS key UUID only
when sharing is enabled. Its helper can consume optional publisher outputs,
validate bucket/object/issuer/KMS account and region, and derive those inputs while
always writing counts zero, RuntimeAcceptance=pending and StaffKeysEnabled=false.
Foundation exports cannot inject activation values. Duplicate/malformed exports
and mismatched account/region/digest are rejected. Reviewed output files are never
overwritten. This is offline preparation, not proof that resources actually exist.

Provisioning needs a deliberate staged update sequence: initial foundation with
key reads disabled; staff identity and disabled publisher; zero-count workloads
with reviewed key inputs/sharing enabled; obtain generated reader role name;
review/update the endpoint allowance; separately authorize publisher activation;
prove publication; finally authorize workload counts after all existing runtime
and governance prerequisites. Staff HTTP activation is a separate future change.
No step is executed by this batch or the input helper.

## Evidence and remaining work

Offline tests evaluate enabled and disabled branches, exact mount/dependency,
role/policy/context restrictions, endpoint conditions, unchanged workloads, input
validation and refusal to overwrite or activate. CloudFormation lint checks both
conditional configurations using synthetic typed inputs that are deleted after
validation and never used for deployment; these checks are not the AWS IAM policy simulator.
Existing mandatory real Redis/PHP tests and isolated Docker image checks remain
in CI. Staging must prove allowed receiver reads, denied other object/write/direct
KMS requests, Fargate volume permissions, healthy startup and replacement, rotation,
outage/expiry/recovery and resource headroom. C3.1/C3.2 actual staging/SNS delivery,
private Cognito session connectivity, reviewer PKCE/HTTP integration and live-money
readiness remain pending.

## Primary references

- https://docs.aws.amazon.com/AmazonECS/latest/developerguide/task-iam-roles.html
- https://docs.aws.amazon.com/AmazonECS/latest/developerguide/bind-mount-examples.html
- https://docs.aws.amazon.com/AmazonECS/latest/APIReference/API_ContainerDependency.html
- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-properties-ecs-taskdefinition-containerdefinition.html
- https://docs.aws.amazon.com/vpc/latest/privatelink/vpc-endpoints-s3.html
- https://docs.aws.amazon.com/AmazonS3/latest/userguide/UsingKMSEncryption.html


## Windows local-verification correction

The unchanged concurrent-reader test exposed intermittent rename failure on
Windows before this batch was committed. Windows sharing rules can prevent
replacement while a read handle is open. AtomicFileReplacement now performs at
most 25 same-directory rename attempts on Windows, with 2 ms between failures
(24 waits, 48 ms total scheduled waiting, plus validation and filesystem time).
POSIX keeps one attempt. Freshness/key validation runs before every attempt;
expiry aborts publication. No destination unlink, copy, overwrite-in-place or
reader relaxation is introduced. Persistent failure throws with the captured
native rename diagnostic attached; the caller's error handler is restored.
Existing installer finally cleanup and stable nonblocking lock remain intact.

The retry-policy tests simulate transient/persistent failure, then perform a real
rename; they also check expiry, native diagnostic reporting and handler restoration.
Production uses native rename and OS-selected policy, with no configurable fake.
The original real subprocess concurrent-reader test remains unchanged and must
pass on the user's Windows runtime. Production support still requires the local
POSIX Fargate filesystem. Windows retries are not proof of arbitrary filesystem
atomicity or an assurance that a persistently held handle can be replaced.

Reference: https://learn.microsoft.com/en-us/windows/win32/api/fileapi/nf-fileapi-createfilew
