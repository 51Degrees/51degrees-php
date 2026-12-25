param (
    # The php.ini to turn sodium on in. By default, the one PHP loads.
    [string]$IniFile = ''
)

# Turns on PHP's sodium extension where PHP has it but leaves it off, as PHP
# for Windows does. The agent signature package needs it, so without it the
# root composer install stops.
#
#   ./ci/enable-sodium.ps1 [-IniFile <php.ini>]

if (-not $IniFile) {
    if ((php -m) -contains 'sodium') {
        exit 0
    }
    $IniFile = php -r 'echo php_ini_loaded_file();'
    if (-not $IniFile) {
        Write-Error "PHP loads no php.ini, so sodium can't be turned on"
        exit 1
    }
}
if ((php -c $IniFile -m) -contains 'sodium') {
    exit 0
}

Add-Content -Path $IniFile -Value "`nextension=sodium"
if ((php -c $IniFile -m) -notcontains 'sodium') {
    Write-Error "PHP still has no sodium extension after turning it on in $IniFile"
    exit 1
}
Write-Output "Turned on the sodium extension in $IniFile"
exit 0
