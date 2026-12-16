[CmdletBinding()]
param(
    [string]$DatabaseName = "nhl_hr",
    [string]$DatabaseUser = "root",
    [SecureString]$DatabasePassword,
    [string]$OutputDirectory
)

$ErrorActionPreference = 'Stop'
$scriptRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
if (-not $OutputDirectory) {
    $OutputDirectory = Join-Path $scriptRoot "backups"
}
New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null

$mysqldump = Get-ChildItem -Path "C:\laragon\bin\mysql" -Filter mysqldump.exe -Recurse -ErrorAction SilentlyContinue |
    Sort-Object FullName -Descending |
    Select-Object -First 1
if (-not $mysqldump) {
    throw "mysqldump.exe was not found under C:\laragon\bin\mysql."
}

$plainPassword = ''
if ($DatabasePassword) {
    $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($DatabasePassword)
    try {
        $plainPassword = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
    }
}

$timestamp = Get-Date -Format "yyyyMMdd-HHmmss"
$backupPath = Join-Path $OutputDirectory "$DatabaseName-$timestamp.sql"
$arguments = @(
    "--host=127.0.0.1",
    "--port=3306",
    "--user=$DatabaseUser",
    "--routines",
    "--triggers",
    "--single-transaction",
    "--hex-blob"
)
if ($plainPassword) {
    $arguments += "--password=$plainPassword"
}
$arguments += "--result-file=$backupPath"
$arguments += $DatabaseName

& $mysqldump.Source $arguments
if ($LASTEXITCODE -ne 0) {
    throw "mysqldump failed with exit code $LASTEXITCODE."
}

Write-Output "Created database backup:"
Write-Output $backupPath
