$ErrorActionPreference = 'Stop'

# PreBuild is a job from the nightly-publish-main workflow
if ($env:GITHUB_JOB -eq "PreBuild") {
    Write-Host "Skipping assets fetching"
    exit 0
}

# The Enterprise data file comes from the Distributor, as IPIV41
# IPIV4Enterprise, with the data license key, which common-ci puts into the
# environment as _51DEGREES_LICENSE_KEY before this runs. Without it, as in a
# build with no secrets, only the free files are fetched.
$assets = @('51Degrees-LiteIpiV41.ipi')
if ($env:_51DEGREES_LICENSE_KEY) {
    $assets += '51Degrees-EnterpriseIpiV41.ipi'
} else {
    Write-Output "::warning file=$($MyInvocation.ScriptName),line=$($MyInvocation.ScriptLineNumber),title=No Data License::_51DEGREES_LICENSE_KEY is not set, so the Enterprise data file was not fetched."
}

# Every free file the examples look for, by its asset name, with the name the
# data repository gives it (LITE_DATA_FILE_NAME and ASN_DATA_FILE_NAME in
# examples/classes/ExampleConstants.php).
$freeFiles = [ordered]@{
    '51Degrees-LiteIpiV41.ipi' = '51Degrees-LiteV41.ipi'
    '51Degrees-IPIV4AsnIpiV41.ipi' = '51Degrees-IPIV4AsnIpiV41.ipi'
}

# The performance step looks up the IP addresses in the data repository's
# evidence, as the Python benchmark does, and reads it where the shared step
# leaves it.
$evidence = 'ip-intelligence-evidence.yml'
$fetch = @($assets) + @($freeFiles.Keys | Where-Object { $_ -notin $assets }) +
    @($evidence)
./steps/fetch-assets.ps1 -Assets $fetch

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

# The examples and tests read their data file from _51DEGREES_IPI_PATH, so it
# names the Lite data file linked here, which php.ini names. The build and
# test scripts run after this one in the same PowerShell process, so they
# inherit it.
$dataFile = Join-Path $repoAssets.FullName '51Degrees-LiteIpiV41.ipi'
if (Test-Path -LiteralPath $dataFile) {
    $env:_51DEGREES_IPI_PATH = $dataFile
    Write-Host "_51DEGREES_IPI_PATH names $dataFile"
} else {
    Write-Warning "The Lite data file is not in $repoAssets, so _51DEGREES_IPI_PATH is not set"
}

# With nothing set, the examples look for the free files in the data
# repository, where a fresh clone downloads them, so the cached copies are
# linked there under the data repository's names rather than downloaded from
# the distributor in every job. tests/DownloadDataFileTests.php still downloads
# one from nothing. A package checked out on its own has no data repository
# beside it, so nothing is linked there.
$data = "$PSScriptRoot/../../cxx/data/ip-intelligence"
if (Test-Path $data) {
    foreach ($asset in $freeFiles.Keys) {
        $fetched = Join-Path $PWD "assets/$asset"
        if (Test-Path $fetched) {
            New-Item -ItemType SymbolicLink -Force -Target $fetched -Path (Join-Path $data $freeFiles[$asset]) | Out-Null
            Write-Host "Linked '$asset' into $data as '$($freeFiles[$asset])'"
        } else {
            Write-Warning "Asset '$asset' was not fetched into $fetched"
        }
    }
} else {
    Write-Host "There is no data repository at $data, so the free files are not linked there"
}
