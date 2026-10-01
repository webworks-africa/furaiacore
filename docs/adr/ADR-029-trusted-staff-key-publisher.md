# ADR-029: Dedicated trusted staging staff-key publisher

Status: Prepared; local acceptance and CI pending. No deployment.
Date: 2026-10-01

Define a new account/region-guarded stack with a dedicated private S3 bucket,
versioning, bucket-owner-enforced ownership, TLS-only access, a rotating KMS key
and explicit encrypted-object headers. Retain bucket/key on deletion/replacement.
Noncurrent object versions expire after 30 days; current data is not given a
lifecycle expiry. Bucket writes are denied outside the publisher role and fixed
staff/cognito-jwks.json object. Publisher IAM permits only exact-object PutObject,
KMS GenerateDataKey via regional S3 and exact encryption context, and its own log
streams. It cannot read/delete keys, administer Cognito, access financial data or
send SNS messages. Account administrators still control IAM/resource policies;
separate deployment/change approval controls and independent review remain needed.

The Lambda runs outside the application VPC to fetch public Cognito JWKS without
adding NAT/public egress to private API/database/Redis workloads. Derive the URL
only from the reviewed dedicated staff pool ID; require af-south-1, normal verified
HTTPS, TLS 1.2+, no proxies, no redirects, HTTP 200 and identity encoding. Read at
most 65,537 bytes. Reject malformed/duplicate JSON fields, empty/oversized key sets,
private parameters, duplicate/invalid IDs, noncanonical RSA components, unsupported
algorithm/use/type and RSA modulus/exponent strength defects. Publish only six
allowlisted JWK fields. This structural check does not prove private-key possession;
backend verification still validates actual RSA signatures and keys.

Set fetched_at to the start of the successful fetch, conservatively preceding
network latency. Never copy old S3 data, honor a 304, append retired keys or let
an event choose a source/destination/time. A new fetch is required for each write.
The publisher source is embedded byte-for-byte in the reviewed CloudFormation
file; offline tests reject drift. No regeneration or code upload occurs at runtime.

Single reserved concurrency, 20-second Lambda timeout, 5-second source timeout,
2/5-second S3 connect/read timeouts, and zero SDK/async/schedule retries bound each
attempt. Two-minute scheduling defaults disabled; PUBLISHER_ENABLED also guards
manual invocation before SDK/HTTP operations. Lambda's AWS-provided role credentials
are used by boto3, with no credential inputs or static keys. The managed Python
3.12 runtime supplies boto3/botocore; version capture and actual compatibility
must be verified in staging. We do not claim SDK-version pinning in this inline
runtime preparation. Reserved concurrency availability is a deployment prerequisite.

Emit only success/failure EMF telemetry, without keys, event inputs or SDK exception
payloads. Three 2-minute periods with no publication success (zero or missing)
prepare an unavailable alarm. Actions remain disabled with the publisher. An
optional same-account/region SNS topic name supplies an action; no topic/subscription
is created. Notification delivery and confirmed email subscription need explicit
staging evidence. This new alarm does not complete C3.2 money-gate operations.

This stack prepares the publisher only. ECS per-task receiver IAM, exact S3 gateway
permission, writable receiver/read-only API volume, scheduling, health and recovery
must follow in C4.2b3b2. Existing S3 gateway policy permits ECR layer GetObject only;
private routing is not an allowance to this bucket. The 3,600-second key bound and
90-second governance bound remain independent and unchanged. No HTTP staff access,
real users, deployment, notifications or live money are enabled.

Offline tests use real RSA fixture keys, simulated HTTPS/S3 boundaries, guarded
parameter generation and resource-policy contracts. They do not prove AWS policy
evaluation, TLS endpoint availability, Lambda credentials/runtime behavior, alarm
latency or delivery. Actual deployment/rotation/denied writes/process failure/
stale rejection/recovery and independent security review remain required.

References:
- https://docs.aws.amazon.com/cognito/latest/developerguide/amazon-cognito-user-pools-using-tokens-verifying-a-jwt.html
- https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-lambda-function.html
- https://docs.aws.amazon.com/AmazonS3/latest/API/API_PutObject.html
