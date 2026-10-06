# Local acceptance only. No AWS resources, calls or deployment.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
php vendor/bin/phpunit --fail-on-skipped tests/Feature/Staff/CognitoHttpGuardTest.php tests/Feature/Staff/CognitoStaffIdentityTest.php tests/Feature/Staff/StaffAuthTest.php
if ($LASTEXITCODE -ne 0) { throw 'Focused staff HTTP tests failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_container.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }
Write-Output 'Guarded staff HTTP local checks passed. Review results, commit/push and wait for both CI jobs.'
