param (
    [Parameter(Mandatory=$true)]
    [string]$RepoName
)

# The key that carries every property, which the shared workflow exports under
# its own name before this runs.
$TestResourceKey = $env:_51DEGREES_RESOURCE_KEY_BESPOKE

if (!$TestResourceKey) {
    Write-Output "::warning file=$($MyInvocation.ScriptName),line=$($MyInvocation.ScriptLineNumber),title=No Resource Key::No resource key was provided, so integration tests will not run."
    return
}

$env:_51DEGREES_RESOURCE_KEY = $TestResourceKey

./php/run-integration-tests.ps1 -RepoName $RepoName

exit $LASTEXITCODE
