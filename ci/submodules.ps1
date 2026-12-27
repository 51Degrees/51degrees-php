# Shared by the update-packages.ps1 scripts that copy files from a submodule,
# which dot-source it.

# Gives the name of the branch an update goes into. That is Branch where the
# caller names one. Otherwise it is read from the branch the repository at Root
# has checked out, which common-ci names update-packages/ and then the branch
# the update goes into. No other branch says where the update goes, and neither
# does a detached HEAD, so then the caller has to name it.
function Get-UpdateBranch {
    param (
        [Parameter(Mandatory)][string]$Root,
        [string]$Branch
    )
    $ErrorActionPreference = 'Stop'
    $PSNativeCommandUseErrorActionPreference = $true

    if ($Branch) { return $Branch }
    $current = git -C $Root branch --show-current
    if ($current -match '^update-packages/(.+)$') { return $Matches[1] }
    $found = $current ? "The branch checked out is $current" : 'No branch is checked out'
    throw "$found, which doesn't say which branch the update goes into. Name it with -Branch, for example -Branch rc."
}

# Says whether the repository at Path has Older in the history of Newer. Git
# answers yes with 0 and no with 1. Any other code means it could not tell,
# which stops the update.
function Test-Ancestor {
    param (
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Older,
        [Parameter(Mandatory)][string]$Newer
    )
    # Set for this function only, so the caller's value stays as it is.
    $PSNativeCommandUseErrorActionPreference = $false
    git -C $Path merge-base --is-ancestor $Older $Newer
    $code = $LASTEXITCODE
    $global:LASTEXITCODE = 0
    if ($code -gt 1) {
        throw "Git could not tell whether $Newer holds $Older in $Path, and ended with code $code."
    }
    return $code -eq 0
}

# Moves the submodule at Path in the repository at Root to the head of the
# submodule's branch named Branch, so an update into rc takes the submodule's
# rc. A submodule with no such branch moves to the head of its default branch.
# A submodule only moves forward, to a head that holds the commit it is at.
function Update-Submodule {
    param (
        [Parameter(Mandatory)][string]$Root,
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Branch
    )
    $ErrorActionPreference = 'Stop'
    $PSNativeCommandUseErrorActionPreference = $true

    git -C $Root submodule update --init -- $Path
    $submodule = Join-Path $Root $Path
    $current = git -C $submodule rev-parse HEAD

    $ref = 'HEAD'
    $name = 'its default branch'
    if (git -C $submodule ls-remote --heads origin "refs/heads/$Branch") {
        $ref = "refs/heads/$Branch"
        $name = "its $Branch branch"
    }
    # common-ci's clone holds one commit of each submodule. Which of two
    # commits holds the other can only be read from the whole history of both.
    if ((git -C $submodule rev-parse --is-shallow-repository) -eq 'true') {
        git -C $submodule fetch --quiet --unshallow origin $ref
        if ((git -C $submodule rev-parse --is-shallow-repository) -eq 'true') {
            throw "The whole history of $Path could not be fetched, so there is no telling whether $name is ahead of $current."
        }
    }
    git -C $submodule fetch --quiet origin $ref
    $head = git -C $submodule rev-parse FETCH_HEAD

    if ($head -eq $current) {
        Write-Host "$Path is at the head of $name, $head"
    } elseif (Test-Ancestor $submodule $current $head) {
        git -C $submodule checkout --quiet $head
        Write-Host "$Path moves forward from $current to the head of $name, $head"
    } elseif (Test-Ancestor $submodule $head $current) {
        Write-Host "$Path stays at $current, because the head of $name, $head, is older"
    } else {
        $warning = $env:CI -eq 'true' ? '::warning::' : ''
        $usually = $ref -eq 'HEAD' -or $Branch -eq 'main' ? '' : ', which is usually main,'
        Write-Host ("$warning$Path stays at $current, because the head of $name, $head, " +
            "does not hold that commit. In the submodule's repository, merge the branch " +
            "that holds that commit$usually into $name. The next update " +
            'then moves the submodule.')
    }
}
