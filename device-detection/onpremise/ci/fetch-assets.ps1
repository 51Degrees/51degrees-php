# common-ci's step downloads the TAC data file from the Distributor with the
# license key in _51DEGREES_LICENSE_KEY, which it exports before this runs.
$ErrorActionPreference = 'Stop'

# PreBuild is a job from the nightly-publish-main workflow
if ($env:GITHUB_JOB -eq "PreBuild") {
    Write-Host "Skipping assets fetching"
    exit 0
}

$assets = "TAC-HashV41.hash", "51Degrees-LiteV4.1.hash"
./steps/fetch-assets.ps1 -Assets $assets

# The shared step does not fetch the user agents file, which the performance
# and fork safety tests read, so it comes from the data repository's own
# script into the assets folder.
$userAgents = "20000 User Agents.csv"
if (-not (Test-Path "assets/$userAgents")) {
    $clone = Join-Path ([IO.Path]::GetTempPath()) "data-$PID"
    git clone --quiet --depth 1 https://github.com/51Degrees/data.git $clone
    if ($LASTEXITCODE -ne 0) { throw "Could not clone the data repository" }
    try {
        & "$clone/get-data-files.ps1" $userAgents
        Copy-Item "$clone/device-detection/$userAgents" "assets/$userAgents"
    } finally {
        Remove-Item -Recurse -Force -LiteralPath $clone
    }
}

# The tests that run the examples with the free Lite data file look for it in
# the data repository, where a fresh clone downloads it, so the asset is
# linked there rather than downloaded again.
New-Item -ItemType SymbolicLink -Force -Target "$PWD/assets/51Degrees-LiteV4.1.hash" -Path "$PSScriptRoot/../../../cxx/data/device-detection/51Degrees-LiteV4.1.hash" | Out-Null
