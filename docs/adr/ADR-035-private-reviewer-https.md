# ADR-035 — Optional private HTTPS reviewer access

Date: 2026-10-06
Status: prepared; complete local/CI acceptance and staging evidence pending.

## Context

The prepared foundation uses an internal ALB and a restricted SSM HTTP tunnel.
Cognito callback/logout inputs require exact DNS HTTPS URLs on port 443. HTTP
localhost forwarding cannot satisfy that browser origin and certificate contract.
The guarded HTTP identity boundary is accepted locally and in CI (595 tests /
3,770 assertions), but the browser PKCE client does not exist yet.

## Decision

ReviewerHttpsEnabled defaults false. Disabled behavior retains the original
internal HTTP listener/tunnel and adds no HTTPS/DNS resources. Enabled behavior
removes the original port-80 listener, relay rules and HTTP document; adds one
TLS 1.2/1.3 HTTPS listener on 443 with an explicit policy, HSTS max-age=31536000,
no-sniff and server-header suppression. The listener's default action is 403;
only the exact reviewed hostname forwards to the existing API target group.
Host matching is routing protection, not user authentication or cryptographic
SNI authorization. SSM identity and application bearer authorization are separate.

ReviewerCertificateId is a UUID, not an arbitrary ARN. Its ARN derives from the
stack's guarded account and af-south-1 region, preventing foreign ARN injection.
No certificate/CA/public application record is created. Use a separately reviewed
existing certificate covering the hostname and trusted by reviewer browsers.
Public ACM validation requires a controlled public DNS validation record and
can expose hostname metadata in Certificate Transparency; private CA certificates
require controlled browser trust installation. Neither issuance nor trust-store
changes are authorized here. Do not bypass certificate verification.

A new private hosted zone is scoped to the exact reviewer hostname and associated
only with this VPC. One A alias points to the internal ALB. This is not a public
DNS/application record. The separate workstation resolution override maps the
same hostname to loopback for the tunnel; the VPC zone does not resolve on an
unconnected laptop. Avoid public application A/AAAA records for this name.

The fixed HTTPS SSM document exposes no host, remote port or local port inputs;
it always forwards local 443 to the internal ALB DNS name on 443. Reviewer IAM
allows only the relay target and the selected exact document. Document-access
checking is required; no standard generic forwarding or shell document, command,
data access or role mutation grant is added. This is a managed-policy grant,
not an account-wide permissions boundary: other attached/broader policies can
change effective access. Assign only the reviewed dedicated federated reviewer
permission set and verify effective permissions in staging. Existing own-session
resume/terminate scoping is unchanged and must be proven with actual federated
session ARN formats; do not widen it speculatively.

Only relay-to-ALB 443 rules are added. API traffic still runs from ALB to private
API port 8080 using HTTP; TLS terminates at ALB. No end-to-end encryption of that
private hop is claimed. RDS/Redis, workload roles, counts, secret bindings,
governance 90-second freshness and staff key freshness remain unchanged.
SSM sessions do not provide payload logging for port forwarding; CloudTrail
administrative/session events and token-safe application audit are separate.
No ALB access logging is newly enabled: the future OAuth code query must not be
captured in URL logs. Audit/log design must exclude secrets across every layer.

## Offline inputs and tests

prepare_reviewer_https_parameters.py requires the exact reviewed identity
parameter array, account, controlled hostname and same-account/region certificate
ARN. It rejects malformed/duplicate/unexpected inputs, reserved example hosts,
wrong owners/regions, mismatched redirect hosts/ports and identical callback/logout
paths. It emits only an exclusive-created disabled parameter fragment, not a
complete foundation deployment file or an enablement instruction. Service-side
existence, DNS ownership, certificate SAN/expiry/trust and domain availability
are not proven by text validation.

Eleven new offline contracts evaluate both actual resource branches and exact
IAM/SG/DNS/host routing; input and CLI tests verify fail-closed generation and
refusal to overwrite. All independent key/session/HTTPS foundation combinations
are linted (8), plus existing workload key/session combinations (4). Existing
security tests remain intact. Full application/no-skip Redis, Pint/PHPStan,
audit and both isolated image checks remain required locally and in CI.

## Next steps and limitations

Complete PKCE S256/state/nonce, exact callback handling, secure browser token
storage/refresh serialization and an actual staff endpoint before activation.
Prove reviewer role access, localhost-only tunnel binding, other-document/default
shell denial, certificate trust/SNI/host behavior, port-80 absence, private DNS,
ALB health/startup, outages/recovery and Cognito/local permission changes in staging.
HSTS means a used hostname must not be downgraded to HTTP; rollback must preserve
TLS while disabling app access. New defaults are preparation compatibility, not
permission to enable HTTP fallback after rollout.

No AWS calls, resources, account changes, invitations, notifications or deployment
are authorized. No operational/staff SSO/live-money readiness claim is made.

## Primary references (reviewed 2026-10-06)

- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-elasticloadbalancingv2-listener.html
- https://docs.aws.amazon.com/elasticloadbalancing/latest/application/describe-ssl-policies.html
- https://docs.aws.amazon.com/elasticloadbalancing/latest/APIReference/API_ListenerAttribute.html
- https://docs.aws.amazon.com/service-authorization/latest/reference/list_ssm.html
- https://docs.aws.amazon.com/systems-manager/latest/userguide/getting-started-specify-session-document.html
- https://docs.aws.amazon.com/systems-manager/latest/userguide/session-manager.html
- https://docs.aws.amazon.com/Route53/latest/DeveloperGuide/hosted-zones-private.html
- https://docs.aws.amazon.com/acm/latest/userguide/troubleshooting-DNS-validation.html
- https://docs.aws.amazon.com/acm/latest/userguide/acm-bestpractices.html
