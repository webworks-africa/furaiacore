# Prepared private staff session invocation

This is a preparation/review runbook. Do not deploy or send bearer tokens to AWS
as part of local acceptance. Managed login is retained. No staff HTTP endpoint,
reviewer client, staff enrollment or live-money feature is enabled by these files.

## Inputs required before authorized deployment

- Dedicated staging account ID and af-south-1, with reviewed account/region guards.
- Actual foundation application subnet/security-group outputs, regional Lambda
  interface endpoint service/AZ availability and VPC DNS support/hostnames.
- Actual generated API task role name from zero-count workload outputs.
- Reviewed broker stack output SessionBrokerArn matching the fixed staging
  account/region/function name, and its exact pool/client inputs.
- Actual StaffSessionEndpointId from the enabled foundation endpoint, verified
  in the expected account/region/VPC with reviewed policy and security groups.
- Scanned immutable application image digest, approved cost budget and deployment
  operator/change approvals. No image publication or account modification is
  authorized by this preparation batch.

Input helpers validate text and avoid overwriting reviewed files. Exported values
are not AWS existence, ownership, endpoint availability or resource-state evidence.
Read-only inspection and all resource creation require the separately authorized
provisioning session; no AWS commands are run during these local tests.

## Provisioning order after authorization

1. Provision the reviewed foundation with StaffSessionInvokeEnabled=false and
   its existing key-read opt-in state as separately reviewed.
2. Provision dedicated identity and disabled broker stacks with matching actual
   staff pool/client. Keep broker SessionBrokerEnabled=false.
3. Provision zero-count workloads with StaffSessionBrokerEnabled=false and
   RuntimeAcceptance pending; obtain StaffSessionInvokerRoleName (the API task
   role). Preserve the separate key-sharing review/order from ADR-031.
4. Update the foundation with StaffSessionInvokeEnabled=true and exact generated
   StaffSessionInvokerRoleName. Review the new dedicated endpoint, TCP 443 API-only
   rules, exact role/function policy and account/region/VPC. Capture its output ID.
5. Prepare a new parameter file using reviewed foundation outputs plus
   --staff-session-outputs pointing to the reviewed broker describe-stacks export.
   The helper still writes all counts zero, sharing/invocation false and pending
   acceptance. Optional --staff-key-outputs remains independent and compatible.
6. Review and explicitly authorize a workload change to StaffSessionBrokerEnabled
   true using that exact endpoint ID. Its IAM grant requires aws:SourceVpce and
   the fixed function ARN; session checking/HTTP remain false. Use an approved
   zero-count task definition/image for subsequent controlled staging tests.
7. Only after separate authorization, enable the broker handler and perform the
   private invocation drills. Then complete reviewer PKCE/HTTP integration before
   any staff HTTP activation. Workload counts and governance exercises require
   their own reviewed prerequisites; this batch does not satisfy them.

If the API role is replaced, update the reviewed endpoint role input and verify
access again before service activation. If the endpoint is replaced, update its
reviewed workload ID and verify the SourceVpce restriction again. Counts stay zero
while resolving these dependencies. Do not broaden policies to fix failed tests.

## Application configuration and limits

Only the API receives conditional STAFF_COGNITO_SESSION_TRANSPORT=broker,
STAFF_COGNITO_SESSION_BROKER_ENABLED=true, exact account and derived ARN.
STAFF_COGNITO_SESSION_CHECK_ENABLED and STAFF_AUTH_ENABLED remain false.
Default transport is direct for compatibility with prior prepared components;
unknown or unsafe broker configuration denies instead of falling back to direct.
The real SDK invokes Lambda using ECS relative-URI workload credentials; no
static keys, profiles or full metadata endpoint overrides are selected.

The role and network boundary is the whole API task, including its key receiver.
The endpoint is not public API access. It does not make managed-login OAuth
endpoints private, and does not give Lambda general access to RDS/Redis.

HTTP request timeout is eight seconds, connect timeout two seconds, metadata
credential timeout one second; retries are zero. Lambda function timeout remains
five seconds. DNS, cold start, credential resolution and actual client/runtime
behavior require measured end-to-end staging evidence; do not present the socket
settings as a proven hard end-to-end deadline. Any platform/timeout/throttle/error,
missing response, malformed data or subject mismatch must deny without cached
approval. Token expiry is rechecked after the network call.

## Expected incremental costs

Preparing files incurs no AWS cost. Enabling the new foundation endpoint later
adds one interface endpoint in two AZs: approximately 1,460 AZ-hours per 730-hour
month, plus endpoint data processing. Endpoint charges continue even with service
counts zero or the broker disabled. Multiply by current approved af-south-1 prices;
this is a usage formula, not a live regional quote or free-tier assumption.
No NAT gateway, extra internet route, provisioned concurrency or additional broker
function is added in this batch. Lambda/Cognito/CloudWatch costs follow the broker
runbook's traffic/latency/log-volume estimate and actual staging measurements.
https://aws.amazon.com/privatelink/pricing/
https://aws.amazon.com/lambda/pricing/

## Local acceptance

Extract complete batch files once, then run from the repository root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_session_wiring.ps1
if ($LASTEXITCODE -ne 0) { throw "Private session wiring acceptance failed." }
```

It runs focused offline wiring/input tests and PHP transport/binding tests first,
then all Staff/Governance regressions, Pint, PHPStan, full PHPUnit --fail-on-skipped,
all-template/all-combination lint, infrastructure contracts/CA hash, audit/diff,
and both isolated Docker image checks. Real Redis remains mandatory. Share any
failure and resolve within this batch. Commit only manifest files, push to trigger
CI, and verify both jobs before advancing.

## Actual staging acceptance still pending

Record private DNS resolution to endpoint ENIs, API-only network access and
SigV4 caller role. Verify exact broker acceptance through that endpoint; denied
worker/refresher/migration roles, wrong function/qualifier and requests with API
credentials outside that endpoint must fail. Verify broker disabled, throttling,
function/runtime error, unavailable endpoint/Cognito, expired/mismatched sessions,
revocation/logout/disabled user, recovery and measured deadline behavior. Inspect
CloudWatch/application/platform logs without exporting tokens or private attributes.

Use a reviewed ephemeral verifier in a separately authorized staging session;
no raw live-token CLI/file examples are supplied here. No token logging, console
saved test events, async queued payloads or log-tail requests are needed. The
production client always requests synchronous Invoke; IAM does not enforce an
InvocationType selector. Existing administrator rights and arbitrary code with
the same task role remain trusted control-plane/workload boundaries.

Confirm original 90-second governance freshness and 3,600-second key freshness,
current local staff permissions and FINAL idempotency replay remain intact. Actual
SSO, C3.1/C3.2 operations and live-money readiness remain separate evidence gates.
