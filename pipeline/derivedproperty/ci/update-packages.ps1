param (
    [Parameter(Mandatory)][string]$RepoName,
    [Parameter(Mandatory)][string]$OrgName,
    [bool]$DryRun = $false,
    # The branch the update goes into. Without it, the update-packages/ branch
    # that is checked out says so.
    [string]$Branch
)
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true

# The scripts come from the scripts folder of the derived-properties
# submodule at the repository root. The package keeps a committed copy
# because Packagist serves GitHub's archive of a tag, which leaves a
# submodule empty. The submodule moves first, to the head of the
# derived-properties branch the update goes into, so the copy and the commit
# it came from change in the same pull request. tests/BuiltInScriptsTests.php
# fails when the two differ.
$root = Join-Path $RepoName '../..'
$source = Join-Path $root 'derived-properties' 'scripts'
$copy = Join-Path $RepoName 'scripts'

. (Join-Path $root 'ci' 'submodules.ps1')
$Branch = Get-UpdateBranch -Root $root -Branch $Branch
Update-Submodule -Root $root -Path 'derived-properties' -Branch $Branch

Write-Host "Copying the scripts into the package directory..."
$extensions = @('.yaml', '.yml', '.json')
Get-ChildItem -Path $copy -File |
    Where-Object { $extensions -contains $_.Extension.ToLowerInvariant() } |
    Remove-Item
Get-ChildItem -Path $source -File |
    Where-Object { $extensions -contains $_.Extension.ToLowerInvariant() } |
    Copy-Item -Destination $copy

# The compiled scripts are written from the copy, so that building the
# element reads no YAML for a built in script. tests/BuiltInScriptsTests.php
# fails when a compiled script is not the script file beside it. The
# generator needs an autoloader, so a package install is made when there is
# none and removed afterwards, as a package vendor folder stops the root
# build.
Write-Host "Compiling the built in scripts..."
Push-Location $RepoName
$installed = $false
try {
    if (-not (Test-Path 'vendor/autoload.php') -and
        -not (Test-Path '../../vendor/autoload.php')) {
        composer install --no-dev --no-interaction --no-progress
        $installed = $true
    }
    . "$PSScriptRoot/../../../ci/php-messages.ps1"
    $messages = Add-PhpMessageLog
    try {
        php ci/compile-built-in-scripts.php
    } finally {
        Assert-NoPhpMessage $messages
    }
} finally {
    if ($installed) {
        Remove-Item -Recurse -Force 'vendor', 'composer.lock' -ErrorAction SilentlyContinue
    }
    Pop-Location
}
