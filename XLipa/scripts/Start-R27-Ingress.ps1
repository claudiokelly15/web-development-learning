[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidateSet('Bootstrap','Inspect','ArchiveRetired')][string]$Operation,
    [Parameter(Mandatory=$true)][ValidatePattern('^run-[a-f0-9]{32}$')][string]$Runtime,
    [string]$ExecutionAuthorization
)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$r27Php='C:/Users/hp/.config/herd/bin/php85/php.exe'
$r27Options=@('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
$r27Anchor=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '.staging'))
$r27Root=Join-Path $r27Anchor $Runtime
function Assert-R27Plain([string]$target) {
    $cursor=[IO.Path]::GetFullPath($target)
    while ($cursor) {
        $item=Get-Item -LiteralPath $cursor -Force
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Bootstrap alias denied' }
        $cursor=Split-Path -Parent $cursor
    }
}
Assert-R27Plain $r27Root
if ($Operation -eq 'ArchiveRetired') {
    if ($ExecutionAuthorization -cne $Runtime) { throw 'Separate exact retired-generation archive approval required' }
    $r27RetiredText=& $r27Php @r27Options (Join-Path $PSScriptRoot 'staging-control.php') retirement-inspect $Runtime
    if ($LASTEXITCODE -ne 0) { throw 'Retired generation ownership denied' }
    $r27Retired=$r27RetiredText | ConvertFrom-Json
    if (!$r27Retired.retired -or $r27Retired.runtime -cne $Runtime -or $r27Retired.generation -cne $Runtime -or [IO.Path]::GetFullPath($r27Retired.root) -ne $r27Root) { throw 'Wrong retired generation' }
    if (@(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -in 18762..18766 }).Count -ne 0) { throw 'Retired ports still occupied; no process termination in archive' }
    $r27Records=@()
    $r27Paths=@()
    foreach ($name in @('server.json','four-worker.json')) {
        $candidate=Join-Path $r27Anchor $name
        if (Test-Path -LiteralPath $candidate) {
            Assert-R27Plain $candidate
            $record=Get-Content -LiteralPath $candidate -Raw | ConvertFrom-Json
            if ($record.runtime -cne $Runtime) { throw 'Cannot archive another generation' }
            if ($name -eq 'server.json') { $r27Records+=@($record) } else { $r27Records+=@($record.workers); if ($record.proxy) { $r27Records+=@($record.proxy) } }
            $r27Paths+=@($candidate)
        }
    }
    if ($r27Paths.Count -eq 0) { throw 'No retired topology state to archive' }
    foreach ($record in $r27Records) {
        if (!$record.pid -or (Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$record.pid)")) { throw 'Recorded PID present or ambiguous; no archive' }
    }
    $archive=Join-Path $r27Root 'r27-retired-topology-records'
    if (Test-Path -LiteralPath $archive) { throw 'Retained archive already exists; do not overwrite or retry' }
    $resolvedArchive=[IO.Path]::GetFullPath($archive)
    if (!$resolvedArchive.StartsWith($r27Root+[IO.Path]::DirectorySeparatorChar,[StringComparison]::OrdinalIgnoreCase)) { throw 'Archive escapes retired root' }
    New-Item -ItemType Directory -Path $resolvedArchive | Out-Null
    foreach ($candidate in $r27Paths) {
        $resolvedSource=[IO.Path]::GetFullPath($candidate)
        if ((Split-Path -Parent $resolvedSource) -ne $r27Anchor) { throw 'Topology state escapes anchor' }
        $digest=(Get-FileHash -LiteralPath $resolvedSource -Algorithm SHA256).Hash
        $destination=Join-Path $resolvedArchive (Split-Path -Leaf $resolvedSource)
        Move-Item -LiteralPath $resolvedSource -Destination $destination
        if ((Get-FileHash -LiteralPath $destination -Algorithm SHA256).Hash -cne $digest) { throw 'Retained record hash mismatch' }
    }
    Write-Output 'Retired topology records retained byte-for-byte; no runtime repin or process change.'
    return
}
$r27PlanText=& $r27Php @r27Options (Join-Path $PSScriptRoot 'staging-control.php') ingress-status $Runtime
if ($LASTEXITCODE -ne 0) { throw 'Signed ingress authority denied bootstrap' }
$r27Plan=$r27PlanText | ConvertFrom-Json
if ($r27Plan.runtime -cne $Runtime -or $r27Plan.generation -cne $Runtime -or $r27Plan.origin -cne 'http://127.0.0.2:18762') { throw 'Bootstrap scope mismatch' }
if ($Operation -eq 'Inspect') {
    $r27State=Get-Content -LiteralPath (Join-Path $r27Anchor 'four-worker.json') -Raw | ConvertFrom-Json
    if ($r27State.runtime -cne $Runtime -or $r27State.mode -cne 'workers' -or @($r27State.workers).Count -ne 4) { throw 'Wrong topology generation' }
    & (Join-Path $PSScriptRoot 'R26-Four-Worker.ps1') -Operation Inspect
    if ($LASTEXITCODE -ne 0) { throw 'Ownership inspection failed' }
    return
}
if ($ExecutionAuthorization -cne $r27Plan.id -or $r27Plan.phase -cne 'bootstrap') { throw 'Exact separately approved bootstrap plan required' }
foreach ($name in @('server.json','four-worker.json')) {
    if (Test-Path -LiteralPath (Join-Path $r27Anchor $name)) { throw 'Existing topology state must be retained and separately resolved; no overwrite or generation repin' }
}
$r27Conflicts=@(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -in 18762..18766 })
if ($r27Conflicts.Count -ne 0) { throw 'Canonical ports occupied; bootstrap forbidden' }
$r27Router=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'staging-router.php'))
Assert-R27Plain $r27Router
$r27Public=Join-Path $r27Root 'empty-public'
if (Test-Path -LiteralPath $r27Public) { throw 'Fresh bootstrap public directory already exists' }
New-Item -ItemType Directory -Path $r27Public | Out-Null
$r27Input=Join-Path $r27Root 'r27-bootstrap-empty.txt'
[IO.File]::WriteAllText($r27Input,'')
$r27SavedRun=$env:XLIPA_STAGING_RUN
try {
    $env:XLIPA_STAGING_RUN=$Runtime
    $r27Process=Start-Process -FilePath $r27Php -ArgumentList ($r27Options+@('-S','127.0.0.2:18762','-t',"`"$r27Public`"","`"$r27Router`"")) -WindowStyle Hidden -PassThru -RedirectStandardInput $r27Input -RedirectStandardOutput (Join-Path $r27Root 'r27-bootstrap.log') -RedirectStandardError (Join-Path $r27Root 'r27-bootstrap-error.log')
} finally { $env:XLIPA_STAGING_RUN=$r27SavedRun }
$r27Record=@{runtime=$Runtime;pid=$r27Process.Id;startTime=$r27Process.StartTime.ToUniversalTime().ToString('o');executable=[IO.Path]::GetFullPath($r27Php);script=$r27Router;port=18762}
$r27Native=Get-CimInstance Win32_Process -Filter "ProcessId=$($r27Record.pid)"
if (!$r27Native -or $r27Native.ExecutablePath -ne $r27Record.executable -or !$r27Native.CommandLine.Contains($r27Root) -or !$r27Native.CommandLine.Contains($r27Router)) { throw 'Transient process ownership uncertain; preserve evidence' }
$r27Record | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $r27Anchor 'server.json')
# No acceptance at the transient router. The unchanged handoff validates and retires it.
& (Join-Path $PSScriptRoot 'R26-Four-Worker.ps1') -Operation Workers
if ($LASTEXITCODE -ne 0) { throw 'Owned handoff failed; no retry or alternate ingress' }
& (Join-Path $PSScriptRoot 'R26-Four-Worker.ps1') -Operation Inspect
if ($LASTEXITCODE -ne 0) { throw 'Four-worker inspection failed' }
Write-Output 'Owned four-worker bootstrap complete; ordinary acceptance still requires signed onboarding phase.'
