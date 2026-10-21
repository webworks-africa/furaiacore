# Local acceptance only. No AWS calls, sends, provisioning or monetary operations.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
python -m pip install -r infrastructure/requirements.txt
if ($LASTEXITCODE -ne 0) { throw 'Contract validator dependency installation failed.' }
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/BusinessFinance tests/Feature/BusinessFinance
if ($LASTEXITCODE -ne 0) { throw 'Business Finance focused tests failed; PostgreSQL/runtime/concurrency checks remain mandatory.' }
php vendor/bin/pint --test
if ($LASTEXITCODE -ne 0) { throw 'Pint failed.' }
php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
if ($LASTEXITCODE -ne 0) { throw 'PHPStan failed.' }
python infrastructure/validate_business_finance_contract.py
if ($LASTEXITCODE -ne 0) { throw 'BF1/BF2a contracts or actual route inventory failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staging_preflight.ps1
if ($LASTEXITCODE -ne 0) { throw 'Full no-skip/browser/infrastructure/image/dependency acceptance failed.' }
Write-Output 'BF2a local acceptance passed. Review BF2a-FILES.txt, commit/push and require both CI jobs. BF2b recipient sharing/acceptance and BF3-BF8 remain pending; AWS remains deferred.'
