# Offline/local acceptance only. No deployment or AWS calls.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')

python -m unittest discover -s infrastructure/tests -p test_staff_key_wiring.py -v
if ($LASTEXITCODE -ne 0) { throw 'Focused staff key wiring tests failed.' }

# Reuse the complete PHP, infrastructure, audit and mandatory isolated image checks.
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_container.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }

Write-Output 'Staff key task sharing passed local checks. Commit/push and verify both CI jobs before advancing.'
