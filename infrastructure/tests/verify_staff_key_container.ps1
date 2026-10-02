# Local verification only. Builds a disposable test image; never calls AWS or deploys.
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Set-Location (Join-Path $PSScriptRoot '..\..')

function Invoke-Checked {
    param([string]$Program, [string[]]$Arguments)
    & $Program @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "$Program $($Arguments -join ' ') failed with exit code $LASTEXITCODE."
    }
}

Invoke-Checked php @('artisan', 'config:clear')
Invoke-Checked php @('vendor/bin/phpunit', '--fail-on-skipped', 'tests/Unit/Staff/StaffKeysContainerHealthTest.php')
Invoke-Checked php @('vendor/bin/phpunit', '--fail-on-skipped', 'tests/Unit/Staff', 'tests/Feature/Staff/StaffRefreshCognitoKeysTest.php')
Invoke-Checked php @('vendor/bin/phpunit', '--fail-on-skipped', 'tests/Feature/Staff')
Invoke-Checked php @('vendor/bin/phpunit', '--fail-on-skipped', 'tests/Feature/Governance')
Invoke-Checked php @('vendor/bin/pint', '--test')
Invoke-Checked php @('vendor/bin/phpstan', 'analyse', '--memory-limit=1G', '--no-progress')
Invoke-Checked php @('vendor/bin/phpunit', '--fail-on-skipped')
Invoke-Checked python @('infrastructure/validate_staging.py')
Invoke-Checked composer @('audit', '--locked')
Invoke-Checked git @('diff', '--check')

$osType = & docker info --format '{{.OSType}}'
if ($LASTEXITCODE -ne 0 -or "$osType".Trim() -ne 'linux') {
    throw 'Start Docker Desktop with the Linux engine. Container checks are required.'
}
Invoke-Checked docker @('pull', 'php:8.2-apache-bookworm')
Invoke-Checked docker @('pull', 'composer:2.8')
$phpImage = & docker image inspect php:8.2-apache-bookworm --format '{{index .RepoDigests 0}}'
if ($LASTEXITCODE -ne 0 -or "$phpImage" -notmatch '@sha256:[a-f0-9]{64}$') {
    throw 'Cannot resolve the PHP image digest.'
}
$composerImage = & docker image inspect composer:2.8 --format '{{index .RepoDigests 0}}'
if ($LASTEXITCODE -ne 0 -or "$composerImage" -notmatch '@sha256:[a-f0-9]{64}$') {
    throw 'Cannot resolve the Composer image digest.'
}
$phpImage = "$phpImage".Trim()
$composerImage = "$composerImage".Trim()
Write-Output "PHP base: $phpImage"
Write-Output "Composer base: $composerImage"
Invoke-Checked docker @('build', '--build-arg', "PHP_IMAGE=$phpImage", '--build-arg', "COMPOSER_IMAGE=$composerImage", '-t', 'furaia-staff-keys:local', '.')
Invoke-Checked python @('infrastructure/tests/check_container.py', '--image', 'furaia-staff-keys:local')
Invoke-Checked python @('infrastructure/tests/check_staff_key_container.py', '--image', 'furaia-staff-keys:local')
Invoke-Checked git @('status', '--short')
Write-Output 'Local batch checks passed. Commit/push only after reviewing output; both CI jobs must pass before the next batch.'
