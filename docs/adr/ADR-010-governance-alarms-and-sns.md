# ADR-010: Governance unavailability alarms and SNS

## Status

Implementation prepared. Local acceptance and CI pending. Operational
completion requires authorized staging verification. No resources created
and no notifications sent during development.

## Decision

CloudWatch Logs metric filters aggregate two exact JSON message events:

- governance.money_writes_gate.unavailable: one event per unavailable gate
  decision, irrespective of whether the cause is missing, stale, malformed,
  future-dated or unreachable governance data. Default alarm threshold: 5
  events in one aligned 300-second CloudWatch period. This is not a sliding
  five-minute window.
- governance.refresher.advised_interval_exceeds_freshness: existing critical
  refresher event. Default threshold: 1 event in a 300-second period.

These provisional thresholds are adjustable CloudFormation parameters. Fresh
false (intentional disablement) is not unavailability. The alarm count tracks
gate decisions rather than all HTTP 503 responses. FINAL replay bypasses the
gate, so it produces no unavailable event; denied keys remain retryable.

CloudWatch owns aggregation, state transitions and publication to the existing
standard SNS topic. It does not depend on the same Redis store that can cause
gate unavailability. API and workers do not make AWS calls for alarm delivery.
SNS ALARM and OK actions are configured; actions default to disabled. No topic,
subscription, log group, IAM role, or task definition is created by this batch.
The prepared template declares only metric filters and alarms and is not
deployed here. Log shipping and supervision belong to C4.

The PHP AWS SDK SNS transport is real and used by a guarded staging verification
command. It calls ListSubscriptionsByTopic with bounded pagination, requires a
matching email subscription ARN rather than PendingConfirmation, then calls
Publish when explicitly requested. A returned MessageId proves SNS acceptance
only, not inbox delivery. Tests inject an API fake or an AWS MockHandler; there
is no production fake or successful log-only fallback.

The SDK binding explicitly uses ECS workload credentials, with no fallback to
static keys or local profiles. The ARN and region are configured separately;
ARNs must name standard topics in the configured region. The probe is disabled
by default, refuses non-staging environments, and requires --send, --email and
a non-sensitive --reference. A dry command makes no AWS calls. Its role needs
only Publish and ListSubscriptionsByTopic on the configured topic.

## Operational dependencies and limits

Configure JSON stderr logging with Monolog's JsonFormatter and ship complete
API, worker and refresher log streams into one environment-specific CloudWatch
log group. Duplicate shipping inflates counts; missing shipping suppresses
alarms. Missing data is notBreaching because an idle service has no events.
This does not prove health: C4 must separately monitor log shipping and
refresher liveness. There is no heartbeat alarm or log pipeline delivery
guarantee in this batch. Filter validation and actual aggregation are AWS
staging checks, not established by local JSON/template tests.

The existing topic policy must allow cloudwatch.amazonaws.com to publish from
the intended alarm ARNs/account. Customer-managed SNS KMS permissions and
subscription filtering can also prevent delivery; verify these in staging.
This batch does not overwrite an existing topic policy or key policy.

Standard SNS delivery can duplicate notifications. Do not promise exactly-once
email. SNS is an operational notification path, never ledger authorization.

## Completion evidence

Code acceptance requires focused tests, Pint, PHPStan, full suite with mandatory
real Redis integration and green CI. Operational completion additionally needs
confirmed email subscription, real SDK Publish acceptance and matching inbox
receipt, real alarm ALARM/OK delivery, and gate outage/recovery behavior in
staging. No local test marks these external conditions complete.
