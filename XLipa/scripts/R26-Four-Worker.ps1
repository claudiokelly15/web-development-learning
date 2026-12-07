[CmdletBinding()]
param([Parameter(Mandatory=$true)][ValidateSet('Workers','Single','RestartWorkers','Inspect','Stop')][string]$Operation)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$r26Anchor=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '.staging'))
$r26StatePath=Join-Path $r26Anchor 'four-worker.json'
$r26SinglePath=Join-Path $r26Anchor 'server.json'
$r26Php='C:/Users/hp/.config/herd/bin/php85/php.exe'
$r26Node='C:/Program Files/nodejs/node.exe'
$r26Router=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'staging-router.php'))
$r26Proxy=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'r26-four-worker-proxy.cjs'))
$r26Options=@('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
function Assert-Plain([string]$target) { $cursor=[IO.Path]::GetFullPath($target); while ($cursor) { $item=Get-Item -LiteralPath $cursor -Force; if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Owned topology alias denied' }; $cursor=Split-Path -Parent $cursor } }
Assert-Plain $r26Anchor
$r26State=if (Test-Path -LiteralPath $r26StatePath) { Get-Content -LiteralPath $r26StatePath -Raw | ConvertFrom-Json } else { $null }
$r26Single=Get-Content -LiteralPath $r26SinglePath -Raw | ConvertFrom-Json
$r26Runtime=if ($r26State) { $r26State.runtime } else { $r26Single.runtime }
if ($r26Runtime -notmatch '^run-[a-f0-9]{32}$' -or $r26Runtime -ne $r26Single.runtime) { throw 'Owned runtime mismatch' }
$r26Root=[IO.Path]::GetFullPath((Join-Path $r26Anchor $r26Runtime))
if ((Split-Path -Parent $r26Root) -ne $r26Anchor) { throw 'Owned root escapes anchor' }
Assert-Plain $r26Root
$r26Owner=Get-Content -LiteralPath (Join-Path $r26Root 'owner.json') -Raw | ConvertFrom-Json
if ($r26Owner.runtime -ne $r26Runtime -or $r26Owner.generation -ne $r26Runtime -or $r26Owner.namespace -ne 'xlipa-fictional-r21') { throw 'Ownership marker mismatch' }
function Assert-Process($record) {
    $process=Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$record.pid)"
    if (!$process -or $process.ExecutablePath -ne $record.executable -or (Get-Process -Id $record.pid).StartTime.ToUniversalTime().ToString('o') -ne $record.startTime -or !$process.CommandLine.Contains($record.script) -or !$process.CommandLine.Contains($r26Runtime)) { throw 'Owned process identity mismatch' }
    return $process
}
function Assert-Single {
    $process=Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$r26Single.pid)"
    if (!$process -or $process.ExecutablePath -ne $r26Single.executable -or (Get-Process -Id $r26Single.pid).StartTime.ToUniversalTime().ToString('o') -ne $r26Single.startTime -or !$process.CommandLine.Contains($r26Router) -or !$process.CommandLine.Contains($r26Root) -or !$process.CommandLine.Contains('127.0.0.2:18762')) { throw 'Existing ingress ownership uncertain' }
    return $process
}
function Assert-Free([int]$port) { $probe=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Parse('127.0.0.2'),$port); try { $probe.Start() } finally { $probe.Stop() } }
function Start-Owned([int]$port,[bool]$proxy=$false) {
    Assert-Free $port
    $stamp=[guid]::NewGuid().ToString('N');$script=if ($proxy) { $r26Proxy } else { $r26Router };$exe=if ($proxy) { $r26Node } else { $r26Php }
    $arguments=if ($proxy) { @("`"$r26Proxy`"",$r26Runtime) } else { $r26Options+@('-S',"127.0.0.2:$port",'-t',"`"$(Join-Path $r26Root 'empty-public')`"","`"$r26Router`"") }
    $saved=$env:XLIPA_STAGING_RUN
    try { $env:XLIPA_STAGING_RUN=$r26Runtime; $process=Start-Process -FilePath $exe -ArgumentList $arguments -WindowStyle Hidden -PassThru -RedirectStandardInput (Join-Path $r26Root 'multi-empty-input.txt') -RedirectStandardOutput (Join-Path $r26Root "multi-$port-$stamp.log") -RedirectStandardError (Join-Path $r26Root "multi-$port-$stamp-error.log") } finally { $env:XLIPA_STAGING_RUN=$saved }
    return @{pid=$process.Id;startTime=$process.StartTime.ToUniversalTime().ToString('o');executable=[IO.Path]::GetFullPath($exe);script=$script;port=$port;stamp=$stamp}
}
function Save-State($value) { $value | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $r26StatePath }
function Check-Binds($records) {
    foreach ($record in $records) { Assert-Process $record | Out-Null; $sockets=@(Get-NetTCPConnection -State Listen -OwningProcess $record.pid -ErrorAction SilentlyContinue); if ($sockets.Count -ne 1 -or $sockets[0].LocalAddress -ne '127.0.0.2' -or $sockets[0].LocalPort -ne $record.port) { throw 'Owned process has unexpected listener' } }
}
if ($Operation -eq 'Stop') {
    if ($r26State -and $r26State.mode -eq 'workers') { $records=@($r26State.proxy)+@($r26State.workers); foreach ($record in $records) { Assert-Process $record | Out-Null }; foreach ($record in $records) { Stop-Process -Id $record.pid }; $r26State.mode='stopped';Save-State $r26State }
    elseif ($r26State -and $r26State.mode -eq 'single') { Assert-Single | Out-Null; Stop-Process -Id $r26Single.pid; $r26State.mode='stopped';Save-State $r26State }
    else { throw 'No active owned topology' }
    foreach ($port in 18762..18766) { Assert-Free $port }; Write-Output 'Owned topology stopped; stores retained.'; exit
}
# The unchanged custodian verifies signed runtime, release, store identity before launching.
& $r26Php @r26Options (Join-Path $PSScriptRoot 'staging-control.php') financial-status $r26Runtime | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Existing signed staging authority rejected runtime' }
if (!(Test-Path -LiteralPath (Join-Path $r26Root 'multi-empty-input.txt'))) { [IO.File]::WriteAllText((Join-Path $r26Root 'multi-empty-input.txt'),'') }
if ($Operation -eq 'Workers') {
    if ($r26State -and $r26State.mode -ne 'single') { throw 'Topology must be a known single server' }
    Assert-Single | Out-Null
    $listeners=@(Get-NetTCPConnection -State Listen -LocalPort 18762); if ($listeners.Count -ne 1 -or $listeners[0].OwningProcess -ne $r26Single.pid -or $listeners[0].LocalAddress -ne '127.0.0.2') { throw 'Ingress listener ownership mismatch' }
    foreach ($port in 18763..18766) { Assert-Free $port }
    Stop-Process -Id $r26Single.pid
    $r26State=@{runtime=$r26Runtime;mode='workers';workers=@();proxy=$null}
    Save-State $r26State
    foreach ($port in 18763..18766) { $r26State.workers+=Start-Owned $port;Save-State $r26State }
    $r26State.proxy=Start-Owned 18762 $true;Save-State $r26State
} elseif ($Operation -eq 'Single') {
    if (!$r26State -or $r26State.mode -ne 'workers') { throw 'Expected workers' }
    $records=@($r26State.proxy)+@($r26State.workers); foreach ($record in $records) { Assert-Process $record | Out-Null }; foreach ($record in $records) { Stop-Process -Id $record.pid }
    $single=Start-Owned 18762;$single | ConvertTo-Json | Set-Content -LiteralPath $r26SinglePath;$r26State.mode='single';Save-State $r26State
} elseif ($Operation -eq 'RestartWorkers') {
    if (!$r26State -or $r26State.mode -ne 'workers') { throw 'Expected workers' }
    Assert-Process $r26State.proxy | Out-Null
    foreach ($record in $r26State.workers) { Assert-Process $record | Out-Null }; foreach ($record in $r26State.workers) { Stop-Process -Id $record.pid }
    $r26State.workers=@();Save-State $r26State
    foreach ($port in 18763..18766) { $r26State.workers+=Start-Owned $port;Save-State $r26State }
} elseif (!$r26State -or $r26State.mode -ne 'workers') { throw 'Inspection requires workers' }
Start-Sleep -Milliseconds 500
if ($r26State.mode -eq 'workers') {
    Check-Binds (@($r26State.proxy)+@($r26State.workers))
    foreach ($record in $r26State.workers) { $health=Invoke-RestMethod -Uri "http://127.0.0.2:$($record.port)/staging/status" -Headers @{Host='127.0.0.2:18762'} -Proxy $null -TimeoutSec 5; if ($health.runtime -ne $r26Runtime -or $health.sapi -ne 'cli-server' -or $health.console -or $health.testing) { throw 'Worker rejected unchanged staging boundary' } }
} else {
    $health=Invoke-RestMethod -Uri 'http://127.0.0.2:18762/staging/status' -Proxy $null -TimeoutSec 5;if ($health.runtime -ne $r26Runtime -or $health.sapi -ne 'cli-server') { throw 'Single server health failed' }
}
Write-Output "Owned topology $Operation verified; runtime $r26Runtime."
