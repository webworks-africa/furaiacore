# ADR-033 — Private staging staff session invocation

Status: prepared; complete local acceptance and both CI jobs pending. No AWS
resources, users, invocations or staff HTTP activation are authorized by this batch.

## Context and decision

ADR-032 retains managed login and prepares a disabled non-VPC Cognito session
broker. Isolated API tasks need a private authenticated invocation path; direct
public Cognito egress and an assumed domain-enabled Cognito PrivateLink path are
not acceptable substitutes. Add a dedicated Lambda interface endpoint, restricted
API network path, exact-function IAM and the real synchronous PHP transport.

AWS documents private Lambda Invoke, private DNS, endpoint policies and billing:
https://docs.aws.amazon.com/lambda/latest/dg/configuration-vpc-endpoints.html
Invoke HTTP success alone is not function success:
https://docs.aws.amazon.com/lambda/latest/api/API_Invoke.html

## Infrastructure boundary

Foundation StaffSessionInvokeEnabled defaults false; enabled requires the actual
generated API task role name. A dedicated endpoint security group accepts TCP
443 only from ApiSg. Only ApiSg gains matching egress. The interface endpoint uses
both existing private application subnets, private DNS and the regional Lambda
service name. No route, NAT, public address, existing endpoint group, RDS or Redis
network rule changes. Worker, refresher, migration, bootstrap and reviewer relay
network access do not expand.

Endpoint policy allows only lambda:InvokeFunction, exact generated API role via
aws:PrincipalArn, and the fixed account/region broker ARN plus its exact $LATEST
qualified ARN. AWS recommends both unqualified and qualified resources; no other
function, alias or numbered version is allowed here. The endpoint policy never
substitutes for caller IAM authorization.

Workload StaffSessionBrokerEnabled defaults false. Its conditional managed policy
allows only those two exact broker ARNs and requires aws:SourceVpce equal to the
reviewed StaffSessionEndpointId. The API task role attaches it before task/service
creation through CloudFormation references. Static keys, another task role or
that role used outside the endpoint do not gain this grant. Existing account
administrator permissions are not removed. The Invoke IAM action itself can
permit async invocation; the supplied client always selects synchronous Invoke
and exposes no async selector. This is trusted workload code, not a new sandbox
against arbitrary code executing with the task role.

Key-sharing and invocation opt-ins are independent and all four combinations are
linted for both templates. API and key receiver share a task role and ENI, so the
receiver shares the invocation permission/network path when enabled. No per-container
IAM/network isolation is claimed. Other task/execution roles are unchanged.

## Application boundary

LambdaCognitoUserApi implements the existing CognitoUserApi interface, returning
only the verified sub attribute expected by CognitoSessionCheck. Production
binding requires explicit broker transport opt-in, enabled staging, APP_DEBUG
false, valid exact account/function ARN and Fargate-style ECS relative credential
URI. FULL_URI, absent/malformed relative URI, nonstaging and unknown transports
fail closed. Use only the ECS credential provider, memoized for credential reuse,
with one-second metadata timeout and zero retries. This is credential caching,
not authorization-result caching; the default static key/profile chain is unused.

Lambda requests use fixed af-south-1 TLS with verification, no proxy/redirect,
zero SDK retries, eight-second HTTP timeout and two-second connect timeout.
Only RequestResponse and LogType None are sent; no qualifier or ClientContext.
The exact unchanged bearer is JSON-encoded; malformed/oversized token inputs are
rejected before invocation. Request exceptions are redacted with no previous
exception chain or logging, since an SDK exception can contain the bearer.

Accept only status 200, no FunctionError or LogResult and a stream payload.
Read/validate at most 4,096 response bytes, reject empty/incomplete/oversized data,
strict schema/version/boolean/UUID fields, extra/nested/duplicate keys (including
escaped duplicates), and close the stream even on failure. SDK transport may
buffer the service response before this bounded application read; Lambda's
service response cap and HTTP timeout are separate limits. This is not a claim
that the HTTP download stops at 4,096 bytes. No response cache or token persistence
is added. A stalled zero-byte non-EOF stream fails immediately.

Existing CognitoAccessTokenVerifier still validates JWT signature/claims first;
CognitoSessionCheck compares the broker's returned subject and rechecks expiry
after invocation. Current local binding, staff ACTIVE status and scoped business
permissions remain authoritative. The broker does not issue permissions or
money-write governance data. The direct transport remains the default for
existing preparation/tests; broker errors never fall back to it.

## Activation, order and inputs

Staff session checking/HTTP authentication remain false; service counts remain
zero by default. Governance freshness stays 90 seconds and key freshness stays
at most 3,600. No HTTP endpoint, PKCE reviewer client or staff enrollment is added.

Avoid circular deployment assumptions: provision zero-count workloads with broker
sharing disabled to obtain the actual API role name; create the enabled endpoint
using that reviewed role name; use its actual ID to prepare disabled workload
parameters with reviewed broker outputs. A separately authorized change can then
opt in to the invocation policy/transport. Broker handler/session/HTTP activation
remain separate. See the runbook for the complete review order and pending drills.

The helper validates exported account/region/function and endpoint format,
rejects malformed/duplicate inputs and never overwrites a reviewed file. It always
writes broker/key sharing false, counts zero and RuntimeAcceptance pending, even
when an export contains activation-looking values. Exports are inputs, not proof
that infrastructure exists or an endpoint belongs to a VPC; inspect actual AWS
resources during authorized provisioning.

## Acceptance and remaining evidence

New SDK mock tests exercise signed exact-function requests, status/function failure,
redaction, no cache, bounded stream reads, malformed/duplicate response handling,
subject/expiry guards, local signature denial before invocation, factory guards
and real binding selection without network calls. Offline contracts check network,
IAM, combinations, unchanged roles/routes/counts and guarded parameter preparation.
All existing tests remain mandatory, including real Redis CI and full no-skip suite.

No passing fake proves actual private DNS, endpoint policy, IAM context, ECS
credential retrieval, Lambda response parsing, Cognito revocation, outage recovery
or bounded end-to-end latency. These require authorized staging evidence. The
reviewer PKCE/state/nonce flow and complete staff HTTP boundary, AppConfig dual
approval, C3.1/C3.2 operations and live-money readiness remain outstanding.
