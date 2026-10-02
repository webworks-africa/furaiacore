# Conditional staff-key ECS sharing

Status: preparation only. No AWS calls, deployment, notification or activation is
authorized by this batch. Use ADR-031 together with the foundation, identity,
publisher and receiver runbooks. The account ID remains a deployment-time input.

## Default and enabled configurations

| Control | Default | Future reviewed configuration |
| --- | --- | --- |
| Workload StaffKeysEnabled | false | true adds the receiver, volume and exact reader grant |
| Workload StaffPoolId | empty | Dedicated af-south-1 pool ID from reviewed publisher/identity outputs |
| Workload StaffKeyKmsKeyId | empty | UUID from publisher KeyEncryptionArn; ARN derived in guarded account/region |
| Foundation StaffKeyReadsEnabled | false | true adds exact reader/object gateway allowance |
| Foundation StaffKeyReaderRoleName | empty | Exact generated name from workload StaffKeyReaderRoleName output |
| API / worker / refresher counts | 0 / 0 / 0 | Separate authorization and RuntimeAcceptance=verified required |
| API staff HTTP / session check / receiver CLI fetch | false / false / false | HTTP/session activation remains a separate change |
| Receiver fetch | Receiver absent | true only inside the opted-in receiver container |
| Shared bundle | No explicit shared mount | Receiver writable; API read-only; private directory UID 1000/mode 0700 |
| Freshness bounds | Governance 90 seconds | Keys maximum 3,600 seconds; governance unchanged |

The API task role's optional managed policy grants the fixed object GetObject and
only S3-mediated KMS Decrypt for that object's context. The endpoint's optional
policy additionally pins the exact generated role ARN. Sharing IAM does not give
per-container IAM or network isolation: both containers have the same task role
and ENI/security group. Application passwords stay out of the receiver container.
The execution role retains only its existing pull/log/secret-startup permissions;
application containers use the task role for SDK calls.

## Prepare inputs offline

After future authorized provisioning, save reviewed foundation and publisher
Outputs arrays, or describe-stacks JSON with exactly one stack, to local files.
Use their actual exported paths and actual account/image values. This example
reads values interactively rather than embedding unknown deployment details:

```powershell
$accountId = Read-Host 'Dedicated staging account ID'
$imageUri = Read-Host 'Scanned immutable ECR image URI including sha256 digest'
$foundationOutputs = Read-Host 'Reviewed foundation outputs JSON path'
$publisherOutputs = Read-Host 'Reviewed publisher outputs JSON path'
$outputPath = Read-Host 'New workload parameter JSON path'

python infrastructure/prepare_workload_parameters.py `
    --foundation-outputs $foundationOutputs `
    --staff-key-outputs $publisherOutputs `
    --account-id $accountId --image-uri $imageUri --output $outputPath
if ($LASTEXITCODE -ne 0) { throw 'Workload parameter preparation failed.' }
```

Do not run this example now with invented outputs. It makes no AWS calls but
cannot prove exported resources or ownership are genuine. It refuses to overwrite
a reviewed parameter file and ALWAYS leaves all counts zero, acceptance pending
and sharing disabled, even if input exports contain activation-looking values.
The optional publisher argument fills StaffPoolId and StaffKeyKmsKeyId only.
Foundation-only invocation remains supported with those two inputs empty.

## Provisioning order — requires separate authorization

1. Obtain reviewed account/region/AZ/CIDR/engine/quota/access/budget inputs from
   the foundation runbook. Review and authorize that stack separately with
   StaffKeyReadsEnabled=false and an empty reader name. No workload runs.
2. Provision the reviewed dedicated staff identity and disabled publisher stacks
   under their separate authorizations. Export pool issuer, bucket/object and KMS
   key ARN. Verify bucket ownership, KMS policy and BucketKeyEnabled=false.
3. Prepare zero-count workload parameters above. In a separately reviewed change
   set, set StaffKeysEnabled=true with the verified pool ID and key UUID; leave
   counts zero and RuntimeAcceptance=pending. This creates task definitions and
   the optional reader policy, not running receiver processes. Complete all
   bootstrap/migration prerequisites from the foundation runbook.
4. Obtain StaffKeyReaderRoleName/Arn from actual workload outputs. Review the
   foundation update with that exact name and StaffKeyReadsEnabled=true, retaining
   all other parameters/resources. Role names have no paths/wildcards; ARN derives
   from the same guarded account. This two-stage sequence avoids cross-stack
   creation cycles. Allow for endpoint/IAM propagation; do not assume immediate
   authorization from a completed change set.
5. Separately authorize publisher activation and prove a valid encrypted object
   with original fetched_at, expected issuer and reviewed key material. Confirm
   scheduler, logs and alarm behavior. No SNS subscription/delivery is claimed.
6. Complete runtime-role acceptance and the false AppConfig/refresher prerequisites.
   After separate activation authorization, set RuntimeAcceptance=verified and
   approved counts. Each API task's receiver must become healthy before API start.
   API-side key fetching remains disabled. Staff HTTP/session checks stay disabled.
7. Record the staging exercises below. Do not mark C3.1, C3.2, staff SSO or live
   money ready from this template preparation or isolated Docker evidence.

On a new task there is no existing bundle. Receiver StartTimeout=120 is placed on
that prerequisite container; health uses interval 30, timeout 5, retries 3 and
start period 60. Failed downloads retain a still-valid bundle but cannot extend
its original timestamp. HEALTHY dependency checks startup only. Thereafter the
essential receiver contributes to task health/replacement, with observable delay.
The prepared verifier independently rejects stale keys when used; it is not yet
wired into enabled staff HTTP authentication. Reverse dependency ordering lets
ECS stop the API before its receiver; exercise actual stop order in staging.

## Required staging evidence

| Exercise | Required evidence |
| --- | --- |
| Provenance and allowed read | Publisher object ARN, KMS key, bucket owner, original fetched_at and installed identical bytes; no static AWS credentials |
| Least privilege | Actual reader GetObject allowed; other object, bucket listing, Put/Delete, direct KMS Decrypt denied; worker/refresher roles remain denied |
| Mount and cold start | Actual Fargate volume owner/mode; API write failure; empty volume unhealthy; API does not start before valid keys |
| Rotation | New real pool key set reaches receiver/API reader; original timestamp unchanged; old/unknown keys fail according to pool rotation evidence |
| Outage and expiry | Stop authorized publisher or remove reviewed read access; failed refresh preserves bytes; original-age expiry rejects bundle despite new file mtime |
| Recovery | Restore access/publication; fresh original bundle becomes healthy; record task replacement/startup transitions and durations |
| Process failure | Terminate receiver and verify essential task/service behavior; TERM cleanup, API-before-receiver shutdown and replacement volume permissions |
| Headroom and logs | API latency, CPU/memory, receiver command duration, log driver behavior and costs under intended load |

Capture expected failures as evidence; do not broaden policies, change 90/3,600
bounds or substitute a fake production transport to make an exercise pass. No
unsafe/delete/disable exercise is authorized merely by being listed here.

## Local acceptance

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_wiring.ps1
```

The script runs the focused offline branch/policy/input contracts, then the
preceding complete fail-fast PHP/infra/audit/Docker verification script. Real
Redis tests and both isolated Docker checks remain mandatory in CI. The Docker
image build may download locked dependencies; a failed download is a failed check,
not permission to skip platform requirements, disable TLS or copy local vendor.

## Costs and rollback preparation

No billable resource is created by this batch. The receiver runs inside each
existing API task's CPU/memory allocation (256 CPU units/512 MiB currently), not
as a new billed ECS task. Measure headroom before increasing task size. Per active
receiver, the 60-second post-attempt wait permits at most about 43,200 S3 reads per
30-day month; include regional GET/KMS/log charges plus any reviewed size increase.
No new NAT/interface endpoint is added. Publisher, foundational infrastructure
and retained-resource costs remain those documented by their runbooks; approve
an actual af-south-1 estimate before provisioning, not a presumed free allowance.

Future rollback must stop API tasks or restore the disabled zero-count workload
configuration before removing endpoint allowance/reader grants. Disabling sharing
removes its explicit volume/mount/dependency and grant, leaves HTTP disabled, and
returns endpoint policy to ECR-only when separately disabled. Never delete the
retained bucket/KMS key as an automatic rollback. Mixed revisions and changes to
Bucket Keys need separate review and actual denied/allowed-read checks. Nothing
is rolled back, stopped or deleted during preparation.


### Windows rename contention during local checks

The receiver installer uses a bounded Windows-only rename retry policy: at most
25 attempts, with 2 ms between failures and fresh validation before each attempt.
It does not unlink the destination or fall back to copying. Persistent failure is
reported with its native warning attached and temporary files are cleaned by the
installer. POSIX production retains a single atomic same-directory rename.
The original concurrent-reader test is unchanged; rerun it repeatedly before
complete acceptance after this correction. Do not skip it or substitute delayed
readers, and do not regard a local Windows pass as actual Fargate evidence.
