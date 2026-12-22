[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
# Only populate a new, empty private lab created by the standard release verifier.
$lab = & (Join-Path $PSScriptRoot 'New-LocalStagingCopy.ps1') | ConvertFrom-Json
$scripts = Join-Path $lab.root 'scripts'
if (Get-ChildItem -LiteralPath (Join-Path $scripts '.staging') -Force) { throw 'Expected an empty lab' }
$hashes = @{}
foreach ($name in 'Test-Developers.cjs','Test-R26-Four-Worker.cjs','r26-four-worker-acceptance.cjs') {
    $source = Join-Path $PSScriptRoot $name
    $destination = Join-Path $scripts $name
    if ((Get-Item -LiteralPath $source).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Runner alias denied' }
    $hashes[$name] = (Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash
    [IO.File]::Copy($source, $destination, $false)
    if ((Get-FileHash -LiteralPath $destination -Algorithm SHA256).Hash -cne $hashes[$name]) { throw 'Runner copy mismatch' }
}
[pscustomobject]@{root=$lab.root;release=$lab.release;runnerHashes=$hashes} | ConvertTo-Json -Compress
