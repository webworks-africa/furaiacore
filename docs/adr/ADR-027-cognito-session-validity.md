# ADR-027: Online Cognito session validity before staff identity resolution

Status: Prepared; local integration and CI acceptance pending. No deployment.
Date: 2026-10-01

## Context

ADR-026 verifies signatures and claims and reads current local staff bindings.
Offline JWT verification cannot detect Cognito token revocation. A revoked,
globally signed-out or disabled identity must not retain API access solely because
its JWT has not expired. This batch prepares the resolver; it does not activate
HTTP staff authentication or provision resources.

## Decision

After successful signature/issuer/client/access-token/scopes/time verification,
call Cognito GetUser with that exact bearer token on every resolver call. Require
exactly one returned sub matching the verified subject and require the token to
remain unexpired after the response. Malformed or mismatched responses and every
service exception return denial. Do not cache positive or negative session results.
Then read the existing immutable binding and current ACTIVE local staff status.
Existing grant scope, revocation and maker-checker separation remain authoritative.

The real AWS SDK client uses the fixed af-south-1 regional endpoint, credentials
false, zero retries, 2-second connect timeout and 5-second HTTP timeout. GetUser
is authorized by the access token, not IAM or SigV4; no workload IAM permission,
static key or credential-provider fallback is introduced. Instantiation is lazy;
no request occurs on application startup. Disabled checking denies without a call.
The configurable STAFF_COGNITO_SESSION_CHECK_ENABLED flag defaults false and is
independent of STAFF_AUTH_ENABLED, which remains disabled in staging workloads.
No routes/middleware are activated and no SDK operation is invoked by preparation.
Tokens are sensitive parameters and SDK exception/request/response contents are
never logged by these components. Protect infrastructure request tracing as well.

Require both furaia-staff/access and aws.cognito.signin.user.admin scopes. Amend
the undeployed reviewer client allowed scopes and explicitly allow reading sub.
The latter reserved scope permits additional Cognito self-service operations,
including MFA preferences and device management, not just GetUser. Existing
client attribute writes remain email only, pool MFA remains REQUIRED and account
recovery remains admin only. Email and Cognito group/attribute changes cannot
alter local subject bindings or Furaia permissions. This scope is a deliberate
tradeoff for checking actual token validity without a privileged admin-query
role; AdminGetUser alone would not prove this specific token is unrevoked.

## Verification and operational limits

Automated tests use real generated RSA tokens and mandatory PostgreSQL runtime
mapping tests. Only the Cognito service boundary is replaced in automated tests.
The SDK transport is tested using AWS MockHandler for exact token, regional URL,
unsigned authorization, timeout settings and NotAuthorizedException denial.
No real AWS calls, users, session revocations or resources are created now.

Cognito service availability is now an authentication dependency; outage and
throttling intentionally deny. Rate enforcement and safe denial telemetry remain
operational hardening work. A successful check establishes validity at that
check, not atomicity with a concurrent revocation or a later business transaction.
AWS propagation behavior, latency, quotas, disabled users, refresh-family
revocation, global sign-out and recovery require actual staging evidence.
No test result proves live-money readiness or complete staff SSO.

C4.2b3 must supply supervised trusted key distribution and rotation into isolated
ECS, a private PKCE/state/nonce client and HTTP integration without synthetic
fallback. Private DNS/TLS Cognito API connectivity and resource endpoint policy
must be reviewed before activation; existing isolated tasks have no general
internet route. No network/IAM deployment control is silently changed here.

## Sources

- https://docs.aws.amazon.com/cognito-user-identity-pools/latest/APIReference/API_GetUser.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/token-revocation.html
- https://docs.aws.amazon.com/cognito/latest/developerguide/amazon-cognito-user-pools-using-the-access-token.html
