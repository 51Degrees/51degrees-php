param (
    # The data repository's link for the free data file the suite downloads.
    [Parameter(Mandatory)][string]$LinkFile,
    # The copy of that file that common-ci's fetch-assets step restored from
    # the shared copy, which the stand-in serves.
    [Parameter(Mandatory)][string]$ServeFile
)
$ErrorActionPreference = 'Stop'

# Runs the Download suite of the package in the current folder, which
# downloads a free data file with the examples' own code as a fresh clone
# does, while the file's link names a stand-in on this machine that serves
# the copy given. So the suite tests the download and nothing is downloaded
# from the Distributor. The link is put back as it was afterwards. Fails
# unless the suite passes and the stand-in answered a request.

# Starts a stand-in for the address a data file's link names. It answers
# every request with the file, compressed as the Distributor sends a free
# data file, with the MD5 hash of the compressed file in lower case
# hexadecimal, and records the request line of each request.
function Start-StandIn([string]$File) {
    $compressed = [IO.Path]::GetTempFileName()
    $source = [IO.File]::OpenRead($File)
    try {
        $target = [IO.File]::Create($compressed)
        try {
            $gzip = [IO.Compression.GZipStream]::new($target,
                [IO.Compression.CompressionLevel]::Fastest)
            try {
                $source.CopyTo($gzip)
            } finally {
                $gzip.Dispose()
            }
        } finally {
            $target.Dispose()
        }
    } finally {
        $source.Dispose()
    }
    $md5 = (Get-FileHash -Algorithm MD5 -LiteralPath $compressed).Hash.ToLowerInvariant()
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $requests = [Collections.Concurrent.ConcurrentQueue[string]]::new()
    $job = Start-ThreadJob -ArgumentList $listener, $compressed, $md5, $requests -ScriptBlock {
        param($listener, $compressed, $md5, $requests)
        while ($true) {
            try {
                $client = $listener.AcceptTcpClient()
            } catch {
                # Stopping the listener ends the wait for a request.
                return
            }
            try {
                $stream = $client.GetStream()
                $reader = [IO.StreamReader]::new($stream, [Text.Encoding]::ASCII,
                    $false, 1024, $true)
                $requests.Enqueue([string]$reader.ReadLine())
                # The headers end with an empty line.
                while ($reader.ReadLine()) { }
                $length = ([IO.FileInfo]::new($compressed)).Length
                $head = [Text.Encoding]::ASCII.GetBytes(
                    "HTTP/1.1 200 OK`r`n" +
                    "Content-Type: application/octet-stream`r`n" +
                    "Content-Length: $length`r`n" +
                    "Content-MD5: $md5`r`n" +
                    "Connection: close`r`n`r`n")
                $stream.Write($head, 0, $head.Length)
                $body = [IO.File]::OpenRead($compressed)
                try {
                    $body.CopyTo($stream)
                } finally {
                    $body.Dispose()
                }
            } catch {
                # A client that goes before the answer is written ends only
                # this answer.
            } finally {
                $client.Dispose()
            }
        }
    }
    $port = ([Net.IPEndPoint]$listener.LocalEndpoint).Port
    [pscustomobject]@{
        Address = "http://127.0.0.1:$port"
        Listener = $listener
        Job = $job
        Requests = $requests
        Compressed = $compressed
    }
}

function Stop-StandIn($StandIn) {
    $StandIn.Listener.Stop()
    $StandIn.Job | Wait-Job -Timeout 60 | Out-Null
    $StandIn.Job | Remove-Job -Force
    Remove-Item -LiteralPath $StandIn.Compressed -Force -ErrorAction SilentlyContinue
}

foreach ($file in $LinkFile, $ServeFile) {
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) {
        throw "There is no file at '$file'."
    }
}
$link = Convert-Path -LiteralPath $LinkFile
$original = [IO.File]::ReadAllBytes($link)
$standIn = Start-StandIn (Convert-Path -LiteralPath $ServeFile)
try {
    # The stand-in answers at the path the link names, so the download sees
    # the same address but for the host.
    $address = @([Text.Encoding]::UTF8.GetString($original).Trim() -split "`n")[0].Trim()
    $path = ([Uri]$address).AbsolutePath
    [IO.File]::WriteAllText($link, "$($standIn.Address)$path`n")
    & phpunit --fail-on-warning --testsuite Download
    $code = $LASTEXITCODE
} finally {
    [IO.File]::WriteAllBytes($link, $original)
    Stop-StandIn $standIn
}
$asked = @($standIn.Requests.ToArray())
Write-Output "Requests the stand-in answered: $(if ($asked.Count) { $asked -join '; ' } else { 'none' })"
if ($code -ne 0) {
    throw "The Download suite failed with exit code $code."
}
if ($asked.Count -eq 0) {
    throw 'The Download suite did not download its data file from the stand-in.'
}
