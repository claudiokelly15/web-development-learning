[CmdletBinding()]
param([Parameter(Mandatory=$true)][ValidateSet('RecoverAbsentIngress','Workers','Single','RestartWorkers','Inspect','Stop')][string]$Operation)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$r26Anchor=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot '.staging'))
$r26StatePath=Join-Path $r26Anchor 'four-worker.json'
$r26SinglePath=Join-Path $r26Anchor 'server.json'
$r26Php='C:/Users/hp/.config/herd/bin/php85/php.exe'
$r26Node='C:/Users/hp/.config/herd/bin/nvm/v26.13.0/node.exe'
$r26NodeHash='14319838B3F355E0398C13569A90270BCE4FC68F25189F58C59B03DADAE0E6D5'
$r26Router=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'staging-router.php'))
$r26Proxy=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'r26-four-worker-proxy.cjs'))
$r26Options=@('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
function Assert-Plain([string]$target) { $cursor=[IO.Path]::GetFullPath($target); while ($cursor) { $item=Get-Item -LiteralPath $cursor -Force; if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Owned topology alias denied' }; $cursor=Split-Path -Parent $cursor } }
function Initialize-NodeLock {
    if ('R26ExecutableLock' -as [type]) { return }
    Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Collections.Generic;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using Microsoft.Win32.SafeHandles;
public sealed class R26ExecutableLock : IDisposable {
    [StructLayout(LayoutKind.Sequential)] struct Info {
        public uint Attributes; public System.Runtime.InteropServices.ComTypes.FILETIME Creation,Access,Write;
        public uint Volume,SizeHigh,SizeLow,Links,IndexHigh,IndexLow;
    }
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)]
    static extern SafeFileHandle CreateFile(string path,uint access,uint share,IntPtr security,uint creation,uint flags,IntPtr template);
    [DllImport("kernel32.dll", SetLastError=true)] static extern bool GetFileInformationByHandle(SafeFileHandle handle,out Info info);
    readonly List<SafeFileHandle> handles=new List<SafeFileHandle>();
    FileStream stream;
    public string PathName { get; private set; }
    public R26ExecutableLock(string path) {
        try {
            PathName=Path.GetFullPath(path);
            var ancestors=new List<string>();
            for (string p=Path.GetDirectoryName(PathName); p!=null; p=Path.GetDirectoryName(p)) ancestors.Add(p);
            ancestors.Reverse();
            foreach (string directory in ancestors) Open(directory,true);
            var file=Open(PathName,false);
            stream=new FileStream(file,FileAccess.Read);
        } catch { Dispose(); throw; }
    }
    SafeFileHandle Open(string path,bool directory) {
        // No write/delete sharing. OPEN_REPARSE_POINT inspects the object itself, never its target.
        var handle=CreateFile(path,directory ? 0x80u : 0x80000000u,1,IntPtr.Zero,3,0x00200000u | (directory ? 0x02000000u : 0),IntPtr.Zero);
        if (handle.IsInvalid) { handle.Dispose(); throw new Win32Exception(Marshal.GetLastWin32Error(),"Executable lock denied: "+path); }
        handles.Add(handle);
        Info info;
        if (!GetFileInformationByHandle(handle,out info)) throw new Win32Exception(Marshal.GetLastWin32Error());
        if ((info.Attributes & 0x400)!=0 || ((info.Attributes & 0x10)!=0)!=directory || (!directory && info.Links!=1)) throw new IOException("Executable object identity denied");
        return handle;
    }
    public string Hash() { stream.Position=0; using(var sha=SHA256.Create()) return BitConverter.ToString(sha.ComputeHash(stream)).Replace("-",""); }
    public void Dispose() { if(stream!=null) {stream.Dispose();stream=null;} for(int i=handles.Count-1;i>=0;i--) handles[i].Dispose(); handles.Clear(); }
}
'@
}
function Lock-Node([string]$candidate) {
    if ($candidate -cne 'C:/Users/hp/.config/herd/bin/nvm/v26.13.0/node.exe') { throw 'Unapproved Node executable path' }
    Initialize-NodeLock
    $guard=[R26ExecutableLock]::new($candidate)
    try {
        Assert-Plain $candidate
        if ($guard.Hash() -cne $r26NodeHash) { throw 'Pinned Node hash mismatch' }
        $file=Get-Item -LiteralPath $candidate -Force
        if ($file.PSIsContainer -or $file.VersionInfo.FileVersion -cne '26.13.0') { throw 'Pinned Node version mismatch' }
        $signature=Get-AuthenticodeSignature -LiteralPath $candidate
        if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Subject -cne 'CN=OpenJS Foundation, O=OpenJS Foundation, L=San Francisco, S=California, C=US') { throw 'Pinned Node signature denied' }
        return $guard
    } catch { $guard.Dispose(); throw }
}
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
    if ($record.script -eq $r26Proxy) {
        if ($record.executable -ne [IO.Path]::GetFullPath($r26Node)) { throw 'Unapproved proxy executable identity' }
        $identityLock=Lock-Node $r26Node
        try { if ($process.ExecutablePath -ne $identityLock.PathName) { throw 'Canonical proxy process mismatch' } } finally { $identityLock.Dispose() }
    }
    return $process
}
function Assert-Single {
    $process=Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$r26Single.pid)"
    if (!$process -or $process.ExecutablePath -ne $r26Single.executable -or (Get-Process -Id $r26Single.pid).StartTime.ToUniversalTime().ToString('o') -ne $r26Single.startTime -or !$process.CommandLine.Contains($r26Router) -or !$process.CommandLine.Contains($r26Root) -or !$process.CommandLine.Contains('127.0.0.2:18762')) { throw 'Existing ingress ownership uncertain' }
    return $process
}
function Assert-Free([int]$port) { $probe=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Parse('127.0.0.2'),$port); try { $probe.Start() } finally { $probe.Stop() } }
function Write-HandoffEvent([string]$phase,$failure=$null) {
    $socketCode=$null;$exception=if ($failure) { $failure.Exception } else { $null }
    while ($exception) { if ($exception -is [Net.Sockets.SocketException]) { $socketCode=$exception.NativeErrorCode }; $exception=$exception.InnerException }
    $endpoints=@(Get-NetTCPConnection -LocalPort 18762 -ErrorAction SilentlyContinue | ForEach-Object { @{address=$_.LocalAddress;port=$_.LocalPort;state=$_.State.ToString();pid=$_.OwningProcess} })
    @{phase=$phase;utc=[DateTimeOffset]::UtcNow.ToString('o');runtime=$r26Runtime;ingressPid=$r26Single.pid;socketCode=$socketCode;endpoints=$endpoints} | ConvertTo-Json -Depth 5 -Compress | Add-Content -LiteralPath (Join-Path $r26Root 'multi-handoff.jsonl')
}
function Assert-NoIngressListener {
    $conflicts=@(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -eq 18762 })
    Write-HandoffEvent 'listener-observation'
    if ($conflicts.Count -ne 0) { throw 'Ingress listener conflict; no replacement permitted' }
}
function Stop-OwnedIngress {
    Assert-Single | Out-Null
    $held=Get-Process -Id $r26Single.pid -ErrorAction Stop
    try {
        # Force a retained native handle before the second identity check or termination.
        $heldHandle=$held.Handle
        if ($heldHandle -eq [IntPtr]::Zero -or $held.StartTime.ToUniversalTime().ToString('o') -ne $r26Single.startTime) { throw 'Retained ingress process identity mismatch' }
        Assert-Single | Out-Null
        Write-HandoffEvent 'termination-request'
        Stop-Process -InputObject $held -ErrorAction Stop
        if (!$held.WaitForExit(10000) -or !$held.HasExited) { throw 'Owned ingress termination timeout; proxy forbidden' }
        Write-HandoffEvent 'termination-confirmed'
    } finally { $held.Dispose() }
    Assert-NoIngressListener
}
function Start-Owned([int]$port,[bool]$proxy=$false) {
    if ($proxy) { if ($port -ne 18762) { throw 'Unexpected proxy port' }; Assert-NoIngressListener } else { Assert-Free $port }
    $stamp=[guid]::NewGuid().ToString('N');$script=if ($proxy) { $r26Proxy } else { $r26Router };$exe=if ($proxy) { $r26Node } else { $r26Php }
    $arguments=if ($proxy) { @("`"$r26Proxy`"",$r26Runtime) } else { $r26Options+@('-S',"127.0.0.2:$port",'-t',"`"$(Join-Path $r26Root 'empty-public')`"","`"$r26Router`"") }
    $saved=$env:XLIPA_STAGING_RUN
    try { $env:XLIPA_STAGING_RUN=$r26Runtime; $process=Start-Process -FilePath $exe -ArgumentList $arguments -WindowStyle Hidden -PassThru -RedirectStandardInput (Join-Path $r26Root 'multi-empty-input.txt') -RedirectStandardOutput (Join-Path $r26Root "multi-$port-$stamp.log") -RedirectStandardError (Join-Path $r26Root "multi-$port-$stamp-error.log") } finally { $env:XLIPA_STAGING_RUN=$saved }
    return @{runtime=$r26Runtime;pid=$process.Id;startTime=$process.StartTime.ToUniversalTime().ToString('o');executable=[IO.Path]::GetFullPath($exe);script=$script;port=$port;stamp=$stamp}
}
function Save-State($value) { $value | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $r26StatePath }
function Check-Binds($records) {
    foreach ($record in $records) { Assert-Process $record | Out-Null; $sockets=@(Get-NetTCPConnection -State Listen -OwningProcess $record.pid -ErrorAction SilentlyContinue); if ($sockets.Count -ne 1 -or $sockets[0].LocalAddress -ne '127.0.0.2' -or $sockets[0].LocalPort -ne $record.port) { throw 'Owned process has unexpected listener' } }
}
function Check-Workers($records) {
    if (@($records).Count -ne 4) { throw 'Expected exactly four owned workers' }
    Check-Binds $records
    foreach ($record in $records) {
        $worker=Assert-Process $record
        if ($worker.ExecutablePath -ne [IO.Path]::GetFullPath($r26Php) -or !$worker.CommandLine.Contains("127.0.0.2:$($record.port)") -or !$worker.CommandLine.Contains((Join-Path $r26Root 'empty-public'))) { throw 'Worker launch target mismatch' }
        foreach ($option in $r26Options) { if (!$worker.CommandLine.Contains($option)) { throw 'Worker PHP restriction missing' } }
        $health=Invoke-RestMethod -Uri "http://127.0.0.2:$($record.port)/staging/status" -Headers @{Host='127.0.0.2:18762'} -Proxy $null -TimeoutSec 5
        if ($health.runtime -ne $r26Runtime -or $health.sapi -ne 'cli-server' -or $health.console -or $health.testing) { throw 'Worker rejected unchanged staging boundary' }
        $hostDenied=$false
        try { Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.2:$($record.port)/staging/status" -Headers @{Host='localhost:18762'} -Proxy $null -TimeoutSec 5 | Out-Null } catch { if ($_.Exception.Response -and [int]$_.Exception.Response.StatusCode -eq 503) { $hostDenied=$true } else { throw } }
        if (!$hostDenied) { throw 'Worker accepted noncanonical Host' }
        Write-Output "Verified owned worker $($record.pid) at 127.0.0.2:$($record.port)."
    }
}
function Assert-RecoveryVacant {
    if (!$r26State -or $r26State.mode -ne 'failed' -or $r26State.runtime -ne $r26Runtime) { throw 'Recovery requires matching failed topology' }
    foreach ($record in (@($r26Single)+@($r26State.workers)+@($r26State.proxy))) {
        if ($null -eq $record) { continue }
        if (!$record.pid -or (Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$record.pid)")) { throw 'Recorded recovery process is present or ambiguous' }
    }
    $conflicts=@(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -in 18762..18766 })
    if ($conflicts.Count) { throw 'Recovery listener conflict' }
    $unrecorded=@(Get-CimInstance Win32_Process -Filter "Name='php.exe' OR Name='node.exe'" | Where-Object { $_.CommandLine -and $_.CommandLine.Contains($r26Runtime) })
    if ($unrecorded.Count) { throw 'Unrecorded generation process prevents recovery' }
}
function Recover-AbsentIngress {
    Assert-RecoveryVacant
    foreach ($target in @($r26Php,$r26Router,(Join-Path $r26Root 'empty-public'),$r26SinglePath,$r26StatePath)) { Assert-Plain $target }
    $recoveryLock=[IO.File]::Open((Join-Path $r26Root 'multi-recovery.lock'),[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    $candidate=$null
    try {
        $stamp=[guid]::NewGuid().ToString('N')
        $serverHash=(Get-FileHash -LiteralPath $r26SinglePath -Algorithm SHA256).Hash
        $topologyHash=(Get-FileHash -LiteralPath $r26StatePath -Algorithm SHA256).Hash
        Copy-Item -LiteralPath $r26SinglePath -Destination (Join-Path $r26Root "multi-recovery-$stamp-server-before.json")
        Copy-Item -LiteralPath $r26StatePath -Destination (Join-Path $r26Root "multi-recovery-$stamp-topology-before.json")
        Assert-RecoveryVacant
        $candidate=Start-Owned 18762
        $candidate.runtime=$r26Runtime
        $r26Single=$candidate
        Assert-Single | Out-Null
        Check-Binds @($candidate)
        $recoveredProcess=Assert-Process $candidate
        foreach ($option in $r26Options) { if (!$recoveredProcess.CommandLine.Contains($option)) { throw 'Recovered PHP restriction missing' } }
        $health=Invoke-RestMethod -Uri 'http://127.0.0.2:18762/staging/status' -Proxy $null -TimeoutSec 5
        if ($health.runtime -ne $r26Runtime -or $health.sapi -ne 'cli-server' -or $health.console -or $health.testing -or !$health.schema_ready) { throw 'Recovered ingress failed signed health admission' }
        & $r26Php @r26Options (Join-Path $PSScriptRoot 'staging-control.php') financial-status $r26Runtime | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Recovered signed authority rejected' }
        if ((Get-FileHash -LiteralPath $r26SinglePath -Algorithm SHA256).Hash -ne $serverHash -or (Get-FileHash -LiteralPath $r26StatePath -Algorithm SHA256).Hash -ne $topologyHash) { throw 'Recovery registry conflict' }
        $candidate | ConvertTo-Json | Set-Content -LiteralPath $r26SinglePath
        Save-State @{runtime=$r26Runtime;mode='single';workers=@();proxy=$null;recovery=$stamp}
        @{status='PASS';runtime=$r26Runtime;process=$candidate;health=$health;previousServerHash=$serverHash;previousTopologyHash=$topologyHash} | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $r26Root "multi-recovery-$stamp-result.json")
        Write-Output "Verified recovered owned ingress $($candidate.pid); runtime $r26Runtime."
    } catch {
        $recoveryFailure=$_
        if ($candidate) { try { Assert-Process $candidate | Out-Null; $owned=Get-Process -Id $candidate.pid; $null=$owned.Handle; Stop-Process -InputObject $owned; if (!$owned.WaitForExit(10000)) { throw 'Recovery cleanup timeout' }; $owned.Dispose() } catch { Write-Warning 'Recovery cleanup ownership or exit uncertain; retained for review.' } }
        throw $recoveryFailure
    } finally { $recoveryLock.Dispose() }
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
if ($Operation -eq 'RecoverAbsentIngress') { Recover-AbsentIngress; exit }
if ($Operation -eq 'Workers') {
    if ($r26State -and $r26State.mode -ne 'single') { throw 'Topology must be a known single server' }
    Assert-Single | Out-Null
    $listeners=@(Get-NetTCPConnection -State Listen -LocalPort 18762); if ($listeners.Count -ne 1 -or $listeners[0].OwningProcess -ne $r26Single.pid -or $listeners[0].LocalAddress -ne '127.0.0.2') { throw 'Ingress listener ownership mismatch' }
    foreach ($port in 18763..18766) { Assert-Free $port }
    foreach ($ownedPath in @($r26Php,$r26Node,$r26Router,$r26Proxy,(Join-Path $r26Root 'empty-public'))) { Assert-Plain $ownedPath }
    $nodeLaunchLock=Lock-Node $r26Node
    $r26State=@{runtime=$r26Runtime;mode='starting';workers=@();proxy=$null}
    $ingressReleased=$false
    try {
        Save-State $r26State
        foreach ($port in 18763..18766) { $r26State.workers+=Start-Owned $port;Save-State $r26State }
        Start-Sleep -Milliseconds 500
        Check-Workers $r26State.workers
        # Revalidate authority and the still-running ingress immediately before handoff.
        & $r26Php @r26Options (Join-Path $PSScriptRoot 'staging-control.php') financial-status $r26Runtime | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Signed authority rejected before ingress handoff' }
        Assert-Single | Out-Null
        Check-Binds @(@{pid=$r26Single.pid;executable=$r26Single.executable;startTime=$r26Single.startTime;script=$r26Router;port=18762})
        $ingressReleased=$true
        Stop-OwnedIngress
        $r26State.proxy=Start-Owned 18762 $true;Save-State $r26State
        Start-Sleep -Milliseconds 500
        Check-Binds (@($r26State.proxy)+@($r26State.workers))
        Write-HandoffEvent 'proxy-bind-verified'
        $r26State.mode='workers';Save-State $r26State
    } catch {
        $startupFailure=$_
        try { Write-HandoffEvent 'handoff-failed' $startupFailure } catch { Write-Warning 'Handoff diagnostics unavailable; preserving ownership-checked cleanup.' }
        $cleanupUncertain=$false
        foreach ($record in (@($r26State.proxy)+@($r26State.workers))) {
            if ($null -eq $record) { continue }
            try { Assert-Process $record | Out-Null; Stop-Process -Id $record.pid } catch { $cleanupUncertain=$true; Write-Warning "Owned startup cleanup unconfirmed for PID $($record.pid); retained for review." }
        }
        $r26State.mode=if ($cleanupUncertain -or $ingressReleased) { 'failed' } else { 'single' }
        Save-State $r26State
        throw $startupFailure
    } finally { $nodeLaunchLock.Dispose() }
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
