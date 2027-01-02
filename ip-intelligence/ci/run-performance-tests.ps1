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
# assets folder when the data license is set. Published benchmarks use only
# this file, so a run without it fails and never falls back to another file.
$dataFile = Join-Path $PWD $RepoName 'assets' '51Degrees-EnterpriseIpiV41.ipi'
if (-not (Test-Path -LiteralPath $dataFile)) {
    throw "The Enterprise data file is not at $dataFile, so the performance example cannot run"
}

# The 20,000 IP addresses of the data repository's evidence, which
# fetch-assets.ps1 fetches into the assets of the common-ci folder this runs
# from, so the figures are for a mix of addresses, as Python and Node
# measure, and not for the few the example holds.
$evidenceFile = Join-Path $PWD 'assets' 'ip-intelligence-evidence.yml'
if (-not (Test-Path -LiteralPath $evidenceFile -PathType Leaf)) {
    throw "The evidence is not at $evidenceFile, so the performance example cannot run"
}
# The example says how many addresses it read, which must be every client IP
# in the file, so a change to the file's form that it reads only part of
# fails here rather than measuring a few addresses.
$addresses = @(Select-String -LiteralPath $evidenceFile -Pattern '^[a-z]+\.client-ip:').Count
if ($addresses -eq 0) {
    throw "$evidenceFile holds no client IP, so the performance example cannot run"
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
    Write-Output "Running the performance example on $dataFile with $evidenceFile"
    $output = @(php -d "FiftyOneDegreesIpIntelligenceEngine.data_file=$dataFile" examples/onpremise/performance-console.php $dataFile 10 $evidenceFile)
    $output | ForEach-Object { Write-Output $_ }
    if ($LASTEXITCODE -ne 0) {
        throw "The performance example failed with code $LASTEXITCODE"
    }
    # The example reads the tier, date and path from the engine's loaded data
    # file, so this holds whatever the file is called. The engine names the
    # tier of the Enterprise file IPIV4Enterprise.
    $loaded = "^Using a 'IPIV4Enterprise' data file created '[^']*' from location '$([regex]::Escape($dataFile))'$"
    if (-not ($output | Where-Object { $_.Trim() -match $loaded })) {
        throw "The performance example did not measure the Enterprise data file $dataFile"
    }
    if (-not ($output | Where-Object { $_.Trim() -eq "Evidence: $evidenceFile" })) {
        throw "The performance example did not look up the addresses in $evidenceFile"
    }
    if (-not ($output | Where-Object { $_.Trim() -like "IP addresses: $addresses,*" })) {
        throw "The performance example did not read the $addresses addresses in $evidenceFile"
    }

    # Each lookup goes through a Pipeline with a FlowData of its own, as in
    # Rust, so the figures have the names Rust gives them. Device detection
    # writes a summary of the same name, and ci/packages.ps1 adds these
    # figures to it.
    @{
        HigherIsBetter = @{
            IpIntelligence_LookupsPerSecond = Get-Figure $output 'Detections per second'
        };
        LowerIsBetter = @{
            IpIntelligence_AvgMillisecsPerLookup = Get-Figure $output 'Avg ms per detection'
        }
    } | ConvertTo-Json | Out-File $perfSummary/results_$Name.json
} finally {
    Pop-Location
    Assert-NoPhpMessage $messages
    $env:PHP_INI_SCAN_DIR = $scanDir
}
