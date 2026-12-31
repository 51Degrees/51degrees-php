# Tests that ci/enable-sodium.ps1 leaves PHP with the sodium extension, on a
# copy of the php.ini PHP loads, so the PHP running the tests keeps its own.
# On Windows, where PHP leaves sodium off, this is the case the script is
# for. Elsewhere PHP has sodium already, and the file is left as it was.
#
#   Invoke-Pester ci/enable-sodium.Tests.ps1

BeforeAll {
    $script:Script = Join-Path $PSScriptRoot 'enable-sodium.ps1'
}

Describe 'enable-sodium.ps1' {
    BeforeEach {
        $script:Ini = Join-Path $TestDrive 'php.ini'
        $loaded = php -r 'echo php_ini_loaded_file();'
        if ($loaded) {
            Copy-Item $loaded $script:Ini
        } else {
            Set-Content -Path $script:Ini -Value ''
        }
        $script:HadSodium = (php -c $script:Ini -m) -contains 'sodium'
        $script:Before = Get-Content -Raw $script:Ini
    }

    It 'leaves PHP with the sodium extension' {
        & $script:Script -IniFile $script:Ini
        $LASTEXITCODE | Should -Be 0
        (php -c $script:Ini -m) | Should -Contain 'sodium'
    }

    It 'leaves the php.ini as it was where PHP has sodium already' {
        if (-not $script:HadSodium) {
            Set-ItResult -Skipped -Because 'this PHP leaves sodium off'
            return
        }
        & $script:Script -IniFile $script:Ini
        $LASTEXITCODE | Should -Be 0
        Get-Content -Raw $script:Ini | Should -Be $script:Before
    }
}
