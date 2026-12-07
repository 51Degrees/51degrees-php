# Tests the examples against the packages published on Packagist, with
# nothing from this checkout's package code.
#
# For each 51Degrees package Packagist lists, the script asks Packagist for
# its latest release, then takes the examples and tests of that release from
# its tag here, <package>/<version>, so the examples match the code that was
# published. Each package gets a new Composer project in its own folder,
# holding only those examples and tests, whose composer.json requires the
# released version of the package, and of every 51Degrees package it
# requires, from Packagist. The 51Degrees packages the release requires for
# development are required as well, at their latest release, because its
# tests use them, as ip-intelligence's mixed example uses device detection.
# There is no path repository and no src folder, so every 51Degrees class
# the tests load comes from the published archive, which the script checks
# in composer.lock before the tests run.
#
# The tests run are the files the package's own phpunit.xml lists whose
# names have Example in them, run with the package's own settings and with
# every warning, notice, deprecation, risky, incomplete or skipped test
# failing the run. No native extension is built here, so for a package that
# packages.json marks Native, the tests in the PHPUnit group native, which
# need its extension, are left out, neither run nor counted as skipped. A
# package whose release has no example test is named in the summary. The
# job fails when no test ran at all.
#
# The cloud examples' tests read the resource key from the environment. The
# workflow sets _51DEGREES_RESOURCE_KEY_BESPOKE, which the tests of later
# releases read, and the script gives the same key as _51DEGREES_RESOURCE_KEY,
# the name the tests of the releases so far read, as a test of an example
# does.

[CmdletBinding()]
param(
    # The folder the new Composer projects are made in. It must not exist.
    [Parameter(Mandatory = $true)]
    [string]$WorkFolder,

    # The PHPUnit version the projects install, the one the build matrix
    # runs.
    [string]$PhpUnitVersion = '9.6.34'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# Stops the script when the native command just run failed.
function Assert-Success([string]$What) {
    if ($LASTEXITCODE -ne 0) {
        throw "$What failed with exit code $LASTEXITCODE."
    }
}

if (-not $env:_51DEGREES_RESOURCE_KEY -and $env:_51DEGREES_RESOURCE_KEY_BESPOKE) {
    $env:_51DEGREES_RESOURCE_KEY = $env:_51DEGREES_RESOURCE_KEY_BESPOKE
}

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$vendor = '51degrees'

if (Test-Path $WorkFolder) {
    throw "$WorkFolder already exists. Give a folder that does not, so no earlier install is reused."
}
New-Item -ItemType Directory -Path $WorkFolder | Out-Null
$WorkFolder = (Resolve-Path $WorkFolder).Path

# The latest stable release of a package on Packagist, with what it requires.
function Get-PublishedRelease([string]$Name) {
    $uri = "https://repo.packagist.org/p2/$vendor/$Name.json"
    $answer = Invoke-RestMethod -Uri $uri
    $versions = @($answer.packages."$vendor/$Name" |
        Where-Object { $_.version -match '^\d+\.\d+\.\d+$' })
    if ($versions.Count -eq 0) {
        throw "Packagist lists no stable release of $vendor/$Name ($uri)."
    }
    $latest = $versions | Sort-Object { [version]$_.version } | Select-Object -Last 1
    $requires = @()
    $php = ''
    if ($latest.PSObject.Properties['require']) {
        if ($latest.require.PSObject.Properties['php']) { $php = $latest.require.php }
        $requires = @($latest.require.PSObject.Properties.Name |
            Where-Object { $_.StartsWith("$vendor/") } |
            ForEach-Object { $_.Substring($vendor.Length + 1) })
    }
    [pscustomobject]@{
        Name     = $Name
        Version  = $latest.version
        Dist     = $latest.dist.url
        Requires = $requires
        Php      = $php
    }
}

# Every 51Degrees package Packagist has, and the folder each comes from here.
$packages = Get-Content -Raw (Join-Path $repoRoot 'ci/packages.json') | ConvertFrom-Json
$listed = (Invoke-RestMethod -Uri "https://packagist.org/packages/list.json?vendor=$vendor").packageNames
if (-not $listed) {
    throw "Packagist lists no package for the vendor $vendor."
}
$releases = @{}
foreach ($fullName in $listed) {
    $name = $fullName.Substring($vendor.Length + 1)
    $releases[$name] = Get-PublishedRelease $name
    Write-Host "Packagist: $fullName $($releases[$name].Version)"
}

# The package and every 51Degrees package it requires, at the latest
# release of each.
function Get-RequiredReleases([string]$Name) {
    $found = [ordered]@{}
    $queue = [Collections.Generic.Queue[string]]::new()
    $queue.Enqueue($Name)
    while ($queue.Count -gt 0) {
        $next = $queue.Dequeue()
        if ($found.Contains($next)) { continue }
        if (-not $releases.ContainsKey($next)) {
            throw "$vendor/$Name requires $vendor/$next, which Packagist does not list."
        }
        $found[$next] = $releases[$next]
        foreach ($required in $releases[$next].Requires) { $queue.Enqueue($required) }
    }
    @($found.Values)
}

# The test files a phpunit.xml lists whose names have Example in them.
function Get-ExampleTestFiles([xml]$Config) {
    @($Config.SelectNodes('//testsuite/file') |
        ForEach-Object { $_.InnerText.Trim() } |
        Where-Object { [IO.Path]::GetFileName($_) -match 'Example' } |
        Sort-Object -Unique)
}

# The line PHP prints for a warning, notice, deprecation or fatal error, after
# the time the built-in web server puts before it.
$phpMessage = '^(\[[^]]*\] )?(PHP )?(Warning|Notice|Deprecated|Strict Standards|' +
    'Fatal error|Parse error|Recoverable fatal error):'

$phpVersion = (php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')
Assert-Success 'Reading the PHP version'
$results = @()
$withoutTests = @()
$notOnThisPhp = @()
foreach ($name in ($releases.Keys | Sort-Object)) {
    $release = $releases[$name]
    $package = $packages | Where-Object { $_.Name -eq $name }
    if (-not $package) {
        throw "Packagist lists $vendor/$name, which ci/packages.json does not, so its examples cannot be found."
    }
    $path = $package.Path
    $tag = "$name/$($release.Version)"
    git -C $repoRoot rev-parse --verify --quiet "refs/tags/$tag^{commit}" | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "Packagist's latest $vendor/$name is $($release.Version), and this repository has no tag $tag to take its examples from."
    }

    [xml]$config = git -C $repoRoot show "${tag}:$path/phpunit.xml" | Out-String
    Assert-Success "Reading $path/phpunit.xml at $tag"
    $files = @(Get-ExampleTestFiles $config)
    if ($files.Count -eq 0) {
        Write-Host "::notice title=No example test::$vendor/$name $($release.Version) has no example test in its phpunit.xml."
        $withoutTests += "$vendor/$name $($release.Version)"
        continue
    }

    # A release that needs a newer PHP than this one is left to the newer
    # PHP in the matrix, and named in the summary.
    if ($release.Php -match '^>=\s*(\d+\.\d+)$' -and [version]$phpVersion -lt [version]$Matches[1]) {
        Write-Host "::notice title=Needs a newer PHP::$vendor/$name $($release.Version) requires PHP $($release.Php), so it is not tested on PHP $phpVersion."
        $notOnThisPhp += "$vendor/$name $($release.Version) (PHP $($release.Php))"
        continue
    }

    Write-Host "::group::$vendor/$name $($release.Version), examples from $tag"
    $project = Join-Path $WorkFolder $name
    New-Item -ItemType Directory -Path $project | Out-Null

    # Only the examples and the tests of the release, never its src folder.
    # Each is archived from its own subtree. A package may mark examples and
    # tests export-ignore so they stay out of the archive Composer installs,
    # as device detection does, and git archive drops an export-ignore path.
    # Archiving the subtree reads the attributes of that subtree, not the
    # package root, so the examples and tests come through for the check,
    # which takes them from the tag rather than from the published archive.
    foreach ($part in 'examples', 'tests') {
        git -C $repoRoot cat-file -e "${tag}:$path/$part" 2>$null
        if ($LASTEXITCODE -ne 0) { continue }
        $archive = Join-Path $WorkFolder "$name-$part.tar"
        git -C $repoRoot archive --format=tar --output=$archive "${tag}:$path/$part"
        Assert-Success "Taking the $part from $tag"
        $into = Join-Path $project $part
        New-Item -ItemType Directory -Path $into | Out-Null
        tar -xf $archive -C $into
        Assert-Success "Unpacking the $part of $tag"
        Remove-Item $archive
    }

    # A composer.json with the released versions and no repositories, so
    # Composer takes every 51Degrees package from Packagist, those the
    # release requires for development included. autoload-dev is the
    # package's own, which maps the tests' and examples' classes.
    $own = git -C $repoRoot show "${tag}:$path/composer.json" | Out-String
    Assert-Success "Reading $path/composer.json at $tag"
    $own = $own | ConvertFrom-Json
    $names = @($name)
    if ($own.PSObject.Properties['require-dev']) {
        $names += @($own.'require-dev'.PSObject.Properties |
            ForEach-Object { $_.Name } |
            Where-Object { $_.StartsWith("$vendor/") } |
            ForEach-Object { $_.Substring($vendor.Length + 1) })
    }
    $byName = [ordered]@{}
    foreach ($n in $names) {
        foreach ($r in (Get-RequiredReleases $n)) { $byName[$r.Name] = $r }
    }
    $required = @($byName.Values)
    $require = [ordered]@{}
    foreach ($r in $required) { $require["$vendor/$($r.Name)"] = $r.Version }
    $composer = [ordered]@{
        name        = "$vendor/published-examples"
        description = "The examples of $vendor/$name $($release.Version) against the published packages."
        type        = 'project'
        license     = 'EUPL-1.2'
        require     = $require
        'require-dev' = [ordered]@{ 'phpunit/phpunit' = $PhpUnitVersion }
        config      = [ordered]@{ 'allow-plugins' = $false }
    }
    if ($own.PSObject.Properties['autoload-dev']) {
        $composer['autoload-dev'] = $own.'autoload-dev'
    }
    $composer | ConvertTo-Json -Depth 10 |
        Set-Content -Path (Join-Path $project 'composer.json') -Encoding utf8NoBOM

    composer install --working-dir=$project --no-interaction --no-progress --prefer-dist
    Assert-Success "composer install for $vendor/$name"

    # Every 51Degrees package installed is the released version, from the
    # archive Packagist serves.
    $lock = Get-Content -Raw (Join-Path $project 'composer.lock') | ConvertFrom-Json
    $installed = @($lock.packages + $lock.'packages-dev' |
        Where-Object { $_.name.StartsWith("$vendor/") })
    foreach ($r in $required) {
        $entry = $installed | Where-Object { $_.name -eq "$vendor/$($r.Name)" }
        if (-not $entry) {
            throw "$vendor/$($r.Name) is not in composer.lock."
        }
        if ($entry.version -ne $r.Version -or $entry.dist.url -ne $r.Dist) {
            throw ("composer.lock has $($entry.name) $($entry.version) from " +
                "$($entry.dist.url), not $($r.Version) from $($r.Dist).")
        }
    }
    $extra = @($installed | Where-Object { $_.name -notin $require.Keys })
    if ($extra) {
        throw "composer.lock has 51Degrees packages nobody asked for: $($extra.name -join ', ')."
    }
    $installed | ForEach-Object { Write-Host "Installed $($_.name) $($_.version) from $($_.dist.url)" }

    # The package's own settings, with every PHP message, risky, incomplete
    # or skipped test failing the run, and one suite of its example tests,
    # without the group native for a package marked Native.
    $root = $config.DocumentElement
    foreach ($attribute in 'convertErrorsToExceptions', 'convertNoticesToExceptions',
        'convertWarningsToExceptions', 'convertDeprecationsToExceptions',
        'failOnWarning', 'failOnRisky', 'failOnIncomplete', 'failOnSkipped',
        'failOnEmptyTestSuite') {
        $root.SetAttribute($attribute, 'true')
    }
    $php = $config.SelectSingleNode('/phpunit/php')
    if (-not $php) {
        $php = $config.CreateElement('php')
        $root.PrependChild($php) | Out-Null
    }
    $ini = $config.CreateElement('ini')
    $ini.SetAttribute('name', 'error_reporting')
    $ini.SetAttribute('value', '-1')
    $php.AppendChild($ini) | Out-Null
    foreach ($node in @($root.SelectNodes('testsuites|groups|coverage|filter|logging'))) {
        $root.RemoveChild($node) | Out-Null
    }
    $suites = $config.CreateElement('testsuites')
    $suite = $config.CreateElement('testsuite')
    $suite.SetAttribute('name', 'Examples')
    foreach ($file in $files) {
        $element = $config.CreateElement('file')
        $element.InnerText = $file
        $suite.AppendChild($element) | Out-Null
    }
    $suites.AppendChild($suite) | Out-Null
    $root.AppendChild($suites) | Out-Null
    if ($package.PSObject.Properties['Native'] -and $package.Native) {
        $group = $config.CreateElement('group')
        $group.InnerText = 'native'
        $exclude = $config.CreateElement('exclude')
        $exclude.AppendChild($group) | Out-Null
        $groups = $config.CreateElement('groups')
        $groups.AppendChild($exclude) | Out-Null
        $root.AppendChild($groups) | Out-Null
    }
    $config.Save((Join-Path $project 'phpunit.xml'))

    $report = Join-Path $WorkFolder "$name.xml"
    Push-Location $project
    try {
        # --verbose prints the reason for each skip. The output is kept as
        # well as shown, for the PHP messages PHPUnit does not handle.
        php vendor/bin/phpunit --verbose --log-junit $report 2>&1 |
            Tee-Object -Variable output | Out-Host
        $status = $LASTEXITCODE
    } finally {
        Pop-Location
    }

    # A warning, notice, deprecation or fatal error that PHP printed rather
    # than PHPUnit handled, such as one from a PHP a test starts, or one
    # raised while a test file was compiled, fails the run as well.
    $messages = @($output | ForEach-Object { "$_" } |
        Where-Object { $_ -match $phpMessage })
    if ($messages) {
        Write-Host ("::error title=PHP messages::The examples of $vendor/$name " +
            "$($release.Version) printed $($messages.Count) PHP messages that " +
            'PHPUnit did not handle, which the log above shows.')
        if ($status -eq 0) { $status = 1 }
    }
    Write-Host '::endgroup::'

    $counts = [pscustomobject]@{
        Package  = "$vendor/$name"
        Version  = $release.Version
        Tests    = 0
        Failed   = 0
        Skipped  = 0
        Messages = $messages.Count
        Status   = $status
    }
    if (Test-Path $report) {
        $top = @(([xml](Get-Content -Raw $report)).testsuites.testsuite)[0]
        $counts.Tests = [int]$top.tests
        $counts.Failed = [int]$top.failures + [int]$top.errors + [int]$top.warnings
        $counts.Skipped = [int]$top.skipped
    }
    if ($status -ne 0) {
        Write-Host "::error title=Examples failed::The examples of $vendor/$name $($release.Version) failed against the published packages. The log above names each test."
    }
    $results += $counts
}

$summary = @(
    "## Examples against the published packages on PHP $phpVersion"
    ''
    '| Package | Version | Tests | Passed | Failed | Skipped | PHP messages |'
    '| --- | --- | --- | --- | --- | --- | --- |'
    $results | ForEach-Object {
        "| $($_.Package) | $($_.Version) | $($_.Tests) | " +
        "$($_.Tests - $_.Failed - $_.Skipped) | $($_.Failed) | $($_.Skipped) | " +
        "$($_.Messages) |"
    }
)
if ($withoutTests) {
    $summary += ''
    $summary += "No example test in the release: $($withoutTests -join ', ')."
}
if ($notOnThisPhp) {
    $summary += ''
    $summary += "Not tested on PHP ${phpVersion}: $($notOnThisPhp -join ', ')."
}
$summary | Write-Host
if ($env:GITHUB_STEP_SUMMARY) {
    $summary | Add-Content -Path $env:GITHUB_STEP_SUMMARY
}

$total = ($results | Measure-Object -Property Tests -Sum).Sum
if (-not $total) {
    Write-Host '::error title=Nothing tested::No example test ran, so the published packages were not checked.'
    exit 1
}
$skipped = ($results | Measure-Object -Property Skipped -Sum).Sum
if ($skipped) {
    Write-Host "::error title=Skipped tests::$skipped example tests were skipped, so they checked nothing. The log above gives each reason."
    exit 1
}
if ($results | Where-Object { $_.Status -ne 0 }) {
    exit 1
}
