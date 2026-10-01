# ADR-028: Bounded trusted Cognito key receiver

Status: Prepared; local integration and CI acceptance pending.
Date: 2026-10-01

## Context and scope

ADR-026 deliberately reads only an operator-controlled local key bundle. Isolated
API tasks already have S3 gateway connectivity, but no trusted staff-key publisher
or bucket has been provisioned or defined. This batch provides a complete receiving
component, with a production S3 transport and automated service-boundary doubles.
It does not claim complete distribution or enable authentication.

## Decision

Use the AWS SDK GetObject on the fixed staff/cognito-jwks.json key in a configurable
hyphenated lower-case bucket name. ExpectedBucketOwner pins the deployment-supplied
12-digit account ID. The client is fixed to af-south-1 with zero retries, 2-second
connect and 5-second HTTP timeouts. Request range bytes=0-65536 and read at most
65,537 bytes; reject empty, incomplete, non-stream or oversized responses. These
bounds constrain downloaded/processed data. The installer limits its input to
65,536 bytes independently and reuses TrustedCognitoKeys for semantic validation.

The real provider requires explicitly enabled staging and ECS workload credential
URI configuration. Use the ECS provider only; no local profile, static environment
keys or instance-provider fallback. SDK mocks use test-only credentials and make
no network calls. Creating service bindings makes no AWS request. The command's
normal invocation does not resolve the source or change files. An explicit --fetch
requests one bounded operation and exits nonzero on failure, with generic errors
that exclude SDK request/credential details and bundle contents.

The destination must be an absolute local file in an existing writable trusted
parent directory; do not create directories or accept URI wrappers. Reject target
or lock symlinks. Serialize publishers with a stable lock file and nonblocking
exclusive flock. Write to an exclusive random temporary file in the same directory,
set mode 0600, flush and fsync, then validate actual saved bytes using the request
reader's exact RSA/key/freshness rules. Replace the destination only after validation.
Clean temporary files and close locks even on failure; never unlink the lock inode.
Readers observe complete old or new files on the intended Linux task-local POSIX
filesystem. Windows tests verify replacement behavior but do not establish Linux
operational filesystem properties. Do not use NFS/EFS for this mechanism.

Keep original bytes and fetched_at. Repeated downloads cannot manufacture a new
publisher timestamp or extend freshness. Invalid source updates do not replace
last usable data; that retained data still becomes unusable when stale. A corrected
valid source can recover. Do not append retired keys or keep a second verifier
fallback. Trust in the fetched_at timestamp comes from the future publisher and
its AWS write permissions, not from the timestamp field itself. This receiver is
not a durable rollback ledger: valid earlier publisher bytes within the freshness
bound are not independently rejected by version history.

## Remaining infrastructure and security boundary

C4.2b3b must define a new versioned, private, encrypted bucket, a narrowly authorized
publisher that fetches only the configured Cognito issuer's HTTPS JWKS endpoint,
publication/failure telemetry and a supervised receiver inside each consuming task.
It must grant only exact-object GetObject to the receiver, prohibit API writes,
and review owner/endpoint/KMS restrictions. API containers should read the shared
bundle volume read-only; a receiver must own a private writable directory. Those
roles, mounts, schedules and publisher protections are not created or assumed here.
The existing private S3 gateway is useful connectivity, not permission or provenance.
No task/container command or workload role is changed in this batch.

Freshness remains independently bounded: Cognito keys at most 3,600 seconds;
shared money-governance snapshots at most 90 seconds. HTTP staff authentication,
STAFF_COGNITO_SESSION_CHECK_ENABLED and staged workload activation are unchanged.

## Acceptance and operational evidence

Real RSA tests verify initial install, rotation and removed-key rejection. Invalid,
stale/future/duplicate bundles, oversized responses and unavailable destination
preserve the last file and clean temporary files. Test contention and release with
nonblocking locking. A real subprocess reads during repeated publication, with
5-second worker and 7-second parent bounds and forced cleanup on failure. No
integration skips or mocked cryptographic verifier are introduced.

Command tests cover no-fetch, environment/flag guards, workload-credential guard,
one-shot installation, service failure, stale data and recovery. PostgreSQL/Redis
regressions and full CI remain mandatory before acceptance. There is no new schema,
grant or Composer dependency. No resources, notifications or credentials are created.
Actual trust/provenance, permissions, Linux task-local sharing, process-kill
recovery, scheduled refreshing, rotation, stale rejection and recovery require
separately authorized staging evidence. Key distribution is not operationally
complete and this does not establish live-money readiness.

References:
- https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/ecscredentials-provider.html
- https://docs.aws.amazon.com/aws-sdk-php/v3/api/class-Aws.S3.S3Client.html
- https://www.php.net/manual/en/function.flock.php
- https://www.php.net/manual/en/function.fsync.php
- https://www.php.net/manual/en/function.rename.php
