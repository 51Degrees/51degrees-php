param (
    [Parameter(Mandatory)][string]$RepoName,
    [Parameter(Mandatory)][string]$Version
)
$ErrorActionPreference = "Stop"

# common-ci's publish runs this in place of its own check, with the same exit
# codes: 0 when there is something to release and 1 when there is not. No
# package is built from the workflows or the CI scripts, so a release that
# would carry only changes to them, being anything under .github or under a
# ci folder, or to documentation, would publish the same package again and is
# not an update. Every other case is left to common-ci's check, which runs
# from the root of common-ci, as this does.
. ./steps/documentation-pattern.ps1
. ./steps/version-tags.ps1

$lastTag = @(Get-VersionTags $RepoName -AnyPrefix -Merged)[-1].Tag
if ($lastTag) {
    $changed = @(git -C $RepoName diff --name-only $lastTag HEAD)
    $packageFiles = @($changed | Where-Object {
        $_ -notmatch $DocumentationPattern -and
        $_ -notmatch '^\.github/' -and
        $_ -notmatch '(^|/)ci/'
    })
    if ($changed.Count -gt 0 -and $packageFiles.Count -eq 0) {
        Write-Output "Only documentation, .github and ci files changed since $lastTag, no update needed"
        exit 1
    }
}

& ./steps/package-update-required.ps1 -RepoName $RepoName -Version $Version
exit $LASTEXITCODE
