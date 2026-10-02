# Staff-key receiver container preparation

This batch prepares a container command and health check. ECS wiring, activation
and actual AWS acceptance follow separately. Do not run `staff-keys` with real
credentials now: valid enabled configuration causes real S3 reads immediately.

## Required future container inputs

| Input | Required value |
| --- | --- |
| Command | `staff-keys` |
| UID/GID | `1000:1000` |
| APP_ENV / APP_DEBUG | `staging` / `false` |
| AWS_REGION | `af-south-1` |
| STAFF_COGNITO_KEY_DISTRIBUTION_ENABLED | `true`, only at authorized activation |
| STAFF_COGNITO_KEY_BUCKET_OWNER | Deployment-supplied dedicated staging account ID |
| STAFF_COGNITO_KEY_BUCKET | `furaia-staff-keys-<account ID>-af-south-1`, from publisher outputs |
| STAFF_COGNITO_ISSUER | Exact staff pool issuer, from publisher outputs |
| STAFF_COGNITO_JWKS_BUNDLE_PATH | `/var/run/furaia-staff-keys/cognito-jwks.json` |
| STAFF_COGNITO_JWKS_MAX_AGE_SECONDS | `3600` |
| Credentials | ECS-injected relative/full workload credential URI; never static keys |
| Volume | Exact directory above; receiver writable, API read-only, owner 1000, mode 0700 |
| Health command | `php /var/www/html/infrastructure/container/staff-keys-health.php` |

Do not inject APP_KEY, database/Redis passwords or fake-rail secrets into the
receiver. Use its own container filesystem; do not share Laravel bootstrap/cache
with the API. The one-shot receiver's real transport uses only ECS credentials.
The API/receiver will share a task IAM role: exact-object S3 GetObject and
context-restricted KMS Decrypt must be added in the next infrastructure batch.
The existing private S3 gateway policy currently permits ECR layers only.

## Order and acceptance

1. Verify this container batch locally and both existing CI jobs.
2. Prepare conditional ECS sharing, health dependency, exact reader IAM and S3
   gateway allowance, retaining zero counts and disabled staff HTTP activation.
3. Obtain deployment account, staff identity/publisher outputs, approved image
   digest and explicit provisioning authorization. Provision and activate only
   in the reviewed order documented by the infrastructure runbooks.
4. In staging, prove the same timestamp/keys published in S3 reach the local
   volume, then prove rotation, reader continuity, publisher/receiver outage,
   stale rejection and recovery. Check actual volume UID/mode and read-only API
   mount. Record bundle timestamps, task IDs, logs and observed health transitions.
5. Keep HTTP authentication, private Cognito connectivity, PKCE/state/nonce and
   operational C3.1/C3.2 acceptance separate. This does not enable real money.

The image VOLUME initializes new Docker volumes. Existing incorrectly owned
volumes fail preflight. Do not fix permissions by making key directories broadly
writable. No root repair process is added. A fresh API task's volume starts empty;
future ECS startup dependency must wait for healthy keys. If no valid bundle can
be fetched, health stays unhealthy; already present data still expires normally.

## Offline checks on Windows PowerShell

From the repository root, run the complete fail-fast local script:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_container.ps1
```

The execution-policy override applies only to that process. The script stops at
the first failing check and includes the Linux Docker build and both isolated
container checks. It does not change application deployment inputs.

Run the PHP focused tests first, then Staff/Governance regressions, Pint, PHPStan,
full suite with `--fail-on-skipped`, infrastructure validation, audit and diff
checks. `infrastructure/tests/check_staff_key_container.py` requires the Linux
Docker engine and a built production image. Every test container uses
`--network=none`; no actual AWS delivery is claimed.

For the image, pull `php:8.2-apache-bookworm` and `composer:2.8`, resolve RepoDigests,
and pass those exact digests as PHP_IMAGE and COMPOSER_IMAGE build arguments.
Run both `check_container.py` and `check_staff_key_container.py`. Both are mandatory
in CI; do not skip the new image checks to obtain a green result. The supervisor
checks stop within bounded deadlines, including an actual 15-second timeout.

## Cost implications

This preparation creates nothing and incurs no AWS cost. Intended deployment is
one receiver sidecar per API task, sharing that task's Fargate allocation rather
than adding a separate billed task. CPU/memory headroom must be measured in
staging before deciding whether to increase task size. At one completed attempt
per 60 seconds, each sidecar makes at most about 43,200 reads per 30-day month;
attempt duration reduces that count. Include regional S3 GET, KMS decrypt, log
volume and any required Fargate size increase in the deployment estimate. The
publisher estimate is separate. Do not treat a planning request count as an AWS
price quote or operational cost proof.
