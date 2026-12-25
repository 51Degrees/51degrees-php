# Tests for the browser contract part of the cloud integration step, with
# Pester 5.
#
#   Invoke-Pester ci/cloud-integration-tests.Tests.ps1
#
# device-detection/cloud/ci/run-integration-tests.ps1 starts the cloud example
# with the PHP built-in server, then runs the shared Selenium contract tests
# with dotnet against it. Each test here copies the step and ci/php-messages.ps1
# into a folder of the same layout, beside a stand-in example that answers
# /51Degrees.core.js and writes each request it answers to its output. It puts
# stand-ins for dotnet and composer first on the path, and runs the step in a
# pwsh of its own, so that what is checked is the step's exit code and what it
# prints, the example's output among it.

BeforeAll {
    $script:Step = Join-Path $PSScriptRoot '..' 'device-detection' 'cloud' `
        'ci' 'run-integration-tests.ps1'
    $script:Messages = Join-Path $PSScriptRoot 'php-messages.ps1'

    # Writes a stand-in for the command $Name that prints $Line and exits
    # with $ExitCode, as a shell script and as a batch file, so the same
    # folder serves Linux, macOS and Windows.
    function New-StandIn([string]$Folder, [string]$Name, [string]$Line,
        [int]$ExitCode) {
        $shell = Join-Path $Folder $Name
        Set-Content -Path $shell -Value @(
            '#!/bin/sh', "echo `"$Line`"", "exit $ExitCode")
        if (-not $IsWindows) {
            chmod +x $shell
        }
        Set-Content -Path (Join-Path $Folder "$Name.cmd") -Value @(
            "@echo $Line", "@exit /b $ExitCode")
    }

    # Runs the copied step in its own pwsh and returns its exit code and
    # everything it printed.
    function Invoke-Step([string]$Folder) {
        $sep = [IO.Path]::PathSeparator
        $path = $env:PATH
        $key = $env:_51DEGREES_RESOURCE_KEY_BESPOKE
        $env:PATH = "$(Join-Path $Folder 'bin')$sep$path"
        # Only has to be set for the step to go on. Nothing reads it here.
        $env:_51DEGREES_RESOURCE_KEY_BESPOKE = 'stand-in'
        Push-Location (Join-Path $Folder 'work')
        try {
            $step = Join-Path $Folder 'tree' 'device-detection' 'cloud' 'ci' `
                'run-integration-tests.ps1'
            $output = pwsh -NoProfile -File $step -RepoName repo 2>&1 |
                Out-String
            return @{ ExitCode = $LASTEXITCODE; Output = $output }
        } finally {
            Pop-Location
            $env:PATH = $path
            $env:_51DEGREES_RESOURCE_KEY_BESPOKE = $key
        }
    }
}

Describe 'The cloud browser contract tests' {

BeforeEach {
    $script:Folder = Join-Path ([IO.Path]::GetTempPath()) ([guid]::NewGuid())
    $tree = Join-Path $script:Folder 'tree'
    $ci = Join-Path $tree 'device-detection' 'cloud' 'ci'
    $examples = Join-Path $tree 'device-detection' 'cloud' 'examples' 'cloud'
    $work = Join-Path $script:Folder 'work'
    $bin = Join-Path $script:Folder 'bin'
    foreach ($directory in $ci, $examples, (Join-Path $tree 'ci'),
        (Join-Path $work 'repo' 'tests'), (Join-Path $work 'php'),
        (Join-Path $work 'selenium-api-tests'), $bin) {
        $null = New-Item -ItemType Directory -Force $directory
    }
    Copy-Item $script:Step $ci
    Copy-Item $script:Messages (Join-Path $tree 'ci')

    # The step runs the PHP integration tests first, and only when the
    # evidence file is there.
    Set-Content (Join-Path $work 'repo' 'tests' '51Degrees.csv') ''
    Set-Content (Join-Path $work 'php' 'run-integration-tests.ps1') 'exit 0'

    # The stand-in example serves enough of the client-side script for the
    # step's check of it, and names each request on the server's output.
    Set-Content (Join-Path $examples 'gettingStartedWeb.php') @'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents('php://stderr', "stand-in example answered $path\n");
if ($path === '/51Degrees.core.js') {
    header('Content-Type: application/x-javascript');
    echo 'var fiftyoneDegreesManager = {};';
} else {
    echo 'stand-in example';
}
'@
    New-StandIn $bin 'composer' 'stand-in composer' 0
}

AfterEach {
    Remove-Item -Recurse -Force $script:Folder
}

It 'fails, and prints the example''s output, when the contract tests fail' {
    New-StandIn (Join-Path $script:Folder 'bin') 'dotnet' `
        'stand-in dotnet: 1 test failed' 1

    $result = Invoke-Step $script:Folder

    $result.ExitCode | Should -Not -Be 0
    $result.Output | Should -Match 'stand-in dotnet: 1 test failed'
    $result.Output | Should -Match (
        'The Selenium contract tests failed against the cloud web example')
    $result.Output | Should -Match '>>> example app output >>>'
    $result.Output | Should -Match 'stand-in example answered /51Degrees\.core\.js'
}

It 'passes, without the example''s output, when the contract tests pass' {
    New-StandIn (Join-Path $script:Folder 'bin') 'dotnet' `
        'stand-in dotnet: all tests passed' 0

    $result = Invoke-Step $script:Folder

    $result.ExitCode | Should -Be 0
    $result.Output | Should -Match 'stand-in dotnet: all tests passed'
    $result.Output | Should -Not -Match '>>> example app output >>>'
}

}
