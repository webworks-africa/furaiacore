# Offline/local acceptance only; no AWS resources, invocations or deployment.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')

python -m unittest discover -s infrastructure/tests -p test_staff_session_wiring.py -v
if ($LASTEXITCODE -ne 0) { throw 'Focused private session wiring tests failed.' }

php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff/LambdaCognitoUserApiTest.php tests/Feature/Staff/SessionBrokerBindingTest.php
if ($LASTEXITCODE -ne 0) { throw 'Focused Lambda transport/binding tests failed.' }

powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_container.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }

Write-Output 'Private session wiring local checks passed. Commit/push and verify both CI jobs before advancing.'
