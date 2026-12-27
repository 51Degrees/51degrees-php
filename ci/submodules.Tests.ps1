# Tests for ci/submodules.ps1, and for the way ci/update-packages.ps1 uses it,
# with Pester 5.
#
#   Invoke-Pester ci/submodules.Tests.ps1
#
# Most tests make a remote with a main branch, and an rc branch where the test
# needs one, and a repository that has the remote as its submodule. Every
# repository is a local folder.

BeforeAll {
    . (Join-Path $PSScriptRoot 'submodules.ps1')

    # Git clones a submodule from a folder only when it is told it may.
    function Invoke-Git([string]$Directory) {
        git -C $Directory -c user.name=test -c user.email=test@example.com -c protocol.file.allow=always @args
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

    # A repository with the remote as its submodule 'scripts' at Commit.
    function New-Repository([string]$Remote, [string]$Commit) {
        $repo = New-Folder
        Invoke-Git $repo init --quiet -b update-packages/rc
        Invoke-Git $repo submodule --quiet add $Remote scripts
        Invoke-Git (Join-Path $repo 'scripts') checkout --quiet $Commit
        Invoke-Git $repo add scripts
        Invoke-Git $repo commit --quiet -m 'Add the submodule'
        return $repo
    }

    # Git makes a shallow clone of a local folder only from a file:// address.
    function Get-FileAddress([string]$Folder) {
        'file:///' + $Folder.Replace('\', '/').TrimStart('/')
    }

    # A clone of the repository as common-ci makes it, with one commit of each
    # submodule.
    function New-ShallowClone([string]$Repo) {
        $remote = Get-FileAddress (git -C (Join-Path $Repo 'scripts') remote get-url origin)
        Invoke-Git $Repo config --file .gitmodules submodule.scripts.url $remote
        Invoke-Git $Repo add .gitmodules
        Invoke-Git $Repo commit --quiet -m 'Name the submodule by a file address'
        $folder = New-Folder
        Invoke-Git $folder clone --quiet --recurse-submodules --shallow-submodules (Get-FileAddress $Repo) clone
        $clone = Join-Path $folder 'clone'
        git -C (Join-Path $clone 'scripts') rev-parse --is-shallow-repository | Should -Be 'true'
        return $clone
    }

    function Get-SubmoduleCommit([string]$Repo) {
        git -C (Join-Path $Repo 'scripts') rev-parse HEAD
    }
}

Describe 'Update-Submodule' {
    It 'keeps a submodule at the head of its rc when the update goes into rc' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $rc = Add-Commit $remote 'rc' 'newer'
        $null = Add-Commit $remote 'main' 'released'
        $repo = New-Repository $remote $rc

        Update-Submodule $repo 'scripts' 'rc'

        Get-SubmoduleCommit $repo | Should -Be $rc
    }

    It 'moves a submodule to the new head of its rc when the update goes into rc' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $repo = New-Repository $remote (Add-Commit $remote 'rc' 'first')
        $rc = Add-Commit $remote 'rc' 'second'

        Update-Submodule $repo 'scripts' 'rc'

        Get-SubmoduleCommit $repo | Should -Be $rc
    }

    It 'moves a submodule to the head of its main when the update goes into main' {
        $remote = New-Remote
        $repo = New-Repository $remote (Add-Commit $remote 'main' 'first')
        Invoke-Git $remote branch rc
        $null = Add-Commit $remote 'rc' 'not released'
        $main = Add-Commit $remote 'main' 'second'

        Update-Submodule $repo 'scripts' 'main'

        Get-SubmoduleCommit $repo | Should -Be $main
    }

    It 'moves a submodule with no rc to the head of its default branch' {
        $remote = New-Remote
        $repo = New-Repository $remote (Add-Commit $remote 'main' 'first')
        $main = Add-Commit $remote 'main' 'second'

        Update-Submodule $repo 'scripts' 'rc'

        Get-SubmoduleCommit $repo | Should -Be $main
    }

    It 'leaves a submodule where it is when its rc is older' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $main = Add-Commit $remote 'main' 'released'
        $repo = New-Repository $remote $main

        Update-Submodule $repo 'scripts' 'rc'

        Get-SubmoduleCommit $repo | Should -Be $main
    }

    It 'leaves a submodule where it is when its rc does not hold the commit, and says what to do' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $main = Add-Commit $remote 'main' 'released'
        $rc = Add-Commit $remote 'rc' 'newer'
        $repo = New-Repository $remote $main

        $message = "$(Update-Submodule $repo 'scripts' 'rc' 6>&1)"

        Get-SubmoduleCommit $repo | Should -Be $main
        $message | Should -BeLike "*scripts stays at $main*$rc*usually main, into its rc branch*"
    }

    It 'does not name main as the branch to merge when the update goes into main' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $rc = Add-Commit $remote 'rc' 'not released'
        $main = Add-Commit $remote 'main' 'released'
        $repo = New-Repository $remote $rc

        $message = "$(Update-Submodule $repo 'scripts' 'main' 6>&1)"

        Get-SubmoduleCommit $repo | Should -Be $rc
        $message | Should -BeLike "*scripts stays at $rc*$main*merge the branch that holds that commit into its main branch*"
    }

    It 'moves a submodule once its rc holds the commit through a merge' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $repo = New-Repository $remote (Add-Commit $remote 'main' 'released')
        $null = Add-Commit $remote 'rc' 'newer'
        Invoke-Git $remote checkout --quiet rc
        Invoke-Git $remote merge --quiet --no-edit main
        $rc = git -C $remote rev-parse HEAD
        Invoke-Git $remote checkout --quiet main

        Update-Submodule $repo 'scripts' 'rc'

        Get-SubmoduleCommit $repo | Should -Be $rc
    }

    It 'moves a submodule cloned with one commit to the new head of its rc' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $repo = New-Repository $remote (Add-Commit $remote 'rc' 'first')
        $null = Add-Commit $remote 'rc' 'second'
        $rc = Add-Commit $remote 'rc' 'third'
        $clone = New-ShallowClone $repo

        Update-Submodule $clone 'scripts' 'rc'

        Get-SubmoduleCommit $clone | Should -Be $rc
    }

    It 'leaves a submodule cloned with one commit where it is when its default branch is older' {
        $remote = New-Remote
        Invoke-Git $remote branch next
        $null = Add-Commit $remote 'next' 'first'
        $next = Add-Commit $remote 'next' 'second'
        $clone = New-ShallowClone (New-Repository $remote $next)

        $message = "$(Update-Submodule $clone 'scripts' 'rc' 6>&1)"

        Get-SubmoduleCommit $clone | Should -Be $next
        $message | Should -BeLike '*is older'
    }

    It 'leaves a submodule cloned with one commit where it is when its rc does not hold the commit' {
        $remote = New-Remote
        Invoke-Git $remote branch rc
        $main = Add-Commit $remote 'main' 'released'
        $null = Add-Commit $remote 'rc' 'newer'
        $clone = New-ShallowClone (New-Repository $remote $main)

        $message = "$(Update-Submodule $clone 'scripts' 'rc' 6>&1)"

        Get-SubmoduleCommit $clone | Should -Be $main
        $message | Should -BeLike '*does not hold that commit*'
    }

    It 'stops when the rest of the history cannot be fetched' {
        $remote = New-Remote
        $clone = New-ShallowClone (New-Repository $remote (Add-Commit $remote 'main' 'first'))
        $folder = New-Folder
        Invoke-Git $folder clone --quiet --depth 1 (Get-FileAddress $remote) short
        $short = Get-FileAddress (Join-Path $folder 'short')
        Invoke-Git (Join-Path $clone 'scripts') remote set-url origin $short

        { Update-Submodule $clone 'scripts' 'rc' } |
            Should -Throw '*whole history of scripts could not be fetched*'
    }
}

Describe 'Test-Ancestor' {
    It 'stops when git cannot tell' {
        $remote = New-Remote
        $commit = git -C $remote rev-parse HEAD

        { Test-Ancestor $remote ('1' * 40) $commit 2>$null } |
            Should -Throw '*could not tell*code 128*'
    }

    It 'leaves no exit code behind when the answer is no' {
        $remote = New-Remote
        $first = git -C $remote rev-parse HEAD
        $second = Add-Commit $remote 'main' 'second'

        Test-Ancestor $remote $second $first | Should -BeFalse
        $LASTEXITCODE | Should -Be 0
    }
}

Describe 'Get-UpdateBranch' {
    It 'reads the branch from the one common-ci checks out' {
        $repo = New-Remote
        Invoke-Git $repo checkout --quiet -b update-packages/rc

        Get-UpdateBranch $repo | Should -Be 'rc'
    }

    It 'takes the branch the caller names' {
        $repo = New-Remote

        Get-UpdateBranch $repo 'rc' | Should -Be 'rc'
    }

    It 'asks for the branch when none is checked out' {
        $repo = New-Remote
        Invoke-Git $repo checkout --quiet --detach

        { Get-UpdateBranch $repo } | Should -Throw 'No branch is checked out*-Branch*'
    }

    It 'asks for the branch when another one is checked out' {
        $repo = New-Remote
        Invoke-Git $repo checkout --quiet -b my-change

        { Get-UpdateBranch $repo } | Should -Throw '*my-change*-Branch*'
    }
}

Describe 'update-packages.ps1' {
    BeforeAll {
        # A remote with File on main and on rc, each holding its branch's name.
        function New-CopiedRemote([string]$File) {
            $remote = New-Remote
            foreach ($branch in 'main', 'rc') {
                if ($branch -eq 'rc') { Invoke-Git $remote checkout --quiet -b rc }
                $null = New-Item -ItemType Directory -Force (Split-Path (Join-Path $remote $File))
                Set-Content -Path (Join-Path $remote $File) -Value $branch
                Invoke-Git $remote add .
                Invoke-Git $remote commit --quiet -m $branch
            }
            Invoke-Git $remote checkout --quiet main
            return $remote
        }

        # A repository with the two submodules at the commit before their
        # heads, on the branch Current. It has this repository's own update
        # scripts for the two packages that copy files, and a PHP script that
        # does nothing in place of the one that compiles the copied scripts.
        function New-UpdateRepository([string]$Current) {
            $repo = New-Folder
            Invoke-Git $repo init --quiet -b $Current
            foreach ($submodule in @{ Path = 'javascript-templates'; File = 'copied.mustache' },
                @{ Path = 'derived-properties'; File = 'scripts/copied.yaml' }) {
                Invoke-Git $repo submodule --quiet add (New-CopiedRemote $submodule.File) $submodule.Path
                Invoke-Git (Join-Path $repo $submodule.Path) checkout --quiet HEAD~1
            }
            $root = Join-Path $PSScriptRoot '..'
            $paths = 'pipeline/core', 'pipeline/derivedproperty'
            $null = New-Item -ItemType Directory (Join-Path $repo 'ci')
            foreach ($script in 'packages.ps1', 'php-messages.ps1', 'submodules.ps1', 'update-packages.ps1') {
                Copy-Item (Join-Path $PSScriptRoot $script) (Join-Path $repo 'ci')
            }
            $packages = Get-Content -Raw (Join-Path $PSScriptRoot 'packages.json') | ConvertFrom-Json
            ConvertTo-Json -Depth 10 @($packages | Where-Object Path -in $paths) |
                Set-Content (Join-Path $repo 'ci/packages.json')
            foreach ($path in $paths) {
                $null = New-Item -ItemType Directory (Join-Path $repo $path 'ci')
                foreach ($file in 'composer.json', 'ci/update-packages.ps1') {
                    Copy-Item (Join-Path $root $path $file) (Join-Path $repo $path $file)
                }
            }
            $null = New-Item -ItemType Directory (Join-Path $repo 'pipeline/core/javascript-templates'),
                (Join-Path $repo 'pipeline/derivedproperty/scripts'), (Join-Path $repo 'pipeline/derivedproperty/vendor')
            foreach ($file in 'vendor/autoload.php', 'ci/compile-built-in-scripts.php') {
                Set-Content (Join-Path $repo 'pipeline/derivedproperty' $file) '<?php'
            }
            return $repo
        }

        # The branch each package's copy came from.
        function Get-Copied([string]$Repo) {
            foreach ($copy in 'pipeline/core/javascript-templates/copied.mustache',
                'pipeline/derivedproperty/scripts/copied.yaml') {
                $path = Join-Path $Repo $copy
                (Test-Path $path) ? (Get-Content $path) : 'none'
            }
        }
    }

    It 'copies from the branch the checked out one names' {
        $repo = New-UpdateRepository 'update-packages/rc'

        & (Join-Path $repo 'ci/update-packages.ps1') -RepoName $repo -OrgName 'test' 6>$null

        Get-Copied $repo | Should -Be 'rc', 'rc'
    }

    It 'copies from the branch the caller names' {
        $repo = New-UpdateRepository 'my-change'

        & (Join-Path $repo 'ci/update-packages.ps1') -RepoName $repo -OrgName 'test' -Branch 'main' 6>$null

        Get-Copied $repo | Should -Be 'main', 'main'
    }

    It 'copies nothing when no branch says where the update goes' {
        $repo = New-UpdateRepository 'my-change'

        $said = & {
            { & (Join-Path $repo 'ci/update-packages.ps1') -RepoName $repo -OrgName 'test' } |
                Should -Throw 'update-packages failed for pipeline/core, pipeline/derivedproperty'
        } 6>&1

        "$said" | Should -BeLike '*pipeline/core: *-Branch*pipeline/derivedproperty: *-Branch*'
        Get-Copied $repo | Should -Be 'none', 'none'
    }
}
