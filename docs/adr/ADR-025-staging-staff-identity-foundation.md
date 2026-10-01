# ADR-025: Dedicated staging staff identity foundation

Date: 2026-10-01
Status: Locally and CI verified; staging verification pending

## Context and scope

The C4 direction already selects a dedicated Cognito staff user pool in
af-south-1, verified passkeys and mapping to existing staff permissions.
StaffAuthMiddleware currently resolves synthetic bearer credentials and rejects
production. It must not be enabled in staging as a substitute for that mapping.

C4.2a prepares the identity resources and deployment inputs only. C4.2b must
implement application token verification, subject binding, revocation handling
and reviewer authentication before staff endpoints can be enabled. Two-person
AppConfig approval is separate. No external operations are authorized here.

## Decision

Use a separate staging-staff-identity CloudFormation stack guarded by the supplied
dedicated account ID and af-south-1. No account ID, domain prefix or redirect URL
is defaulted. The pool is staff-only: administrator-created identities, no
self-signup, admin-only recovery, deletion protection and Retain on deletion
or replacement. Keep retained resources in the account inventory and cost review.
There is no Cognito identity pool, AWS credential issuance, group-to-role mapping,
pre-token Lambda, initial user or invitation resource.

Use Essentials with required MFA, user-verification-required WebAuthn and
MULTI_FACTOR_WITH_USER_VERIFICATION. AWS now supports verified passkeys satisfying
required MFA; do not apply older guidance that all passkeys conflict with ON.
The managed login v2 prefix domain is the explicit passkey relying party.
Changing its prefix can strand existing enrolled passkeys: review as an identity
migration, not a cosmetic stack edit. Default managed login branding is created
for the client and ordered after the domain.

Password plus software-token MFA remains available for initial enrollment and
supervised recovery. Minimum password length is 16 with complexity requirements;
temporary passwords expire after one day. This is an MFA policy, not an assurance
that every sign-in used a phishing-resistant passkey. A later passkey-only policy
requires an enrollment/recovery design and actual staging evidence. No SMS or
email OTP first factor is allowed. Cognito's default email service is configured
for small staging use; no SES identity or invitation is created. Administrative
enrollment must suppress automatic invitations until a separate delivery action
is explicitly authorized.

The public reviewer client has no embedded client secret, only authorization
code OAuth, and no implicit or client-credentials grant. Its scopes are openid,
email and furaia-staff/access. That last scope is an API entry prerequisite, never
a business permission. ALLOW_USER_AUTH supports choice-based authentication;
password/SRP/admin-password/custom and legacy refresh-token auth flows are not
explicitly enabled. Refresh rotation is enabled with zero retry grace, token
revocation enabled, access/ID lifetimes 15 minutes and refresh lifetime 8 hours.
Only email is writable; email verification is required before an email update.
Email and group claims must never create a staff binding or permission grant.

The future reviewer client must use PKCE S256, bind state/nonce to its session,
protect tokens, implement rotating-refresh concurrency, and validate redirects.
CloudFormation code-only configuration does not enforce mandatory PKCE on every
authorization request. No working client or end-to-end login is claimed here.

Exact HTTPS DNS callback/logout URLs are required. No localhost/IP, non-443
port, wildcard, query, fragment, credentials or percent-encoded path is accepted
by the offline parameter preparer. It writes a new JSON file exclusively to avoid
replacing previously reviewed inputs. CloudFormation has corresponding URL
patterns; domain availability remains an AWS deployment preflight.

## Network and authority boundaries

Cognito managed login is a public AWS HTTPS identity endpoint; it is not the
private staging API or inside the VPC. Reviewer browsers must reach Cognito and
the approved HTTPS callback over the authenticated private access path. C4.1's
HTTP localhost SSM tunnel is not itself a production-grade HTTPS staff client.
The DNS, TLS and private reviewer client/access design must be supplied before
deployment/activation. API, RDS and Redis remain private; desired counts and
STAFF_AUTH_ENABLED are unchanged. No ECS role receives Cognito administration,
SNS publish, AppConfig deployment or additional secrets rights.

The existing foundation CloudTrail remains the administrative audit trail.
Cognito administration will require a separately reviewed provisioning/identity
operator permission set scoped to this pool and auditable human identities.
Do not grant user provisioning to API/worker/refresher roles. Token verification
will require trusted issuer JWKS connectivity or a reviewed distribution path:
current isolated workloads have no general internet egress. Do not assume the
public JWKS URL is reachable through a Cognito API VPC endpoint. C4.2b must resolve
and test this before activation, preserving fail-closed unavailable governance.

Offline JWT verification alone does not check Cognito token revocation. Future
API work must explicitly define revocation/session behavior and staff disable
latency; it must check current local staff status and permission scope on every
action, preserve maker-checker and reject ID tokens, wrong pool/client/scope,
expired/invalid tokens and unmapped subjects. No email auto-linking is allowed.

## Acceptance and remaining evidence

Validate all three CloudFormation templates in af-south-1, parameter generation
and rejection contracts, unchanged disabled staff workloads, existing private
network/role contracts, Pint, PHPStan, the full PostgreSQL/Redis suite with no
skips, Composer audit and both CI jobs. CI continues to trigger on every branch
push; a local commit alone does not run GitHub Actions.

Offline validation is not a service-side deployment or MFA browser test. Before
operational acceptance, separately authorize deployment, verify the dedicated
account, managed login enrollment with required user verification, password/TOTP
bootstrap and supervised recovery, self-signup denial, exact redirect rejection,
refresh rotation/revocation, retained resource ownership, private reviewer access,
CloudTrail records and the complete C4.2b application integration. Preserve
evidence without logging secrets, authorization codes, tokens or personal data.

## References

- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-cognito-userpool.html
- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-cognito-userpoolclient.html
- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-cognito-userpooldomain.html
- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-cognito-managedloginbranding.html
- https://aws.amazon.com/cognito/pricing/

Reviewed on 2026-10-01. Recheck feature availability, current service constraints,
quotas and pricing in the target account before a separately authorized deployment.

Preparation checks: cfn-lint 1.57.1 passed for all three af-south-1 templates;
24 offline infrastructure tests passed (15 new identity/input cases plus 9
existing foundation cases). RDS CA provenance, Pint and PHPStan passed. Composer
audit reported no advisories. PostgreSQL/Redis integration cannot pass in this
workspace because no database/Redis services are available; application acceptance
must use the user environment and mandatory CI services, with no skipped tests.
No application test pass is claimed for this batch preparation.

C4.2a local acceptance passed on 2026-10-01: focused identity contracts 15 cases;
all infrastructure 24 cases; governance 158 tests / 521 assertions; full suite
447 / 2,997, no skips. Pint (349 files), PHPStan, audit and diff checks passed.
The user confirmed both CI jobs green. Actual Cognito enrollment/delivery and
staging operation remain pending; no deployment or external action occurred.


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
