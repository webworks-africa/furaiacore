# Prepared staging staff session broker

This runbook is for review and later authorized provisioning. Do not deploy or
invoke AWS from local acceptance commands. The component is disabled by default;
private invocation wiring, PHP transport and staff HTTP activation remain pending.

## Inputs and order

Required before deployment: dedicated staging account ID; af-south-1 enabled;
actual reviewed staff pool ID and public client ID from the identity stack;
reviewed stack changes, regional Lambda concurrency availability and cost
approval. Do not replace identity or key-distribution inputs with a different
pool/client. Keep SessionBrokerEnabled=false in the first deployment.

Future authorized order:
1. Provision the reviewed foundation and dedicated identity resources.
2. Prepare the disabled session-broker stack with those exact identity inputs.
3. Implement/review private Lambda Invoke wiring and the production PHP client.
4. Provision that wiring while API/worker/refresher counts remain zero and staff
   HTTP/session checking remain disabled. Review the API task's exact Invoke
   grant and the dedicated endpoint policy/security groups.
5. Only after separate authorization, enable the broker and exercise actual
   Cognito sessions through the private invocation path. Do not enable staff
   HTTP access before the complete reviewer PKCE and authorization workflow passes.

This stack adds a new named Lambda, a logs-only execution role and retained log
group; it assumes no existing broker. No function URL, resource invocation grant,
trigger or SDK-side alternative endpoint is created. Non-VPC Lambda connectivity
is confined to the broker; API workloads retain their private subnets/routes.

## Expected costs

No costs are incurred by preparing/validating these files. Provisioned Lambda
has no periodic trigger: requests and compute follow explicit synchronous
session checks, one GetUser per request, no authorization cache. At 128 MiB,
1,000,000 checks averaging 200 ms consume approximately 25,000 GB-seconds plus
1,000,000 request charges, before applicable free tier/discounts; the five-second
bound is 625,000 GB-seconds for that same request volume. This is a sizing
example, not an af-south-1 price quote or expected latency. Reserved concurrency
five is a ceiling, not provisioned concurrency billing or a throughput guarantee.
Cognito usage and CloudWatch retained logs add service charges.

The following wiring batch's Lambda interface endpoint will add endpoint-hour
charges per enabled AZ and data processing. It is not in this stack; do not
claim the final path is free because this function is disabled. Obtain current
regional prices and a traffic/latency/log-volume budget before provisioning:
https://aws.amazon.com/lambda/pricing/
https://aws.amazon.com/privatelink/pricing/
https://aws.amazon.com/cognito/pricing/

## Local acceptance

From the repository root run:

```powershell
python -m unittest discover -s infrastructure/tests -p test_staff_session_broker.py -v
if ($LASTEXITCODE -ne 0) { throw "Session broker tests failed." }

powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_session_broker.ps1
if ($LASTEXITCODE -ne 0) { throw "Complete broker acceptance failed." }
```

The complete script retains focused Staff/Governance, Pint, PHPStan, full PHPUnit
--fail-on-skipped, offline all-template/contract/CA checks, Composer audit, diff
check and both isolated real image checks. Real Redis remains mandatory. Save
any failures and resolve within this batch before a manifest-only commit/push.
Both CI jobs must be green before the next batch.

## Authorized staging evidence still required

Use an approved reviewer session through the future private API path. Verify
fresh acceptance, exact local subject mapping and current business permissions.
Then verify revoked/disabled/logout/expired sessions, wrong issuer/client/scopes,
broker disabled, Cognito denial/unavailability, Lambda throttling/platform timeout
and private endpoint/IAM denial. Every error must deny, without cached approval.
Record invocation count, observed latency bounds and log inspection without
recording bearer tokens or customer/staff attributes. Broker responses never
supply business permissions. Confirm API routes retain no internet egress.

Avoid Lambda console test events, saved CLI payload files and debug HTTP logging
containing live tokens. Use a reviewed ephemeral client in the wiring/HTTP batch;
this runbook provides no live-token invocation command. Lambda platform/runtime
behavior and Cognito SDK behavior must be verified; offline fakes do not prove it.

## Private invocation wiring prepared

ADR-033 and `private-staff-session-invocation.md` now prepare the conditional
Lambda interface endpoint, endpoint-pinned API Invoke policy and real PHP
transport. This supersedes the earlier instruction to implement that component
before provisioning. Its acceptance and actual staging path remain pending;
broker/HTTP/session activation stays disabled. Complete the documented staged
role-to-endpoint-to-workload review order; do not invent endpoint IDs or enable
counts to bypass it.
