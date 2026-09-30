# Governance alerts: C3.2

## Current status

Prepared for testing. No AWS resources created, no notification sent.
Do not mark operationally complete until every staging evidence item below
is recorded. Staging send commands are deferred until explicit authorization.

## Local verification

Keep the real Redis instance running. No AWS credentials or topic are needed
for automated tests. Production code binds a real SNS transport; automated
tests replace the transport or SDK handler.

    php artisan config:clear
    php artisan governance:sns-probe
    php vendor/bin/phpunit --fail-on-skipped --filter 'SnsNotificationTransportTest|GovernanceSnsProbeTest|GovernanceAlarmTelemetryTest'
    php vendor/bin/phpunit --fail-on-skipped tests/Feature/Governance
    php vendor/bin/pint --test
    php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
    php vendor/bin/phpunit --fail-on-skipped

The dry probe must state that no AWS calls were made. Do not add --send locally.
The CloudFormation JSON tests are structural checks, not AWS service validation.

## Configure staging later

Use AWS region af-south-1 and an existing standard SNS topic. Set
GOVERNANCE_SNS_TOPIC_ARN to its actual ARN. Set AWS_REGION=af-south-1.
Keep GOVERNANCE_SNS_STAGING_PROBE_ENABLED=false until a test send is authorized.
Only an ECS staging workload can resolve the real probe transport. Use task-role
credentials supplied by ECS, never static keys or injected local profiles.

The probe role needs sns:Publish and sns:ListSubscriptionsByTopic scoped to
that topic. The ordinary API/worker roles do not need sns:Publish for automatic
alarms. ECS log shipping needs its own execution-role permissions.

Set LOG_CHANNEL=stderr, LOG_LEVEL=info and
LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter on the API, workers and
refresher. Shipping must preserve each complete JSON record and send each
record once into the same staging CloudWatch log group. This config is a
required dependency for the JSON filter patterns. Text-formatted logs will
not match. Test the filters against real captured records in staging.

Review infrastructure/cloudformation/governance-alarms.json. Its parameters
are Environment, LogGroupName, NotificationTopicArn, EnableActions,
GateThreshold and FreshnessThreshold. The topic and log group must already
exist; actions default to false. Use the same topic ARN as the PHP config.
Deploying the template creates metric filters and alarms and requires separate
explicit authorization. EnableActions=true enables ALARM and OK notifications.

Preserve the topic policy's existing statements. Add least-privilege permission
for the CloudWatch service principal with SourceAccount and SourceArn conditions
for these specific alarms. Confirm encrypted-topic KMS permissions if applicable.
No policy is overwritten or deployed by this batch.

## Staging evidence checklist (all pending)

1. Record deployed commit, task definitions, region, log group and topic ARN.
2. Record the expected email subscription's ARN and confirmed status.
   PendingConfirmation or Deleted is not accepted. The subscriber must confirm
   the AWS email. Review any subscription filter policy.
3. After explicit send authorization, enable the staging probe configuration
   and invoke governance:sns-probe with --send, the actual --email, and a unique
   non-sensitive --reference. It verifies confirmation before Publish.
4. Record returned MessageId AND inbox receipt containing the same reference.
   MessageId alone is insufficient. Disable the probe switch after verification.
5. Exercise Redis outage, then verify denied new commands retain their keys and
   FINAL replay still succeeds. Count at least five canonical unavailable events
   in one aligned 300-second period. Observe the actual metric and ALARM state
   transition, then receipt of the CloudWatch SNS notification.
6. Exercise the refresher freshness-critical event in a controlled staging
   setup. Observe its metric, alarm transition and inbox receipt.
7. Restore healthy governance snapshots, verify money commands resume only with
   fresh validated data, and observe OK notification. Confirm no duplicate
   financial effects. Do not use real-money accounts.
8. Exercise SNS permission denial with a controlled staging test role. The
   probe must exit nonzero, and money-command behavior must be unchanged.
9. Confirm separate monitoring for stalled log ingestion and refresher liveness
   under C4. Event absence is not health evidence.

No staging send command is executed by the local test instructions. A staging
probe confirms the SDK-to-SNS path; the alarm exercises independently confirm
the log-to-metric-to-alarm-to-SNS path. Both are necessary.

## Responding

Check Redis connectivity, snapshot fields and validation age, refresher lease
owner and health, and AppConfig errors. Never raise the freshness bound or
force writes on to silence an alarm. Restore validated data and verify
recovery. For missing notification, inspect alarm actions, topic policy/KMS,
confirmed subscription and filtering, and inbox suppression/spam.
