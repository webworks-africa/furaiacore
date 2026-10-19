# Offline checks only. No AWS calls, resources, approvals or notifications.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
python -m unittest discover -s infrastructure/tests -p test_appconfig_approval.py -v
if ($LASTEXITCODE -ne 0) { throw 'AppConfig approval contracts failed.' }
python infrastructure/validate_staging.py
if ($LASTEXITCODE -ne 0) { throw 'Full offline infrastructure validation failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_browser.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete no-skip/browser/style/static/infrastructure/image/audit acceptance failed.' }
Write-Output 'AppConfig approval local checks passed. Review, commit/push and require both CI jobs. Distinct human assignments and actual AWS staging execution remain unverified; activation stays disabled.'
