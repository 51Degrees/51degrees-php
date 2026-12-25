param (
    [Parameter(Mandatory=$true)]
    [string]$RepoName
)

Push-Location $RepoName/on-premise
try {
    # PHP names each object after the path of its source, so the C sources
    # must sit under on-premise rather than be listed as ../../../cxx. They are
    # copied, not linked: a link would put this extension's objects in the
    # shared cxx folder, where the other extension, which builds common with
    # different defines, would pick them up.
    Remove-Item -Recurse -Force cxx -ErrorAction SilentlyContinue
    New-Item -ItemType Directory -Force -Path cxx | Out-Null
    Copy-Item -Recurse -Path "$PSScriptRoot/../../../cxx/src" -Destination cxx/src -ErrorAction Stop

    # Without MACOSX_DEPLOYMENT_TARGET, the libtool.m4 that phpize copies
    # links the extension with "-undefined suppress", and the macOS linker
    # warns that it is deprecated. With the target set to this Mac's
    # version, libtool links with "-undefined dynamic_lookup" instead.
    if ($IsMacOS -and -not $env:MACOSX_DEPLOYMENT_TARGET) {
        $env:MACOSX_DEPLOYMENT_TARGET = ((sw_vers -productVersion).Split('.') | Select-Object -First 2) -join '.'
    }

    # Compiler warnings are errors in every build 51Degrees runs. config.m4
    # reads this when configure runs. A value the caller sets is kept.
    if (-not $env:_51DEGREES_WARNINGS_AS_ERRORS) {
        $env:_51DEGREES_WARNINGS_AS_ERRORS = 'true'
    }

    phpize || $(throw "phpize failed")
    ./configure || $(throw "configure failed")
    make "-j$([Environment]::ProcessorCount)" || $(throw "make failed")
} finally {
    Pop-Location
}

@"
extension = "$PWD/$RepoName/on-premise/modules/FiftyOneDegreesHashEngine.so"
FiftyOneDegreesHashEngine.data_file = "$PWD/assets/TAC-HashV41.hash"
FiftyOneDegreesHashEngine.allow_unmatched = false
"@ | Out-File $RepoName/php.ini

# The pipeline packages come from this checkout rather than Packagist, so the
# tests run with the pipeline code they are released with. A copy of
# composer.json gets the path repositories, and the published one is left as
# it is. The tests also run the agent signature element after this engine,
# and that package is only in this checkout, so the copy alone requires it.
$composer = Get-Content -Raw $RepoName/composer.json | ConvertFrom-Json -AsHashtable
$composer['require-dev']['51degrees/fiftyone.pipeline.agentsignature'] = '4.*'
$composer['repositories'] = @(foreach ($name in 'core', 'engines', 'agentsignature') {
    @{ type = 'path'; url = "../../pipeline/$name"; options = @{ symlink = $true;
        versions = @{ "51degrees/fiftyone.pipeline.$name" = '4.x-dev' } } }
})
$composer['minimum-stability'] = 'dev'
$composer['prefer-stable'] = $true
$composer | ConvertTo-Json -Depth 20 | Set-Content $RepoName/composer.ci.json
$env:COMPOSER = "composer.ci.json"

./php/build-project.ps1 -RepoName $RepoName

exit $LASTEXITCODE
