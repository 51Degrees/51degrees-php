# Tests for the performance step, with Pester 5.
#
#   Invoke-Pester ci/performance.Tests.ps1
#
# common-ci compares one summary for each configuration,
# test-results/performance-summary/results_<Name>.json. device-detection
# writes one with its detections and ip-intelligence one with its lookups, and
# Move-TestResults in ci/packages.ps1 adds the second's figures to the first.
#
# ip-intelligence/ci/run-performance-tests.ps1 runs from the root of a
# common-ci checkout, which holds the shared assets, with the package's folder
# as RepoName. Each of its tests lays out such a folder with empty stand-ins
# for the data files and the evidence, and mocks php, so that what is checked
# is which file is measured with which evidence and what is written, not the
# measurement itself.

BeforeAll {
    . (Join-Path $PSScriptRoot 'packages.ps1')
    $script:Step = Join-Path $PSScriptRoot '..' 'ip-intelligence' 'ci' `
        'run-performance-tests.ps1'
    $script:Enterprise = '51Degrees-EnterpriseIpiV41.ipi'
    $script:Lite = '51Degrees-LiteIpiV41.ipi'
    $script:Evidence = 'ip-intelligence-evidence.yml'

    function Write-Summary([string]$Path, $Summary) {
        $null = New-Item -ItemType Directory -Force (Split-Path $Path)
        $Summary | ConvertTo-Json | Set-Content $Path
    }

    # The value of the option that follows $Option in the arguments, or null.
    function Get-Option([object[]]$Arguments, [string]$Option) {
        $index = [Array]::IndexOf($Arguments, $Option)
        if ($index -lt 0) {
            return $null
        }
        return $Arguments[$index + 1]
    }
}

Describe 'Add-PerformanceFigures' {

BeforeEach {
    $script:Folder = Join-Path ([IO.Path]::GetTempPath()) ([guid]::NewGuid())
    $null = New-Item -ItemType Directory $script:Folder
    $script:From = Join-Path $script:Folder 'from.json'
    $script:Into = Join-Path $script:Folder 'into.json'
}

AfterEach {
    Remove-Item -Recurse -Force $script:Folder
}

It 'adds the figures of each section to those already there' {
    Write-Summary $script:Into @{
        HigherIsBetter = @{ DetectionsPerSecond = 10 }
        LowerIsBetter = @{ AvgMillisecsPerDetection = 0.1 }
    }
    Write-Summary $script:From @{
        HigherIsBetter = @{ IpIntelligence_LookupsPerSecond = 20 }
        LowerIsBetter = @{ IpIntelligence_AvgMillisecsPerLookup = 0.05 }
    }

    Add-PerformanceFigures $script:From $script:Into

    $result = Get-Content -Raw $script:Into | ConvertFrom-Json
    $result.HigherIsBetter.DetectionsPerSecond | Should -Be 10
    $result.HigherIsBetter.IpIntelligence_LookupsPerSecond | Should -Be 20
    $result.LowerIsBetter.AvgMillisecsPerDetection | Should -Be 0.1
    $result.LowerIsBetter.IpIntelligence_AvgMillisecsPerLookup | Should -Be 0.05
}

It 'adds a section the destination does not have' {
    Write-Summary $script:Into @{ HigherIsBetter = @{ DetectionsPerSecond = 10 } }
    Write-Summary $script:From @{ LowerIsBetter = @{ IpIntelligence_AvgMillisecsPerLookup = 0.05 } }

    Add-PerformanceFigures $script:From $script:Into

    $result = Get-Content -Raw $script:Into | ConvertFrom-Json
    $result.HigherIsBetter.DetectionsPerSecond | Should -Be 10
    $result.LowerIsBetter.IpIntelligence_AvgMillisecsPerLookup | Should -Be 0.05
}

It 'fails on a figure both summaries have, rather than losing one' {
    Write-Summary $script:Into @{ HigherIsBetter = @{ DetectionsPerSecond = 10 } }
    Write-Summary $script:From @{ HigherIsBetter = @{ DetectionsPerSecond = 20 } }

    { Add-PerformanceFigures $script:From $script:Into } |
        Should -Throw '*HigherIsBetter.DetectionsPerSecond*'
}

}

Describe 'Move-TestResults' {

BeforeEach {
    $script:Repo = Join-Path ([IO.Path]::GetTempPath()) ([guid]::NewGuid())
    $null = New-Item -ItemType Directory $script:Repo
}

AfterEach {
    Remove-Item -Recurse -Force $script:Repo
}

It 'adds a second package''s summary to the first''s' {
    Write-Summary (Join-Path $script:Repo 'device-detection' 'onpremise' `
        'test-results' 'performance-summary' 'results_test.json') @{
        HigherIsBetter = @{ DetectionsPerSecond = 10 }
    }
    Write-Summary (Join-Path $script:Repo 'ip-intelligence' 'test-results' `
        'performance-summary' 'results_test.json') @{
        HigherIsBetter = @{ IpIntelligence_LookupsPerSecond = 20 }
    }

    Move-TestResults $script:Repo 'device-detection/onpremise'
    Move-TestResults $script:Repo 'ip-intelligence'

    $summary = Join-Path $script:Repo 'test-results' 'performance-summary' `
        'results_test.json'
    $result = Get-Content -Raw $summary | ConvertFrom-Json
    $result.HigherIsBetter.DetectionsPerSecond | Should -Be 10
    $result.HigherIsBetter.IpIntelligence_LookupsPerSecond | Should -Be 20
    Join-Path $script:Repo 'ip-intelligence' 'test-results' 'performance-summary' `
        'results_test.json' | Should -Not -Exist
}

It 'moves other results as they are' {
    $file = Join-Path $script:Repo 'ip-intelligence' 'test-results' 'unit' `
        'results.xml'
    $null = New-Item -ItemType Directory -Force (Split-Path $file)
    Set-Content $file '<testsuites />'

    Move-TestResults $script:Repo 'ip-intelligence'

    Get-Content (Join-Path $script:Repo 'test-results' 'unit' 'results.xml') |
        Should -Be '<testsuites />'
}

}

Describe 'ip-intelligence run-performance-tests.ps1' {

BeforeEach {
    $script:CommonCi = Join-Path ([IO.Path]::GetTempPath()) ([guid]::NewGuid())
    $script:Package = 'ip-intelligence'
    $script:PackageAssets = New-Item -ItemType Directory -Force `
        (Join-Path $script:CommonCi $script:Package 'assets')
    $script:Assets = New-Item -ItemType Directory -Force `
        (Join-Path $script:CommonCi 'assets')
    foreach ($name in $script:Enterprise, $script:Lite) {
        Set-Content (Join-Path $script:PackageAssets $name) ''
    }
    # Three addresses in the form of the data repository's evidence.
    Set-Content (Join-Path $script:Assets $script:Evidence) @(
        '---', 'server.client-ip: 96.235.219.216',
        '---', 'server.client-ip: 7d0f:e839:2eaa:cddb:06ac:4ea1:5c37:d8b9',
        '---', "query.client-ip: '1.3.32.31'")

    # The example prints the data file and the evidence it was given, and how
    # many addresses it read from it, then its figures, for people.
    Mock php {
        $dataFile = ($args | Where-Object { "$_" -like '*.data_file=*' }) -replace
            '^.*\.data_file=', ''
        "Performance benchmark (on-premise IP intelligence)"
        "`tUsing a 'IPIV4Enterprise' data file created '01/12/2026' from location '$dataFile'"
        "`tEvidence: $($args[-1])"
        "`tIP addresses: 3, time cap: 10.0 s"
        "Results:"
        "`tDetections per second: 12345"
        "`tAvg ms per detection: 0.0810"
        $global:LASTEXITCODE = 0
    }

    Push-Location $script:CommonCi
}

AfterEach {
    Pop-Location
    Remove-Item -Recurse -Force $script:CommonCi
}

It 'measures the Enterprise file with the 20,000 addresses of the evidence' {
    & $script:Step -RepoName $script:Package -Name 'test' | Out-Null

    Should -Invoke php -Times 1 -Exactly -ParameterFilter {
        $setting = $args | Where-Object { "$_" -like '*.data_file=*' }
        (Split-Path -Leaf $setting) -eq $script:Enterprise -and
        $args -contains 'examples/onpremise/performance-console.php' -and
        (Split-Path -Leaf $args[-1]) -eq $script:Evidence
    }
}

It 'fails rather than measuring the Lite file when the Enterprise file is absent' {
    Remove-Item (Join-Path $script:PackageAssets $script:Enterprise)

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw "*The Enterprise data file is not at*$($script:Enterprise)*"
    Should -Invoke php -Times 0 -Exactly
}

It 'fails when the engine loaded a data file that is not Enterprise' {
    Mock php {
        $dataFile = ($args | Where-Object { "$_" -like '*.data_file=*' }) -replace
            '^.*\.data_file=', ''
        "`tUsing a 'IPIV4Lite' data file created '01/12/2026' from location '$dataFile'"
        "`tEvidence: $($args[-1])"
        "`tIP addresses: 3, time cap: 10.0 s"
        "`tDetections per second: 12345"
        "`tAvg ms per detection: 0.0810"
        $global:LASTEXITCODE = 0
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*did not measure the Enterprise data file*'
}

It 'fails when the engine loaded a different file from the one named' {
    Mock php {
        "`tUsing a 'IPIV4Enterprise' data file created '01/12/2026' from location '/elsewhere/other.ipi'"
        "`tEvidence: $($args[-1])"
        "`tIP addresses: 3, time cap: 10.0 s"
        "`tDetections per second: 12345"
        "`tAvg ms per detection: 0.0810"
        $global:LASTEXITCODE = 0
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*did not measure the Enterprise data file*'
}

It 'names the data file to the example as php.ini does, so it does not start again' {
    & $script:Step -RepoName $script:Package -Name 'test' | Out-Null

    Should -Invoke php -Times 1 -Exactly -ParameterFilter {
        $setting = $args | Where-Object { "$_" -like '*.data_file=*' }
        $script = [Array]::IndexOf($args,
            'examples/onpremise/performance-console.php')
        ($setting -replace '^.*\.data_file=', '') -eq $args[$script + 1]
    }
}

It 'writes the lookups under the names Rust gives them' {
    & $script:Step -RepoName $script:Package -Name 'test' | Out-Null

    $folder = Join-Path $script:CommonCi $script:Package 'test-results' `
        'performance-summary'
    Get-ChildItem $folder | ForEach-Object Name | Should -Be 'results_test.json'
    $result = Get-Content -Raw (Join-Path $folder 'results_test.json') |
        ConvertFrom-Json
    @($result.HigherIsBetter.PSObject.Properties.Name) |
        Should -Be @('IpIntelligence_LookupsPerSecond')
    @($result.LowerIsBetter.PSObject.Properties.Name) |
        Should -Be @('IpIntelligence_AvgMillisecsPerLookup')
    $result.HigherIsBetter.IpIntelligence_LookupsPerSecond | Should -Be 12345
    $result.LowerIsBetter.IpIntelligence_AvgMillisecsPerLookup | Should -Be 0.081
}

It 'fails rather than measuring without the evidence' {
    Remove-Item (Join-Path $script:Assets $script:Evidence)

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw "*$($script:Evidence)*"
    Should -Invoke php -Times 0 -Exactly
}

It 'fails when the data file is not there' {
    Get-ChildItem $script:PackageAssets | Remove-Item

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*The Enterprise data file is not at*'
    Should -Invoke php -Times 0 -Exactly
}

It 'fails when the example read fewer addresses than the evidence holds' {
    Mock php {
        $dataFile = ($args | Where-Object { "$_" -like '*.data_file=*' }) -replace
            '^.*\.data_file=', ''
        "`tUsing a 'IPIV4Enterprise' data file created '01/12/2026' from location '$dataFile'"
        "`tEvidence: $($args[-1])"
        "`tIP addresses: 2, time cap: 10.0 s"
        "`tDetections per second: 12345"
        "`tAvg ms per detection: 0.0810"
        $global:LASTEXITCODE = 0
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*did not read the 3 addresses*'
}

It 'fails rather than measuring evidence with no client IP' {
    Set-Content (Join-Path $script:Assets $script:Evidence) @(
        '---', 'header.user-agent: Mozilla/5.0')

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*holds no client IP*'
    Should -Invoke php -Times 0 -Exactly
}

It 'fails when the example did not look up the evidence' {
    Mock php {
        $dataFile = ($args | Where-Object { "$_" -like '*.data_file=*' }) -replace
            '^.*\.data_file=', ''
        "`tUsing a 'IPIV4Enterprise' data file created '01/12/2026' from location '$dataFile'"
        "`tDetections per second: 12345"
        "`tAvg ms per detection: 0.0810"
        $global:LASTEXITCODE = 0
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw "*did not look up the addresses in*"
}

It 'fails when the example prints no figure' {
    Mock php {
        $dataFile = ($args | Where-Object { "$_" -like '*.data_file=*' }) -replace
            '^.*\.data_file=', ''
        "`tUsing a 'IPIV4Enterprise' data file created '01/12/2026' from location '$dataFile'"
        "`tEvidence: $($args[-1])"
        "`tIP addresses: 3, time cap: 10.0 s"
        $global:LASTEXITCODE = 0
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw "*printed no 'Detections per second'*"
}

It 'fails when the example fails' {
    Mock php {
        $global:LASTEXITCODE = 255
    }

    { & $script:Step -RepoName $script:Package -Name 'test' } |
        Should -Throw '*failed with code 255*'
}

It 'runs nothing when performance is turned off' {
    & $script:Step -RepoName $script:Package -Name 'test' `
        -RunPerformance $false | Out-Null

    Should -Invoke php -Times 0 -Exactly
}

}

Describe 'device-detection run-performance-tests.ps1' {

BeforeAll {
    $script:DeviceStep = Join-Path $PSScriptRoot '..' 'device-detection' `
        'onpremise' 'ci' 'run-performance-tests.ps1'
}

BeforeEach {
    $script:ScanDir = $env:PHP_INI_SCAN_DIR
    $script:CommonCi = Join-Path ([IO.Path]::GetTempPath()) ([guid]::NewGuid())
    $script:Package = 'onpremise'
    $null = New-Item -ItemType Directory -Force `
        (Join-Path $script:CommonCi $script:Package)
    $script:Assets = New-Item -ItemType Directory -Force `
        (Join-Path $script:CommonCi 'assets')
    Set-Content (Join-Path $script:Assets 'TAC-HashV41.hash') ''
    $global:TacFile = (Resolve-Path `
        (Join-Path $script:Assets 'TAC-HashV41.hash')).Path

    # The benchmark writes its figures as JSON, with the tier and path of the
    # data file its engine loaded.
    Mock php {
        @{
            DataFileTier = 'TAC'
            DataFilePath = $global:TacFile
            Detections = 20000
            DetectionsPerSecond = 5000
            RuntimeSeconds = 4
            AvgMillisecsPerDetection = 0.2
        } | ConvertTo-Json
        $global:LASTEXITCODE = 0
    }

    Push-Location $script:CommonCi
}

AfterEach {
    Pop-Location
    Remove-Item -Recurse -Force $script:CommonCi
    Remove-Variable TacFile -Scope Global
    $env:PHP_INI_SCAN_DIR = $script:ScanDir
}

It 'writes the figures of a TAC data file' {
    & $script:DeviceStep -RepoName $script:Package -Name 'test' | Out-Null

    $summary = Join-Path $script:CommonCi $script:Package 'test-results' `
        'performance-summary' 'results_test.json'
    $result = Get-Content -Raw $summary | ConvertFrom-Json
    $result.HigherIsBetter.DetectionsPerSecond | Should -Be 5000
}

It 'fails when the engine loaded an Enterprise data file under the TAC name' {
    Mock php {
        @{ DataFileTier = 'Enterprise'; DataFilePath = $global:TacFile;
            DetectionsPerSecond = 5000; AvgMillisecsPerDetection = 0.2 } |
            ConvertTo-Json
        $global:LASTEXITCODE = 0
    }

    { & $script:DeviceStep -RepoName $script:Package -Name 'test' } |
        Should -Throw "*measured a 'Enterprise' data file*"
}

It 'fails when the benchmark reports no path or another path' {
    foreach ($path in $null, '', '/elsewhere/TAC-HashV41.hash') {
        $global:ReportedPath = $path
        Mock php {
            @{ DataFileTier = 'TAC'; DataFilePath = $global:ReportedPath;
                DetectionsPerSecond = 5000; AvgMillisecsPerDetection = 0.2 } |
                ConvertTo-Json
            $global:LASTEXITCODE = 0
        }

        { & $script:DeviceStep -RepoName $script:Package -Name 'test' } |
            Should -Throw '*not the TAC data file at*'
    }
    Remove-Variable ReportedPath -Scope Global
}

It 'fails rather than measuring when the TAC data file is absent' {
    Remove-Item (Join-Path $script:Assets 'TAC-HashV41.hash')

    { & $script:DeviceStep -RepoName $script:Package -Name 'test' } |
        Should -Throw '*TAC data file*was not found*'
    Should -Invoke php -Times 0 -Exactly
}

It 'fails when the engine loaded a data file that is not TAC' {
    Mock php {
        @{ DataFileTier = 'Lite'; DataFilePath = $global:TacFile;
            DetectionsPerSecond = 5000;
            AvgMillisecsPerDetection = 0.2 } | ConvertTo-Json
        $global:LASTEXITCODE = 0
    }

    { & $script:DeviceStep -RepoName $script:Package -Name 'test' } |
        Should -Throw "*measured a 'Lite' data file*"
}

It 'runs nothing when performance is turned off' {
    & $script:DeviceStep -RepoName $script:Package -Name 'test' `
        -RunPerformance $false | Out-Null

    Should -Invoke php -Times 0 -Exactly
}

}
