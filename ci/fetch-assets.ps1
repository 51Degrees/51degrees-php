# Takes no key or address. common-ci exports _51DEGREES_LICENSE_KEY before
# this runs, and its steps/fetch-assets.ps1 downloads every licensed file
# from the Distributor with it, failing with the variable named when it is
# not set.
$ErrorActionPreference = 'Stop'

. "$PSScriptRoot/packages.ps1"

# The package scripts fetch into ./assets, which they share, and skip a file
# that is already there, so the TAC data file is downloaded once for both
# device detection packages.
# There is no -RepoName here, and the package scripts take none, so the
# packages are found from this script's own folder.
Invoke-PackageScript -RepoName (Resolve-Path "$PSScriptRoot/..").Path -Script fetch-assets
