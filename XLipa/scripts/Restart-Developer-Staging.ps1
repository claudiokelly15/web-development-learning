[CmdletBinding()]
param(
    [ValidatePattern('^r26-[a-z0-9-]+\.json$')][string]$EvidenceFile = 'r26-process-restart.json'
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$r26Anchor = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '.staging'))
$r26StatePath = Join-Path $r26Anchor 'server.json'
$r26State = Get-Content -LiteralPath $r26StatePath -Raw | ConvertFrom-Json
if ($r26State.runtime -notmatch '^run-[a-f0-9]{32}$') { throw 'Invalid owned runtime.' }
$r26Root = [IO.Path]::GetFullPath((Join-Path $r26Anchor $r26State.runtime))
if ((Split-Path -Parent $r26Root) -ne $r26Anchor) { throw 'Restart target escapes owned anchor.' }
$r26Cursor = $r26Root
while ($r26Cursor) {
    $r26Item = Get-Item -LiteralPath $r26Cursor -Force
    if (($r26Item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Restart alias denied.' }
    $r26Cursor = Split-Path -Parent $r26Cursor
}
$r26Owner = Get-Content -LiteralPath (Join-Path $r26Root 'owner.json') -Raw | ConvertFrom-Json
if ($r26Owner.runtime -ne $r26State.runtime -or $r26Owner.generation -ne $r26State.runtime -or $r26Owner.namespace -ne 'xlipa-fictional-r21') { throw 'Restart ownership mismatch.' }
$r26Router = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'staging-router.php'))
$r26Process = Get-CimInstance Win32_Process -Filter "ProcessId=$([int]$r26State.pid)"
if (!$r26Process -or $r26Process.ExecutablePath -ne $r26State.executable -or !$r26Process.CommandLine.Contains($r26Router) -or !$r26Process.CommandLine.Contains($r26Root) -or (Get-Process -Id $r26State.pid).StartTime.ToUniversalTime().ToString('o') -ne $r26State.startTime) { throw 'Restart process ownership uncertain.' }
if (Test-Path -LiteralPath (Join-Path $r26Root 'retired')) { throw 'Retired generation cannot restart.' }
$r26Php = $r26State.executable
$r26Options = @('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
& $r26Php @r26Options (Join-Path $PSScriptRoot 'staging-control.php') developer-status $r26State.runtime | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Signed developer runtime verification failed before restart.' }
$r26OldPid = $r26State.pid
Stop-Process -Id $r26State.pid
$r26PreviousRun = $env:XLIPA_STAGING_RUN
try {
    $env:XLIPA_STAGING_RUN = $r26State.runtime
    $r26Arguments = $r26Options + @('-S','127.0.0.2:18762','-t',"`"$(Join-Path $r26Root 'empty-public')`"","`"$r26Router`"")
    $r26New = Start-Process -FilePath $r26Php -ArgumentList $r26Arguments -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $r26Root 'r26-restart-server.log') -RedirectStandardError (Join-Path $r26Root 'r26-restart-server-error.log')
    @{runtime=$r26State.runtime;pid=$r26New.Id;startTime=$r26New.StartTime.ToUniversalTime().ToString('o');executable=$r26Php} | ConvertTo-Json | Set-Content -LiteralPath $r26StatePath
    $r26Ready = $false
    for ($r26Attempt=0; $r26Attempt -lt 30; $r26Attempt++) {
        Start-Sleep -Milliseconds 200
        try {
            $r26Health = Invoke-RestMethod -Uri 'http://127.0.0.2:18762/staging/status' -Proxy $null -TimeoutSec 2
            if ($r26Health.runtime -eq $r26State.runtime -and $r26Health.sapi -eq 'cli-server') { $r26Ready = $true; break }
        } catch { }
    }
    if (!$r26Ready) { throw 'Owned restart health failed; retain process and evidence for inspection.' }
    @{runtime=$r26State.runtime;oldPid=$r26OldPid;newPid=$r26New.Id;sameGeneration=$true;health=$r26Health} | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $PSScriptRoot "../.recovery/$EvidenceFile")
    Write-Output 'Owned fictional developer generation restarted with egress disabled.'
} finally { $env:XLIPA_STAGING_RUN = $r26PreviousRun }
