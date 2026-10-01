# Dedicated staging staff identity preparation

Status: C4.2a locally and CI verified; staging acceptance pending. Nothing created,
deployed, invited or sent. Staff endpoints remain disabled. See ADR-025.

## Files and offline checks

Template: infrastructure/cloudformation/staging-staff-identity.json.
Input preparer: infrastructure/prepare_staff_identity_parameters.py.
Contracts: infrastructure/tests/test_staff_identity.py.
Full offline validation: infrastructure/validate_staging.py (all three templates,
contracts and RDS CA provenance). No boto SDK, AWS credentials or AWS calls are
used by these scripts/tests. Use Python 3.10 or newer (CI uses 3.12).

From the repository root in Windows PowerShell:

```powershell
py -3 -m pip install -r infrastructure/requirements.txt
if ($LASTEXITCODE -ne 0) { throw "Infrastructure dependencies failed." }
py -3 -m unittest discover -s infrastructure/tests -p 'test_staff_identity.py' -v
if ($LASTEXITCODE -ne 0) { throw "Staff identity contracts failed." }
py -3 infrastructure/validate_staging.py
if ($LASTEXITCODE -ne 0) { throw "Offline staging validation failed." }
```

Then governance, Pint, PHPStan, complete PHPUnit with --fail-on-skipped, audit
and diff checks. Both CI jobs must pass on the pushed batch commit. Existing
container build/check steps remain mandatory in CI; this batch adds the staff
template to its lint command and automatically discovered identity tests.

## Required deployment inputs

| Input | Required evidence |
| --- | --- |
| ExpectedAccountId | Dedicated staging account ID, confirmed by an authorized operator at deployment; never reuse the live account |
| StaffDomainPrefix | Available lower-case regional Cognito prefix, 3-63 characters; final passkey relying-party decision |
| StaffCallbackUrl | Exact DNS HTTPS callback on port 443 for the reviewed private client; no query/fragment/wildcard |
| StaffLogoutUrl | Exact DNS HTTPS signed-out landing page for that client |
| Operator identity | Approved federated provisioning role and separate identity-administration assignment, MFA and CloudTrail visibility |
| Reviewer access | Private DNS/TLS/client and authenticated access design; HTTP localhost SSM forwarding alone is insufficient |
| Enrollment/recovery | Named administrators, verified staff roster, invitation suppression, supervised bootstrap/recovery and disable procedure |
| Application integration | C4.2b issuer/client/scope verification, trusted JWKS delivery path, subject binding, revocation/session design and tests |

Do not invent a domain, account ID, reviewer URL or identity assignment. They are
deployment inputs, not needed for this offline batch. Email addresses are not
deployment parameters and no users are created by the template. Regional prefix
availability, MFA feature support, service-linked-role prerequisites and current
account quotas require service-side preflight after authorization.

## Prepare parameters offline once inputs are decided

This PowerShell command only collects inputs and writes a local file. It does
not use AWS credentials or deploy. Avoid adding the generated account-specific
file to git. If it already exists, review it; choose a new filename for a revised
version rather than silently overwriting it.

```powershell
$accountId = Read-Host "Dedicated staging account ID"
$prefix = Read-Host "Approved Cognito staff domain prefix"
$callback = Read-Host "Approved private client HTTPS callback URL"
$logout = Read-Host "Approved private client HTTPS logout URL"
py -3 infrastructure/prepare_staff_identity_parameters.py `
    --account-id $accountId `
    --domain-prefix $prefix `
    --callback-url $callback `
    --logout-url $logout `
    --output staging-staff-identity.parameters.json
if ($LASTEXITCODE -ne 0) { throw "Staff identity input preparation failed." }
Get-Content staging-staff-identity.parameters.json
```

## Provisioning order after separate authorization

1. Confirm target account/af-south-1 and reviewed federation, CloudTrail and
   provisioning identities. Keep all financial workloads and staff access gated.
2. Review foundation deployment prerequisites from staging-foundation.md. This
   identity stack has no stack imports and may be provisioned independently, but
   private reviewer connectivity, DNS/TLS and approved client URLs must be settled.
3. Prepare/review exact input JSON; validate against the AWS service, inspect a
   change set and obtain explicit deployment approval. Schema lint is insufficient.
   No deployment command is part of this authorized offline batch.
4. Provision the dedicated identity stack. Record outputs: pool ID/ARN, client ID,
   issuer, JWKS URL, managed-login base URL and required API-entry scope. These
   values are identifiers, not static AWS credentials or client secrets.
5. Review scoped human identity-administration permissions. Create staff only
   under separate authorization, with automatic invitations suppressed. Establish
   approved secure bootstrap delivery, verified user identity and TOTP enrollment;
   enroll verified passkeys through managed login. Do not store passwords/tokens
   in parameters, source control, logs or evidence screenshots.
6. Complete C4.2b before passing tokens to the API: PKCE/state/nonce client, strict
   access-token checks, trusted JWKS retrieval, explicit immutable subject mapping,
   local disable/permission checks and revocation handling. Pool existence does
   not confer permission to enable STAFF_AUTH_ENABLED or desired counts.
7. Verify the full identity and private-access acceptance matrix below in staging;
   record evidence and unresolved limitations. AppConfig dual control and the
   C3.1/C3.2 operational drills remain separate gates.

## Operational evidence required

- Self-signup and unauthenticated administrative operations fail; there are no
  user/identity/group resources that provide AWS or Furaia permissions.
- Password-only login fails. Bootstrap requires TOTP; passkey sign-in requires
  authenticator user verification and satisfies the configured MFA policy.
  Test recovery, lost-device handling and administrator disable with real identities.
- Exact redirect matching and PKCE S256/state/nonce defenses work in the actual
  reviewer client. A code-only template does not itself mandate PKCE per request.
- Access/ID token lifetimes and rotation behavior match configuration; reuse of
  the previous refresh token is rejected with zero grace. Concurrent client refresh
  is serialized. Verify local application disable/revocation separately: signature
  verification alone does not discover Cognito revocation.
- Wrong pool/client/token_use/scope, unknown subject, expired token and unavailable
  trusted key material fail closed in C4.2b. Current local permission scopes and
  maker-checker authorize actions; email and token groups cannot grant them.
- Reviewer client and API are reached only through approved private access; RDS
  and Redis remain private. Browser identity endpoints are public Cognito HTTPS.
- CloudTrail captures identity administration; logs/evidence exclude token secrets.
  JWKS connectivity from the isolated ECS API is proven without silently enabling
  general internet egress or trusting request-controlled key URLs.

## Expected incremental cost and cleanup

Essentials is MAU-priced, not an always-running instance. AWS's current pricing
page lists a 10,000 direct-user MAU free tier and $0.015 per MAU above it. At 20
direct staff MAUs the listed tier would charge $0 for Cognito MAUs; conservatively
budget $1/month for this small pool pending account/regional eligibility and
current pricing confirmation. Do not assume the free tier offsets other services.
Email delivery, CloudTrail storage and the future HTTPS reviewer client/access
path can have separate charges. No SMS, federation, M2M token grant, Lambda,
custom-domain certificate or new networking resources are added here. Existing
C4.1 RDS/Redis/Fargate/ALB/endpoints remain the dominant staging cost; this batch
does not replace that foundation estimate or authorize any spend.

Source: https://aws.amazon.com/cognito/pricing/ (reviewed 2026-10-01). Obtain the
actual af-south-1/account quote before provisioning; set budget alerts separately.

Retain policies and deletion protection intentionally preserve staff identities
on stack deletion/replacement. Track retained pools/domains/clients and their
ownership. Any destructive cleanup or relying-party migration needs separate
authorization, evidence preservation and a reviewed recovery plan. Do not remove
deletion protection or retained identities to make a failed deployment look green.

C4.2b1 signature and explicit subject-binding services are now prepared; see
staff-cognito-boundary.md and ADR-026. They do not activate HTTP authentication.
Real revocation, trusted key distribution and private reviewer client/middleware
integration still must be implemented and verified before step 6 is complete.


## Session-validity amendment (ADR-027)

The prepared resolver now also requires an enabled, successful Cognito GetUser
check on every call and exact returned sub. Tokens require both the API-entry
scope and aws.cognito.signin.user.admin. The undeployed reviewer client adds
that reserved scope and sub read access; existing business permissions remain
local. The scope permits Cognito self-service operations as documented in
ADR-027. STAFF_COGNITO_SESSION_CHECK_ENABLED defaults false; this flag does not
activate HTTP routes or staging workloads. Live checks, private connectivity,
key distribution and complete reviewer login remain pending. Automated tests
replace only the AWS service boundary; no AWS calls are made by the test suite.
