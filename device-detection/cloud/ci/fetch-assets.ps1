# common-ci's step downloads 51Degrees.csv from the Distributor with the
# license key in _51DEGREES_LICENSE_KEY, which it exports before this runs.

if ($env:GITHUB_JOB -eq "PreBuild") {
    Write-Host "Skipping assets fetching"
    exit 0
}

./steps/fetch-assets.ps1 -Assets "51Degrees.csv"
New-Item -ItemType SymbolicLink -Force -Target "$PWD/assets/51Degrees.csv" -Path "$PSScriptRoot/../tests/51Degrees.csv"
