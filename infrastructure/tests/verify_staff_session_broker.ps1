# Offline/local acceptance only; no AWS resources, invocations or deployment.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')

python -m unittest discover -s infrastructure/tests -p test_staff_session_broker.py -v
if ($LASTEXITCODE -ne 0) { throw 'Focused session broker tests failed.' }

powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_key_container.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }

Write-Output 'Session broker local checks passed. Commit/push and verify both CI jobs before advancing.'
