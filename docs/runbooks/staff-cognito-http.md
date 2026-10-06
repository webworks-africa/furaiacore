# Guarded staff HTTP identity — offline preparation

Status: prepared, defaults disabled. See ADR-034. No routes, resources, users,
notifications, deployment or application activation are added.

## Local batch acceptance (Windows PowerShell)

Extract Furaia_C42b5a_Cognito_HTTP_Boundary.zip from Downloads once, then run:

```powershell
cd C:\Users\user\furaia
Expand-Archive -LiteralPath "$env:USERPROFILE\Downloads\Furaia_C42b5a_Cognito_HTTP_Boundary.zip" -DestinationPath . -Force
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_http.ps1
if ($LASTEXITCODE -ne 0) { throw "Staff HTTP acceptance failed. Share the output." }
```

The script runs focused guard/runtime/synthetic tests before the existing
complete acceptance script: staff and governance, Pint, PHPStan, full no-skip
PHPUnit, all offline infrastructure checks, audit, diff and mandatory isolated
Docker image checks. It makes no AWS calls. PostgreSQL and real Redis are
required. A skipped integration test is not acceptance.

After reviewing local results, stage only Cognito-HTTP-FILES.txt, commit and push.
Both existing CI jobs must pass before the next batch. Do not include logs or
Python cache directories. CI already runs on every branch push; a local commit
alone does not trigger GitHub Actions.

## Configuration and later activation prerequisites

Defaults preserve STAFF_AUTH_DRIVER=synthetic and STAFF_AUTH_ENABLED=false.
Cognito mode requires all of: literal staging environment, debug false,
staff_auth.enabled true, driver cognito, session transport broker, broker enabled
and session check enabled. Real broker bindings additionally enforce workload
credentials and exact reviewed account/function. Trusted keys and explicit
subject bindings must be valid. Unknown drivers and unsafe combinations deny.
No settings or ECS counts are enabled by this archive.

Only select/enable real staging staff HTTP after separate authorization and
completion of the reviewer client/private HTTPS design. Never use synthetic
credentials as a staging SSO fallback. No business route is introduced; any new
route must explicitly attach staff.auth and enforce its own local scoped action.

## Required staging evidence before operational completion

- Reach the API only by approved authenticated private HTTPS access.
- Complete managed-login PKCE/state/nonce and redirect/refresh/token controls in
  the actual client; those are not implemented in this middleware batch.
- Verify real signature -> broker -> current local binding -> scoped permission
  across HTTP, including unknown identity, wrong token, keys stale/unavailable,
  Lambda/Cognito denial/outage/timeout/throttle, recovery and local revocation.
- Check current permission and tenant/legal-entity changes on subsequent calls;
  groups/email cannot grant actions. Existing maker-checker controls still apply.
- Confirm no token/SDK/body secrets in application, platform or access logs.
- Record wall-time bounds and authorization changes using real staging services.

No staging or live-money readiness is claimed from local/CI tests. Governance
freshness remains 90 seconds, staff key freshness remains at most 3,600 seconds,
and money-write idempotency behavior is unchanged.
