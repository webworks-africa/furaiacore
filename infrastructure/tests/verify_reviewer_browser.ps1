# Local checks only. Installs test dependencies/browser; never calls AWS or enables staging.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')
php artisan config:clear
if ($LASTEXITCODE -ne 0) { throw 'Configuration clear failed.' }
npm ci --prefix tests/ReviewerBrowser --ignore-scripts --no-fund
if ($LASTEXITCODE -ne 0) { throw 'Locked browser test dependency installation failed.' }
npm audit --prefix tests/ReviewerBrowser --audit-level=low
if ($LASTEXITCODE -ne 0) { throw 'Browser test dependency audit failed.' }
node tests/ReviewerBrowser/node_modules/@playwright/test/cli.js install chromium
if ($LASTEXITCODE -ne 0) { throw 'Required Chromium installation failed. Do not skip the browser checks.' }
node tests/ReviewerBrowser/node_modules/@playwright/test/cli.js test --config tests/ReviewerBrowser/playwright.config.mjs
if ($LASTEXITCODE -ne 0) { throw 'Reviewer browser acceptance failed.' }
powershell -NoProfile -ExecutionPolicy Bypass -File infrastructure/tests/verify_reviewer_client.ps1
if ($LASTEXITCODE -ne 0) { throw 'Complete no-skip/style/static/infrastructure/image/audit acceptance failed.' }
Write-Output 'Reviewer browser local acceptance passed. Review, commit/push and require both CI jobs. Real TLS/Cognito/AWS staging evidence remains pending.'
