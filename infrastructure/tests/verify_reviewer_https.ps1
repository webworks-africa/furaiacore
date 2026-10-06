# Complete local acceptance only; no AWS calls, resources or deployment.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
python -m unittest discover -s infrastructure/tests -p test_reviewer_https.py -v
if ($LASTEXITCODE -ne 0) { throw 'Focused private HTTPS contracts failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_staff_http.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete local acceptance failed.' }
Write-Output 'Private reviewer HTTPS local checks passed. Review, commit/push and require both CI jobs before advancing.'
