# ADR-032 — Prepared staging staff session broker

Status: locally and CI verified on 2026-10-02, confirmed by the user. No deployment or
staff authentication activation. Decision approved by the user on 2026-10-02:
retain managed login and prepare a bounded session-check service with public
Cognito connectivity confined to that service.

## Context

The dedicated staff pool has a managed-login domain, public authorization-code
client, MFA and passkeys. API workloads have no internet route. The prepared
resolver currently uses GetUser after local signature/claim checks and before
local ACTIVE staff/immutable binding resolution. Every resolution requires a
fresh positive match, without cached authorization.

AWS's current Cognito PrivateLink guide is internally inconsistent: its flow
table and operational modes require domain-free pools, while its supported
operations section says SDK API requests can use PrivateLink even when a pool
has a domain. Do not infer a verified domain-enabled GetUser private path from
that page. Managed login/OAuth domain endpoints themselves are not supported
through PrivateLink. Preserve the agreed managed-login design instead of
removing the domain or giving isolated API tasks public egress.

Source reviewed 2026-10-02:
https://docs.aws.amazon.com/cognito/latest/developerguide/vpc-interface-endpoints.html
https://docs.aws.amazon.com/cognito-user-identity-pools/latest/APIReference/API_GetUser.html

## Decision and this batch's boundary

Prepare a non-VPC Lambda with its standard managed internet connectivity and a
fixed af-south-1 Cognito endpoint. It accepts exactly one access_token property.
No request chooses a pool, client, endpoint, region or URL. Size/encoding,
configured issuer/client, access-token use, expiry, UUID subject and required
scopes are guarded before client construction. These decoded JWT claims are
routing guards, not independent signature verification. Cognito GetUser must
successfully authenticate the exact unchanged bearer and return exactly one
matching sub. Recheck expiry after the call. Only schema/valid/subject leave the
broker; all failures return schema 1, valid false with no subject or error detail.
No events, bearer tokens, returned attributes or SDK exception text are logged.

Use the real boto3 transport with UNSIGNED bearer-authorized GetUser, no SDK
credential discovery, no configured proxy, no retries, one-second connect and
two-second read timeouts. Lambda's five-second invocation timeout supplies the
outer bound; client socket limits alone are not a wall-clock proof. Reserved
concurrency is five. Throttling or platform failure must fail closed in the
future caller. No positive or negative authorization cache is added.

The execution role has only own log stream creation/writes. GetUser has no IAM
permission grant: Cognito authenticates the bearer. There is no Lambda public
URL, API Gateway, schedule, event source, resource permission or API invoker
policy in this stack. Existing account administrators' IAM privileges are not
revoked by that absence. The handler defaults disabled, including manual calls.
Account, region, pool and exact client are deployment inputs/guards. Runtime is
Python 3.12/arm64, 128 MiB, logs retained 30 days with retained log-group resource.

## Remaining related wiring

The next batch must add a dedicated private Lambda interface endpoint, restricted
network path and exact-function Invoke policy for the API task role, together
with the real bounded PHP invocation transport. It must reject async invocation,
FunctionError, malformed/oversized responses and stale/expired results; preserve
local JWT verification before invocation and current local permissions after it.
No generic relay, token persistence, API NAT, cross-account function or runtime
static AWS keys are acceptable. The API and key receiver share a task role/ENI;
that boundary cannot be called per-container isolation.

Workload service counts, staff HTTP/session flags, key freshness 3,600 seconds
and governance freshness 90 seconds are unchanged. HTTP/PKCE integration and
session-check activation remain later work. No complete SSO claim follows from
this standalone prepared component.

## Evidence and acceptance

Offline tests use a fake Cognito client and fake SDK construction only. They
verify input/configuration guards, one unchanged bearer request, uncached checks,
expiry during calls, response mismatch/duplication/malformed attributes, service
failure, secret-free denial, disabled handler, SDK limits and least-privilege
infrastructure. Embedded Lambda source must exactly match the reviewed file.
The ordinary template validator and mandatory CI contracts include this stack.
Existing PHP, real Redis, style, static analysis, full no-skip suite, isolated
container checks and audit remain required; no tests are relaxed.

Actual token validation, disable/revoke/logout, concurrency/throttling, private
Invoke IAM/endpoint behavior, bounded end-to-end latency and absence of secrets
in platform logs require explicitly authorized staging evidence. This batch does
not create resources, call AWS, enroll users, send notifications or enable money.


## Acceptance record

Complete Windows acceptance passed: full suite 548 / 3,516 without skips, all
77 infrastructure contracts/lint/CA checks, PHPStan, audit and both isolated
container checks. The user confirmed green CI. Private invocation/HTTP integration
and actual staging authorization, revocation and latency evidence remain pending.
