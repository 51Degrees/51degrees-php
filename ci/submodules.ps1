# Shared by the update-packages.ps1 scripts of the packages that commit a copy
# of a submodule's files, which dot-source it.

# Moves the submodule at Path in the repository at Root to the head of the
# submodule's branch with the same name as the branch the update goes into, so
# an update into rc takes the submodule's rc. common-ci runs the update on a
# branch named update-packages/ and then that name. A submodule with no such
# branch moves to the head of its default branch. A submodule never moves to a
# commit that its own commit already holds, because that is an older version.
function Update-Submodule {
    param (
        [Parameter(Mandatory)][string]$Root,
        [Parameter(Mandatory)][string]$Path
    )
    $target = (git -C $Root branch --show-current) -replace '^update-packages/', ''
    git -C $Root submodule update --init -- $Path
    $submodule = Join-Path $Root $Path

    $ref = 'HEAD'
    if ($target -and (git -C $submodule ls-remote --heads origin "refs/heads/$target")) {
        $ref = "refs/heads/$target"
    }
    # The clone can hold one commit of the submodule, and which of two commits
    # is the older can only be read from the whole history.
    if ((git -C $submodule rev-parse --is-shallow-repository) -eq 'true') {
        git -C $submodule fetch --quiet --unshallow origin
    }
    git -C $submodule fetch --quiet origin $ref
    $current = git -C $submodule rev-parse HEAD
    $head = git -C $submodule rev-parse FETCH_HEAD
    if ($head -eq $current) {
        Write-Host "$Path is at the head of $ref, $head"
        return
    }

    $PSNativeCommandUseErrorActionPreference = $false
    git -C $submodule merge-base --is-ancestor $head $current
    $older = $LASTEXITCODE -eq 0
    $PSNativeCommandUseErrorActionPreference = $true
    $global:LASTEXITCODE = 0
    if ($older) {
        Write-Host "$Path stays at $current, because the head of $ref, $head, is older"
    } else {
        git -C $submodule checkout --quiet $head
        Write-Host "$Path moves from $current to the head of $ref, $head"
    }
}
