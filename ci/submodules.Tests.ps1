# Tests for Update-Submodule in ci/submodules.ps1, with Pester 5.
#
#   Invoke-Pester ci/submodules.Tests.ps1
#
# Each test makes a remote with a main branch, and an rc branch where the test
# needs one, and a repository that has the remote as its submodule.

BeforeAll {
    . (Join-Path $PSScriptRoot 'submodules.ps1')

    # Git clones a submodule from a folder only when it is told it may.
    $names = 'GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0'
    $saved = @{}
    foreach ($name in $names) {
        $saved[$name] = [Environment]::GetEnvironmentVariable($name)
    }
    $env:GIT_CONFIG_COUNT = '1'
    $env:GIT_CONFIG_KEY_0 = 'protocol.file.allow'
    $env:GIT_CONFIG_VALUE_0 = 'always'

    function Invoke-Git([string]$Directory) {
        git -C $Directory -c user.name=test -c user.email=test@example.com @args
        if ($LASTEXITCODE -ne 0) { throw "git $args failed in $Directory" }
    }

    function New-Folder {
        (New-Item -ItemType Directory (Join-Path $TestDrive ([Guid]::NewGuid().ToString('N')))).FullName
    }

    # Commits Text on the branch and gives the commit, with main checked out
    # afterwards, as the remote's default branch.
    function Add-Commit([string]$Remote, [string]$Branch, [string]$Text) {
        Invoke-Git $Remote checkout --quiet $Branch
        Set-Content -Path (Join-Path $Remote "$Text.yaml") -Value $Text
        Invoke-Git $Remote add .
        Invoke-Git $Remote commit --quiet -m $Text
        git -C $Remote rev-parse HEAD
        Invoke-Git $Remote checkout --quiet main
    }

    function New-Remote {
        $remote = New-Folder
        Invoke-Git $remote init --quiet -b main
        Invoke-Git $remote commit --quiet --allow-empty -m 'start'
        return $remote
    }

    # A repository on the branch common-ci updates, with the remote as its
    # submodule 'scripts' at Commit.
    function New-Repository([string]$Remote, [string]$Commit, [string]$Target = 'rc') {
        $repo = New-Folder
        Invoke-Git $repo init --quiet -b "update-packages/$Target"
        Invoke-Git $repo submodule --quiet add $Remote scripts
        Invoke-Git (Join-Path $repo 'scripts') checkout --quiet $Commit
        Invoke-Git $repo add scripts
        Invoke-Git $repo commit --quiet -m 'Add the submodule'
        return $repo
    }

    function Get-SubmoduleCommit([string]$Repo) {
        git -C (Join-Path $Repo 'scripts') rev-parse HEAD
    }
}

AfterAll {
    foreach ($name in $saved.Keys) {
        [Environment]::SetEnvironmentVariable($name, $saved[$name])
    }
}

Describe 'Update-Submodule' {
    It 'keeps a submodule at the head of its rc when the update goes into rc' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $rc = Add-Commit $remote 'rc' 'newer'
        $null = Add-Commit $remote 'main' 'released'
        $repo = New-Repository $remote $rc

        Update-Submodule $repo 'scripts'

        Get-SubmoduleCommit $repo | Should -Be $rc
    }

    It 'moves a submodule to the new head of its rc when the update goes into rc' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $repo = New-Repository $remote (Add-Commit $remote 'rc' 'first')
        $rc = Add-Commit $remote 'rc' 'second'

        Update-Submodule $repo 'scripts'

        Get-SubmoduleCommit $repo | Should -Be $rc
    }

    It 'moves a submodule to the head of its main when the update goes into main' {
        $remote = New-Remote
        $repo = New-Repository $remote (Add-Commit $remote 'main' 'first') 'main'
        Invoke-Git $remote branch rc
        $null = Add-Commit $remote 'rc' 'not released'
        $main = Add-Commit $remote 'main' 'second'

        Update-Submodule $repo 'scripts'

        Get-SubmoduleCommit $repo | Should -Be $main
    }

    It 'moves a submodule with no rc to the head of its default branch' {
        $remote = New-Remote
        $repo = New-Repository $remote (Add-Commit $remote 'main' 'first')
        $main = Add-Commit $remote 'main' 'second'

        Update-Submodule $repo 'scripts'

        Get-SubmoduleCommit $repo | Should -Be $main
    }

    It 'leaves a submodule where it is when its rc is older' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $main = Add-Commit $remote 'main' 'released'
        $repo = New-Repository $remote $main

        Update-Submodule $repo 'scripts'

        Get-SubmoduleCommit $repo | Should -Be $main
    }
}
