# Offline/local acceptance only. No AWS calls, uploads, approvals or deployments.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
python -m unittest discover -s infrastructure/tests -p test_staging_preflight.py -v
if ($LASTEXITCODE -ne 0) { throw 'Staging preflight contracts failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_appconfig_approval.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }
Write-Output 'Staging preflight local acceptance passed. Require both CI jobs; report completeness never authorizes provisioning or proves AWS staging evidence.'
