param (
    [Parameter(Mandatory=$true)]
    [string]$RepoName,
    [Parameter(Mandatory=$true)]
    [string]$OrgName,
    [bool]$DryRun = $false,
    # The branch the update goes into. Without it, the update-packages/ branch
    # that is checked out says so.
    [string]$Branch
)
$ErrorActionPreference = 'Stop'

. "$PSScriptRoot/packages.ps1"

# The packages that have their own update-packages.ps1 are
# pipeline/core, which refreshes javascript-templates,
# pipeline/derivedproperty, which refreshes the derived-properties scripts,
# and ip-intelligence, which has nothing to update.
Invoke-PackageScript -RepoName $RepoName -Script update-packages -Parameters @{ OrgName = $OrgName; DryRun = $DryRun; Branch = $Branch }
