# Every environment variable this repository reads or sets, and every secret
# and organization variable its workflows read, has a name that starts with
# _51DEGREES_. The only other names are the ones the operating system, the
# runner, PHP or another tool defines, and the names only CI uses, which are
# listed below. A name that starts with a digit, as the 51Degrees names once
# did, is refused wherever it appears, because a POSIX shell cannot set it.
#
# This reads every file git tracks, which leaves out build output and the
# submodules. Dot-sourcing the script defines Find-EnvironmentNameProblem
# without reading the repository, which is how its tests use it.

[CmdletBinding()]
param(
    # The root of the checkout to read. The default is the repository this
    # script lives in.
    [string]$RepoRoot = (Join-Path $PSScriptRoot '..')
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# The prefix every name this repository defines starts with.
$script:Prefix = '_51DEGREES_'

# The start of a name a shell cannot set, split so this file does not match
# itself. It is matched in any case, because Windows reads an environment
# variable name in any case, and not after a name character, so a name with
# the leading underscore is left alone.
$digitInitial = '5' + '1DEGREES_'
$script:DigitInitialPattern = [regex]::new(
    "(?<![A-Za-z0-9_])$digitInitial[A-Za-z0-9_]*",
    [Text.RegularExpressions.RegexOptions]::IgnoreCase)

# Names that the operating system, the runner, PHP, Composer, the browsers,
# the web server or the macOS compiler and linker define, which keep the
# names those tools give them.
$script:PlatformNames = @(
    'PATH', 'HOME', 'TEMP', 'TMP', 'TMPDIR', 'CI',
    'COMPOSER', 'PHP_INI_SCAN_DIR', 'USE_ZEND_ALLOC',
    'ZEND_DONT_UNLOAD_MODULES', 'GIT_INDEX_FILE',
    'CHROMEWEBDRIVER', 'GECKOWEBDRIVER', 'CHROME_BIN', 'FIREFOX_BIN',
    'DEBIAN_FRONTEND',
    # The macOS version Apple's compiler and linker build for, which libtool
    # reads to pick the flags it links an extension with
    'MACOSX_DEPLOYMENT_TARGET',
    # setup-php's setting for a thread safe PHP
    'phpts'
)

# The names the variables had before they took the _51DEGREES_ prefix. A
# customer's setting under one of them keeps working, so each is still read,
# with a warning naming the variable that replaced it, when that variable is
# not set. They are allowed only in the files below, which are the code that
# reads them and the tests of that code, and only as written here. The old
# Device Detection data file name starts with the digit, so it is built from
# the pieces above rather than written out.
$script:DeprecatedNames = @(
    'resource_key', 'cloud_endpoint', 'FOD_CLOUD_API_URL',
    'IPINTELLIGENCEDATAFILE', 'FIFTYONE_DATA_FILE', 'FIFTYONE_UA_CSV',
    'FIFTYONE_WRAPPER', ($digitInitial + 'DD_PATH')
)

# The files that may name a deprecated name, relative to the repository
# root, with the page that lists them.
$script:DeprecatedNameFiles = @(
    'environment-variables.md'
    'device-detection/cloud/examples/cloud/classes/ExampleUtils.php'
    'device-detection/onpremise/configuration-tests/testForkSafety.php'
    'device-detection/onpremise/examples/onpremise/classes/ExampleUtils.php'
    'device-detection/onpremise/tests/EnvironmentVariableTests.php'
    'ip-intelligence/examples/classes/ExampleConstants.php'
    'ip-intelligence/src/translation/TranslationPaths.php'
    'ip-intelligence/tests/classes/Constants.php'
    'location/examples/cloud/classes/Constants.php'
    'pipeline/did/src/DidClient.php'
    'pipeline/did/tests/DidClientTest.php'
)

# True when a problem found in a file is a deprecated name in one of the
# files that may name one.
function Test-DeprecatedNameAllowed([string]$Path, $Problem) {
    if ($script:DeprecatedNameFiles -cnotcontains $Path.Replace('\', '/')) {
        return $false
    }
    return $script:DeprecatedNames -ccontains $Problem.Value
}

# The names only CI uses. No customer sets them, so they have no _51DEGREES_
# prefix, and each name says what it holds. Each is read from the
# organization secret or variable of exactly that name.
$script:CiNames = @(
    'MIRROR_PUSH_TOKEN'
    # The staging cloud service and a Bespoke key it accepts, for the Human
    # Confidence tests of what it serves and the production one does not.
    'CLOUD_STAGING_ENDPOINT'
    'RESOURCE_KEY_BESPOKE_STAGING'
)

# Prefixes of names that a platform defines, being the runner's own, the web
# request values PHP puts in $_SERVER, and the C compiler's flags.
$script:PlatformPrefixes = @(
    'GITHUB_', 'RUNNER_', 'HTTP_', 'REQUEST_', 'SCRIPT_', 'SERVER_',
    'REMOTE_', 'CONTENT_', 'DOCUMENT_', 'PHP_SELF', 'QUERY_STRING',
    'PATH_INFO', 'HTTPS'
)

# Each way a name is read or set, with the name in the group 'name'. A name
# given to a helper, held in a constant named for a variable, or set in
# phpunit.xml counts as well as a direct read, because each is read later.
# The PHP functions, PowerShell and workflow expressions are matched in any
# case, as their languages read them. A constant's name, a shell form and a
# Docker option are matched as written, so that ordinary code in another case
# is left alone.
$name = '(?<name>[A-Za-z_][A-Za-z0-9_]*)'
$quote = '[''"]'
$anyCase = @(
    # PHP
    "getenv\(\s*$quote$name"
    "putenv\(\s*$quote$name"
    "\`$_ENV\[\s*$quote$name"
    "\`$_SERVER\[\s*$quote$name"
    "EnvironmentVariable::read\(\s*$quote$name"
    "<(?:env|server)\s+name=$quote$name"
    # PowerShell, with or without braces, and through the Env: drive
    "\`$\{?env:\\?$name"
    "(?<!\`$\{?)\bEnv:\\?$name"
    "(?:Get|Set)EnvironmentVariable\(\s*$quote$name"
    # Workflow expressions, with a dot or with brackets
    "\`$\{\{\s*(?:env|secrets|vars)(?:\.$name|\[\s*$quote$name)"
)
$asWritten = @(
    "\bconst\s+[A-Z_]*(?:ENV_VAR|VARIABLE)S?\s*=\s*\[?\s*$quote$name"
)
# Shell forms, looked for only in shell scripts and workflows, where a line
# such as a URL's query string cannot be mistaken for one. They are an
# export, a name given to one command before it, such as
# NAME=value php script.php, on its line or continued onto the next with a
# backslash, and Docker's -e and --env. A value that starts
# with a quote is only matched when the quote closes on the line, and one
# that starts with $ is not matched, so a line that assigns a variable for
# the script is left alone.
$shell = @(
    "\bexport\s+$name="
    "(?:^|[;|(]\s*|&&\s*|&\s+|\bthen\s+|\bdo\s+)\s*$name=(?:`"[^`"]*`"|'[^']*'|[^\s;&|`"'`$``][^\s;&|]*)\s+(?![;&|#)]|$)\S"
    "(?<!\becho)\s(?:-e|--env)\s+$name(?==|\s|$)"
)
$script:ReadPatterns = @(
    $anyCase | ForEach-Object {
        [regex]::new($_, [Text.RegularExpressions.RegexOptions]::IgnoreCase)
    }
    $asWritten | ForEach-Object { [regex]::new($_) }
)
$script:ShellPatterns = @($shell | ForEach-Object { [regex]::new($_) })

# True when a file is a shell script or a workflow, whose lines are read for
# the shell forms as well.
function Test-ShellFile([string]$Path) {
    $Path -match '\.(sh|bash|ya?ml)$'
}

# True when a name may be read or set here. A platform's name is compared in
# any case, because Windows reads an environment variable name in any case.
# A _51DEGREES_ name and a name only CI uses are compared as written, because
# Linux and macOS read a name in another case as another name.
function Test-NameAllowed([string]$Name) {
    if ($Name.StartsWith($script:Prefix, [StringComparison]::Ordinal)) {
        return $true
    }
    if ($script:PlatformNames -contains $Name) {
        return $true
    }
    if ($script:CiNames -ccontains $Name) {
        return $true
    }
    foreach ($prefix in $script:PlatformPrefixes) {
        if ($Name.StartsWith($prefix, [StringComparison]::OrdinalIgnoreCase)) {
            return $true
        }
    }
    return $false
}

# The problems on one line, each as its kind, 'digit' or 'name', and the text
# matched. -Shell reads the line for the shell forms as well.
function Find-EnvironmentNameProblem([string]$Line, [switch]$Shell) {
    foreach ($match in $script:DigitInitialPattern.Matches($Line)) {
        [pscustomobject]@{ Kind = 'digit'; Value = $match.Value }
    }
    $patterns = if ($Shell) {
        $script:ReadPatterns + $script:ShellPatterns
    } else {
        $script:ReadPatterns
    }
    foreach ($pattern in $patterns) {
        foreach ($match in $pattern.Matches($Line)) {
            $found = $match.Groups['name'].Value
            # A name starting with the digit is reported once, above.
            if (-not (Test-NameAllowed $found)) {
                [pscustomobject]@{ Kind = 'name'; Value = $found }
            }
        }
    }
}

# The names a workflow file sets in its env: blocks, each with its line
# number. A key of an env: block is a variable name, whatever sets its value.
function Find-WorkflowEnvironmentName([string[]]$Lines) {
    $indent = -1
    for ($i = 0; $i -lt $Lines.Count; $i++) {
        $line = $Lines[$i]
        if ($line -match '^(\s*(?:-\s+)?)env:[ \t]*(#.*)?$') {
            $indent = $Matches[1].Length
            continue
        }
        if ($indent -lt 0 -or $line -match '^\s*(#.*)?$') {
            continue
        }
        if ($line -match '^(\s*)([A-Za-z_][A-Za-z0-9_]*)\s*:' -and
            $Matches[1].Length -gt $indent) {
            [pscustomobject]@{ Line = $i + 1; Name = $Matches[2] }
        } elseif (($line -match '^(\s*)\S') -and $Matches[1].Length -le $indent) {
            $indent = -1
        }
    }
}

if ($MyInvocation.InvocationName -eq '.') {
    return
}

$root = (Resolve-Path $RepoRoot).Path
# Paths are listed as they are, so a path holding a non-ASCII character is not
# quoted and is still found.
$tracked = & git -C $root -c core.quotePath=false ls-files
if ($LASTEXITCODE -ne 0) {
    throw "git ls-files failed in $root"
}

# The tests of this script name every form it fails on, on purpose.
$ownTests = 'ci/check-environment-variable-names.Tests.ps1'

$found = @()
$allowed = 0
$read = 0
$skipped = @()
foreach ($relative in $tracked) {
    if ($relative -eq $ownTests) {
        continue
    }
    $path = Join-Path $root $relative
    # A submodule is tracked as a directory, and its files belong to another
    # repository.
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
        $skipped += $relative
        continue
    }
    $read++
    $lines = [IO.File]::ReadAllLines($path)
    $shell = Test-ShellFile $relative
    for ($i = 0; $i -lt $lines.Count; $i++) {
        foreach ($problem in Find-EnvironmentNameProblem $lines[$i] -Shell:$shell) {
            if (Test-DeprecatedNameAllowed $relative $problem) {
                $allowed++
                continue
            }
            $found += "${relative}:$($i + 1): $($problem.Value)"
        }
    }
    if ($relative -like '.github/workflows/*.yml') {
        foreach ($set in Find-WorkflowEnvironmentName $lines) {
            if (-not (Test-NameAllowed $set.Name)) {
                $found += "${relative}:$($set.Line): $($set.Name)"
            }
        }
    }
}

Write-Output ("$read paths read, $($skipped.Count) skipped as not files: " +
    "$($skipped -join ', '), and $ownTests left out")
Write-Output ("$allowed deprecated names left alone in the " +
    "$($script:DeprecatedNameFiles.Count) files that read them")

if ($found.Count -gt 0) {
    Write-Output ($found | Sort-Object -Unique)
    throw ("$($found.Count) names are read or set that do not start with " +
        "$($script:Prefix) and are not a platform's own or one only CI uses, or " +
        'start with the digit, which a POSIX shell cannot set.')
}

Write-Output ("Every name read or set starts with $($script:Prefix), or is " +
    'a platform name or a name only CI uses, and none starts with the digit.')
