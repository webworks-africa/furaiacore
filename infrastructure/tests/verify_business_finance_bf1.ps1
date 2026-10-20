# Local development only. No AWS calls, resources, sends or real provider operations.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
python -m pip install -r infrastructure/requirements.txt
if ($LASTEXITCODE -ne 0) { throw 'Offline validator dependency installation failed.' }
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/BusinessFinance tests/Feature/BusinessFinance
if ($LASTEXITCODE -ne 0) { throw 'BF1 focused tests failed. Do not skip PostgreSQL/runtime/concurrency checks.' }
php vendor/bin/pint --test
if ($LASTEXITCODE -ne 0) { throw 'Pint failed.' }
php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
if ($LASTEXITCODE -ne 0) { throw 'PHPStan failed.' }
python infrastructure/validate_business_finance_contract.py
if ($LASTEXITCODE -ne 0) { throw 'Business Finance contract validation failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staging_preflight.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete existing no-skip/browser/full-suite/infrastructure/image/audit acceptance failed.' }
Write-Output 'BF1 complete local acceptance passed. Review BF1-FILES.txt only, commit/push and require both CI jobs. BF2-BF8/provider/staging/live-money evidence remains pending.'
