param (
    [Parameter(Mandatory=$true)]
    [string]$RepoName,
    [Parameter(Mandatory=$true)]
    [string]$Name,
    [boolean]$RunPerformance = $True
)
$ErrorActionPreference = 'Stop'

if (!$RunPerformance) {
    Write-Output "Skipping performance tests: RunPerformance is not set for '$Name'"
    return
}

# The Enterprise data file, which fetch-assets.ps1 links into the package's
# assets folder when the data license is set, or the free Lite file, which it
# always links there.
$dataFile = @('51Degrees-EnterpriseIpiV41.ipi', '51Degrees-LiteIpiV41.ipi') |
    ForEach-Object { Join-Path $PWD $RepoName 'assets' $_ } |
    Where-Object { Test-Path -LiteralPath $_ } |
    Select-Object -First 1
if (-not $dataFile) {
    throw "Neither the Enterprise nor the Lite data file is in $RepoName/assets, so the performance example cannot run"
}

# The figure that follows $Label in the example's output, which prints its
# results for people rather than as JSON.
function Get-Figure ([string[]]$Lines, [string]$Label) {
    foreach ($line in $Lines) {
        if ($line -match "^\s*$([regex]::Escape($Label)): ([\d.]+)\s*$") {
            return [double]$Matches[1]
        }
    }
    throw "The performance example printed no '$Label'"
}

# The extension comes from the php.ini build-project.ps1 writes. -d replaces
# the data file that php.ini names, so the engine PHP builds when it starts,
# which the example measures, is built from the file chosen above.
$sep = [IO.Path]::PathSeparator
$scanDir = $env:PHP_INI_SCAN_DIR
$env:PHP_INI_SCAN_DIR = "$sep$PWD/$RepoName"
. "$PSScriptRoot/../../ci/php-messages.ps1"
$messages = Add-PhpMessageLog
$perfSummary = New-Item -ItemType directory -Path $RepoName/test-results/performance-summary -Force

Push-Location $RepoName
try {
    Write-Output "Running the performance example on $dataFile"
    $output = @(php -d "FiftyOneDegreesIpIntelligenceEngine.data_file=$dataFile" examples/onpremise/performance-console.php)
    $output | ForEach-Object { Write-Output $_ }
    if ($LASTEXITCODE -ne 0) {
        throw "The performance example failed with code $LASTEXITCODE"
    }
    if (-not ($output | Where-Object { $_.Trim() -eq "Data file: $dataFile" })) {
        throw "The performance example did not measure $dataFile"
    }

    # The engine looks up IP addresses, so the figures are named for lookups,
    # as in the Go, Rust and C graphs. Device detection writes a summary of
    # the same name, and ci/packages.ps1 adds these figures to it.
    @{
        HigherIsBetter = @{
            LookupsPerSecond = Get-Figure $output 'Detections per second'
        };
        LowerIsBetter = @{
            AvgMillisecsPerLookup = Get-Figure $output 'Avg ms per detection'
        }
    } | ConvertTo-Json | Out-File $perfSummary/results_$Name.json
} finally {
    Pop-Location
    Assert-NoPhpMessage $messages
    $env:PHP_INI_SCAN_DIR = $scanDir
}
