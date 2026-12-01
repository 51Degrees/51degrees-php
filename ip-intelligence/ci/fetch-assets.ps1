# common-ci's step downloads the Enterprise data file from the Distributor
# with the license key in _51DEGREES_LICENSE_KEY, which it exports before
# this runs.
$ErrorActionPreference = 'Stop'

# PreBuild is a job from the nightly-publish-main workflow
if ($env:GITHUB_JOB -eq "PreBuild") {
    Write-Host "Skipping assets fetching"
    exit 0
}

$assets = @('51Degrees-LiteIpiV41.ipi', '51Degrees-EnterpriseIpiV41.ipi')

./steps/fetch-assets.ps1 -Assets $assets

# The tests look for the data file under the repository, but the shared step
# fetches into ./assets at the workspace root. Link rather than copy - the
# Enterprise file is several GB.
$repoAssets = New-Item -ItemType Directory -Force -Path "$PSScriptRoot/../assets"
foreach ($asset in $assets) {
    $fetched = Join-Path $PWD "assets/$asset"
    if (Test-Path $fetched) {
        New-Item -ItemType SymbolicLink -Force -Target $fetched -Path (Join-Path $repoAssets $asset) | Out-Null
        Write-Host "Linked '$asset' into $repoAssets"
    } else {
        Write-Warning "Asset '$asset' was not fetched into $fetched"
    }
}
