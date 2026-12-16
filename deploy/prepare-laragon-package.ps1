[CmdletBinding()]
param(
    [string]$SourcePath,
    [string]$OutputDirectory
)

$ErrorActionPreference = 'Stop'
$scriptRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
if (-not $SourcePath) {
    $SourcePath = (Resolve-Path (Join-Path $scriptRoot "..")).Path
}
if (-not $OutputDirectory) {
    $OutputDirectory = Join-Path $scriptRoot "output"
}
New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null

$stage = Join-Path $OutputDirectory "nhl-hr-stage"
if (Test-Path $stage) {
    Remove-Item -Recurse -Force $stage
}
New-Item -ItemType Directory -Force -Path $stage | Out-Null

$excludeNames = @(
    '.git', '.gitignore', '.phpunit.result.cache', 'node_modules',
    'playwright-report', 'test-results', 'vendor',
    'deploy', 'tests', 'phpunit.xml', 'playwright.config.cjs',
    'package.json', 'package-lock.json', 'composer.lock'
)

Get-ChildItem -LiteralPath $SourcePath -Force | Where-Object {
    $excludeNames -notcontains $_.Name
} | Copy-Item -Destination $stage -Recurse -Force

$vendorSource = Join-Path $SourcePath "vendor"
if (-not (Test-Path $vendorSource)) {
    throw "Composer vendor directory is missing. Run composer install --no-dev before packaging."
}
Copy-Item -LiteralPath $vendorSource -Destination (Join-Path $stage "vendor") -Recurse -Force

$stageStorage = Join-Path $stage "storage"
New-Item -ItemType Directory -Force -Path (Join-Path $stageStorage "uploads\photos") | Out-Null
New-Item -ItemType Directory -Force -Path (Join-Path $stageStorage "uploads\documents") | Out-Null

$timestamp = Get-Date -Format "yyyyMMdd-HHmmss"
$zipPath = Join-Path $OutputDirectory "nhl-hr-$timestamp.zip"
Compress-Archive -Path (Join-Path $stage "*") -DestinationPath $zipPath -Force
Remove-Item -Recurse -Force $stage

Write-Output "Prepared deployment package:"
Write-Output $zipPath
