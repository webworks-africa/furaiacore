# Private reviewer HTTPS foundation — offline preparation

Status: prepared, HTTPS disabled, application access disabled, counts zero.
See ADR-035. This batch adds no reviewer client, routes or certificate issuance.
No AWS resources or external accounts are changed.

## Extract once and verify locally

```powershell
cd C:\Users\user\furaia
Expand-Archive -LiteralPath "$env:USERPROFILE\Downloads\Furaia_C42b5b_Private_Reviewer_HTTPS.zip" -DestinationPath . -Force
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_https.ps1
if ($LASTEXITCODE -ne 0) { throw "Private HTTPS acceptance failed. Share the output." }
```

The script runs focused HTTPS contracts, focused staff HTTP tests, all staff and
governance tests, Pint, PHPStan, full no-skip PHPUnit, all template combinations/
security contracts/CA hash, audit, diff and both isolated Docker checks. Real
PostgreSQL/Redis and Linux Docker are mandatory. Existing Redis container mapping
is normally 127.0.0.1:6380; use the tested local environment. Do not accept skips.
The existing CI automatically discovers the Python tests and runs expanded lint;
push the manifest-only commit after successful local acceptance and require both
jobs. A local commit alone does not trigger GitHub Actions.

## Inputs required before separately authorized deployment

| Input | Evidence required |
| --- | --- |
| Dedicated staging account | Authorized account ID, af-south-1 and deployment role |
| ReviewerHostname | Controlled lower-case DNS name; exact Cognito callback/logout hostname on HTTPS 443 |
| Existing ACM certificate | ARN in that exact account/region; ISSUED, unexpired, browser-trusted, SAN covers hostname and compatible key/certificate chain |
| Identity parameters | Reviewed array from prepare_staff_identity_parameters.py, same account and exact URLs; distinct callback/signed-out paths |
| Federated reviewer assignment | Dedicated MFA Identity Center permission set; effective permissions restricted to relay/document, no broader shell/forwarding/data grants |
| Workstation access | Approved loopback mapping for that hostname, free local 443, AWS CLI/Session Manager plugin and verified loopback-only binding |
| Provisioning permissions | Reviewed scoped Route53 zone/record permissions and existing foundation update permissions; no public application record |
| Client and activation | Completed PKCE/browser handling, approved image/config, runtime acceptance, staging matrix; counts and staff HTTP remain off until then |

Do not invent deployment account/domain/certificate values. They are configurable
inputs and not needed for offline acceptance. The template constructs certificate
ARNs from current stack account/region, never a user-selected foreign ARN.

## Prepare a disabled parameter fragment, offline

Run only when reviewed inputs and the reviewed identity parameter file exist:

```powershell
$accountId = Read-Host "Dedicated staging account ID"
$hostname = Read-Host "Approved exact reviewer DNS hostname"
$certificateArn = Read-Host "Reviewed existing ACM certificate ARN in af-south-1"
$identityFile = Read-Host "Path to reviewed staging identity parameter JSON"
python infrastructure/prepare_reviewer_https_parameters.py `
    --account-id $accountId `
    --hostname $hostname `
    --certificate-arn $certificateArn `
    --staff-identity-parameters $identityFile `
    --output reviewer-https.disabled.parameters.json
if ($LASTEXITCODE -ne 0) { throw "HTTPS input preparation failed." }
Get-Content reviewer-https.disabled.parameters.json
```

This is a four-parameter fragment, not a complete stack input file. Merge these
keys into the reviewed foundation input list with duplicate-key rejection and
preserve all existing inputs/disabled flags. Review an enabled revision separately;
the helper never sets ReviewerHttpsEnabled=true and refuses file overwrite.
Do not commit account-specific generated parameter files or certificate secrets.
A public certificate requires public validation DNS; a private hosted zone cannot
validate it. A private CA requires preapproved trust distribution. Certificate
procurement/validation and hosts/trust changes require separate authorization.

## Later provisioning/access order — no action authorized here

1. Complete reviewer client design and DNS/certificate/identity/federation inputs.
2. Confirm target account, existing foundation state, certificate service details,
   quota/support and change set. Keep API/worker/refresher counts zero and staff
   gates off. Obtain explicit provisioning approval before an enabled update.
3. Update the foundation with reviewed HTTPS inputs. HTTPS mode removes the
   original HTTP listener, port-80 relay rules and document. The ApiTunnel output
   now identifies the exact fixed HTTPS document; refresh permission assignment
   and remove older/broader grants. Do not enable a shell or generic remote host.
4. Record ReviewerOrigin, ReviewerPrivateZoneId, selected ApiTunnel and Relay.
   Verify the VPC alias resolves only to the internal ALB and that only the relay
   SG reaches 443. The exact-host private zone does not automatically configure
   workstation DNS. No public application A/AAAA record should be introduced.
5. Obtain approval for a scoped workstation hosts override: the exact hostname
   resolves to 127.0.0.1 locally, without affecting the managed Cognito domain.
   Bind the fixed tunnel on local 443 using the reviewed federated identity and
   exact output document. No host/port parameter overrides are accepted. Verify
   Session Manager plugin actually binds only loopback; fail if exposed to LAN.
   Confirm no local service/port conflict. Host changes need appropriate local
   privileges; do not bypass local security controls or browser TLS verification.
6. Navigate using the real https hostname, not localhost or the ALB DNS name;
   browser SNI/Host/certificate must agree. Login redirects through public Cognito
   HTTPS and returns to this private, same-origin browser URL while tunnel is live.
   Do not claim this flow works until the next PKCE client is implemented.
7. After separate application activation approval, test actual health and identity,
   failures/expiry/recovery and local permissions. Session 15-minute idle / 60-minute
   maximum bounds remain; terminate on exit and remove approved temporary local
   mappings. Verify own-session termination with actual federated ARN conventions.

TLS terminates at ALB; its private API hop remains HTTP 8080 and SG restricted.
Wrong Host returns 403; matching Host is not user authentication. The relay IAM
policy is not a global permissions boundary. Other policies, administrators or
other permitted network paths must be included in the effective-access review.

## Operational acceptance evidence

- Record issued certificate/SAN/expiry and successful browser trust without warnings;
  reject wrong host/untrusted/expired certificates and TLS 1.0/1.1.
- Prove no port-80 listener, HTTP tunnel grant or relay rule in enabled resources;
  no generic/default shell, alternate host, alternate remote port or data forwarding.
- Prove private ALB/zone, exact hostname forwarding and unmatched-host 403;
  direct external API/data access fails, laptop tunnel binds loopback only.
- Prove authorized reviewer versus unassigned principal, session expiry/termination
  and tunnel outage/recovery with current federation/SSM agent/plugin versions.
- Complete actual client PKCE, callback/state/nonce/refresh and middleware/session/
  binding/scoped permissions end to end; application activation is still separate.
- Ensure query codes, JWTs and credentials do not enter web/platform logs or
  screenshots. Session Manager cannot record port-forwarded payload; CloudTrail
  records session/API events, not those payloads. ALB access logging is unchanged.
- Review proxy/URL configuration for future absolute links and cookies; this batch
  has no session/cookie client and does not claim forwarded-header trust configured.

Once HSTS has been used, retain TLS through rollback and turn off application
access. Do not switch that hostname back to HTTP as an availability fallback.

## Expected incremental cost

No second ALB, relay, NAT, interface endpoint, CA or compute workload is added.
HTTPS reuses the prepared ALB/relay; existing foundation running costs still apply.
One private hosted zone is approximately USD 0.50/month under the current first-25
zone tier; private-zone queries have no extra Route53 query charge. DNS zone fees
are billed per hosted-zone month; verify account totals/current pricing before
provisioning. Certificate issuance/private-CA/trust operations, external DNS/domain
costs, bandwidth and log/audit retention are separate if chosen. No private CA is
budgeted or created here. Obtain an actual account/region quote, including the
existing foundation, before authorizing spend.

Pricing source (reviewed 2026-10-06): https://aws.amazon.com/route53/pricing/
