[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$OutputDirectory,
    [string]$OrtHome = $env:ORT_HOME,
    [string]$JavaHome = $env:ORT_JAVA_HOME
)

$ErrorActionPreference = 'Stop'
$repository = Split-Path -Parent $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($OrtHome)) {
    throw 'Set ORT_HOME to the ORT 100.0.0 distribution'
}
$ort = Join-Path $OrtHome 'bin/ort.bat'
if (-not (Test-Path -LiteralPath $ort)) {
    throw 'Set ORT_HOME to the ORT 100.0.0 distribution'
}
if ($JavaHome) { $env:JAVA_HOME = $JavaHome }

$version = & $ort --version 2>&1 | Out-String
if ($LASTEXITCODE -ne 0 -or $version -notmatch '100\.0\.0') {
    throw 'ORT 100.0.0 and Java 25 are required'
}

$output = [IO.Path]::GetFullPath($OutputDirectory)
if (Test-Path -LiteralPath $output) {
    throw 'Choose a new output directory so a previous result is not overwritten'
}
New-Item -ItemType Directory -Path $output | Out-Null
$inputDirectory = Join-Path $output 'input'
$inputs = @(
    'backend/composer.json', 'backend/composer.lock'
)

# Package managers may install dependencies; keep those writes outside the checkout.
$hashes = foreach ($relative in $inputs) {
    $source = Join-Path $repository $relative
    $destination = Join-Path $inputDirectory $relative
    New-Item -ItemType Directory -Path (Split-Path -Parent $destination) -Force | Out-Null
    Copy-Item -LiteralPath $source -Destination $destination
    [ordered]@{ path = $relative; sha256 = (Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash.ToLowerInvariant() }
}
$hashes | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $output 'inputs.json') -Encoding utf8

$config = Join-Path $PSScriptRoot 'licenses/ort.yml'
& $ort -c $config analyze -i $inputDirectory -o (Join-Path $output 'analysis') -f JSON
if ($LASTEXITCODE -ne 0) { throw 'ORT dependency analysis failed; inspect its reported issues' }

& $ort -c $config report -i (Join-Path $output 'analysis/analyzer-result.json') `
    -o (Join-Path $output 'reports') -f 'CycloneDX,StaticHTML,PlainTextTemplate'
if ($LASTEXITCODE -ne 0) { throw 'ORT report generation failed' }

Write-Output "Dependency reports: $output"
