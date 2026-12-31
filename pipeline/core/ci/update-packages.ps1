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

# The templates come from the javascript-templates submodule at the
# repository root. The package keeps a committed copy because Packagist serves
# GitHub's archive of a tag, which leaves a submodule empty. The submodule
# moves first, to the head of the javascript-templates branch the update goes
# into, so the copy and the commit it came from change in the same pull
# request.
$root = Join-Path $RepoName '../..'
$source = Join-Path $root 'javascript-templates'

. (Join-Path $root 'ci' 'submodules.ps1')
$Branch = Get-UpdateBranch -Root $root -Branch $Branch
Update-Submodule -Root $root -Path 'javascript-templates' -Branch $Branch

Write-Host "Copying the templates into the package directory..."
Copy-Item -Path (Join-Path $source '*.mustache') -Destination "$RepoName/javascript-templates" -Force
