# Complete local acceptance only. No AWS calls, deployment or activation.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
node --version
if ($LASTEXITCODE -ne 0) { throw 'Node.js 24 is required for the reviewer protocol tests.' }
$nodeMajor = [int]((& node --version).Trim().TrimStart('v').Split('.')[0])
if ($nodeMajor -lt 24) { throw 'Use Node.js 24 or later; CI uses Node.js 24.' }
$reviewerTests = @(Get-ChildItem tests/Reviewer/*.test.mjs | ForEach-Object { $_.FullName })
if ($reviewerTests.Count -eq 0) { throw 'Reviewer tests missing.' }
node --test @reviewerTests
if ($LASTEXITCODE -ne 0) { throw 'Reviewer PKCE protocol tests failed.' }
python -m unittest discover -s infrastructure/tests -p test_reviewer_client.py -v
if ($LASTEXITCODE -ne 0) { throw 'Reviewer configuration/security contracts failed.' }
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
php vendor/bin/phpunit --fail-on-skipped tests/Unit/Staff/CognitoIdTokenVerifierTest.php tests/Feature/Staff/ReviewerClientTest.php tests/Feature/Staff/CognitoStaffIdentityTest.php
if ($LASTEXITCODE -ne 0) { throw 'Reviewer signed identity/runtime HTTP checks failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_https.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete no-skip/style/static/infrastructure/image/audit acceptance failed.' }
Write-Output 'Reviewer client local checks passed. Review results, commit/push and require both CI jobs; actual browser/AWS staging acceptance remains pending.'
