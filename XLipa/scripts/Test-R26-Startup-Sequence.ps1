$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$tokens=$null;$parseErrors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot 'R26-Four-Worker.ps1'),[ref]$tokens,[ref]$parseErrors)
if ($parseErrors.Count) { throw 'Launcher syntax failed' }
foreach ($functionName in @('Assert-Plain','Initialize-NodeLock','Lock-Node')) {
    $definition=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $functionName},$true)
    . ([scriptblock]::Create($definition.Extent.Text))
}
$r26NodeHash='14319838B3F355E0398C13569A90270BCE4FC68F25189F58C59B03DADAE0E6D5'
$approvedNode='C:/Users/hp/.config/herd/bin/nvm/v26.13.0/node.exe'
$approvedLock=Lock-Node $approvedNode
try {
    if ($approvedLock.Hash() -cne $r26NodeHash) { throw 'Pinned acceptance failed' }
    [pscustomobject]@{scenario='pinned-node-hash-version-signature';status='PASS';sha256=$approvedLock.Hash()} | ConvertTo-Json -Compress
    $unexpectedDenied=$false
    try { Lock-Node 'C:/Program Files/nodejs/node.exe' | Out-Null } catch { $unexpectedDenied=$true }
    if (!$unexpectedDenied) { throw 'Unexpected alias path accepted' }
    $expectedHash=$r26NodeHash;$r26NodeHash='0'*64;$incorrectDenied=$false
    try { Lock-Node $approvedNode | Out-Null } catch { $incorrectDenied=$true } finally { $r26NodeHash=$expectedHash }
    if (!$incorrectDenied) { throw 'Wrong hash accepted' }
    [pscustomobject]@{scenario='unexpected-path-and-wrong-hash';status='PASS'} | ConvertTo-Json -Compress
    $fixtureDirectory=Join-Path (Split-Path -Parent $PSScriptRoot) ('.recovery/node-lock-'+[guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $fixtureDirectory | Out-Null
    $fixtureFile=Join-Path $fixtureDirectory 'fixture.exe';$fixtureRename=Join-Path $fixtureDirectory 'renamed.exe';$directoryRename=$fixtureDirectory+'-renamed'
    [IO.File]::WriteAllText($fixtureFile,'disposable substitution fixture')
    $fixtureLock=[R26ExecutableLock]::new($fixtureFile)
    try {
        foreach ($attempt in @('replace','rename-file','rename-directory')) {
            $blocked=$false
            try {
                switch ($attempt) {
                    'replace' { [IO.File]::WriteAllText($fixtureFile,'replacement') }
                    'rename-file' { [IO.File]::Move($fixtureFile,$fixtureRename) }
                    'rename-directory' { [IO.Directory]::Move($fixtureDirectory,$directoryRename) }
                }
            } catch [IO.IOException] { $blocked=$true } catch [UnauthorizedAccessException] { $blocked=$true }
            if (!$blocked) { throw "Substitution was not blocked: $attempt" }
            [pscustomobject]@{scenario=('locked-'+$attempt);status='PASS'} | ConvertTo-Json -Compress
        }
    } finally { $fixtureLock.Dispose() }
    [IO.File]::Move($fixtureFile,$fixtureRename)
    [IO.File]::Move($fixtureRename,$fixtureFile)
    $fixtureLink=Join-Path $fixtureDirectory 'linked-directory'
    New-Item -ItemType Junction -Path $fixtureLink -Target $fixtureDirectory | Out-Null
    $linkDenied=$false
    try { $unexpectedLock=[R26ExecutableLock]::new((Join-Path $fixtureLink 'fixture.exe'));$unexpectedLock.Dispose() } catch { $linkDenied=$true }
    if (!$linkDenied) { throw 'Fixture junction accepted' }
    $symbolicDenied=$false
    try { $unexpectedLock=[R26ExecutableLock]::new('C:/Program Files/nodejs/node.exe');$unexpectedLock.Dispose() } catch { $symbolicDenied=$true }
    if (!$symbolicDenied) { throw 'Existing symbolic link accepted' }
    [pscustomobject]@{scenario='fixture-junction-existing-symlink-rejected-and-lock-release';status='PASS';fixture=$fixtureDirectory} | ConvertTo-Json -Compress
    # Only a bounded, listener-free identity probe; never starts staging or the proxy.
    $probe=Start-Process -FilePath $approvedNode -ArgumentList @('-e','"setTimeout(()=>{},3000)"') -WindowStyle Hidden -PassThru
    $probeStart=$probe.StartTime.ToUniversalTime().ToString('o')
    try {
        $probeIdentity=Get-CimInstance Win32_Process -Filter "ProcessId=$($probe.Id)"
        if (!$probeIdentity -or $probeIdentity.ExecutablePath -ne $approvedLock.PathName -or $probe.StartTime.ToUniversalTime().ToString('o') -ne $probeStart) { throw 'Locked process identity mismatch' }
        [pscustomobject]@{scenario='launch-and-process-identity-under-lock';status='PASS';pid=$probe.Id;executable=$probeIdentity.ExecutablePath} | ConvertTo-Json -Compress
        $probe.WaitForExit(5000) | Out-Null
        if (!$probe.HasExited -or $probe.ExitCode -ne 0) { throw 'Bounded identity probe did not exit cleanly' }
    } finally {
        if (!$probe.HasExited) {
            $cleanupIdentity=Get-CimInstance Win32_Process -Filter "ProcessId=$($probe.Id)"
            if ($cleanupIdentity -and $cleanupIdentity.ExecutablePath -eq $approvedLock.PathName -and (Get-Process -Id $probe.Id).StartTime.ToUniversalTime().ToString('o') -eq $probeStart) { Stop-Process -Id $probe.Id }
        }
    }
} finally { $approvedLock.Dispose() }
$identityDefinition=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Assert-Process'},$true)
. ([scriptblock]::Create($identityDefinition.Extent.Text))
$r26Runtime='run-identity-fixture';$r26Proxy='fixture-proxy';$r26Node=$approvedNode
$identityTime=[datetime]::UtcNow
function Get-CimInstance { param($ClassName,$Filter) [pscustomobject]@{ExecutablePath='C:\unexpected\node.exe';CommandLine='fixture-proxy run-identity-fixture'} }
function Get-Process { param($Id) [pscustomobject]@{StartTime=$identityTime} }
$unexpectedProcessDenied=$false
try { Assert-Process @{pid=123;executable=[IO.Path]::GetFullPath($approvedNode);startTime=$identityTime.ToUniversalTime().ToString('o');script=$r26Proxy} | Out-Null } catch { $unexpectedProcessDenied=$true }
if (!$unexpectedProcessDenied) { throw 'Unexpected process executable accepted' }
Remove-Item Function:Get-CimInstance,Function:Get-Process
[pscustomobject]@{scenario='unexpected-process-identity-rejected-without-termination';status='PASS'} | ConvertTo-Json -Compress
foreach ($handoffFunction in @('Stop-OwnedIngress','Assert-NoIngressListener','Start-Owned')) {
    $handoffDefinition=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $handoffFunction},$true)
    . ([scriptblock]::Create($handoffDefinition.Extent.Text))
}
foreach ($handoffScenario in @('exit-success','delayed-exit','exit-timeout','identity-mismatch','pid-reuse','exact-listener','wildcard-listener','bind-denied')) {
    $handoffEvents=[Collections.Generic.List[string]]::new();$identityChecks=0
    $r26Single=@{pid=10;startTime=$identityTime.ToUniversalTime().ToString('o')}
    $fakeHeld=[pscustomobject]@{Id=10;Handle=[IntPtr]123;StartTime=$identityTime;HasExited=$false}
    $fakeHeld | Add-Member ScriptMethod WaitForExit {
        param($milliseconds)
        if ($milliseconds -ne 10000) { throw 'Unexpected wait bound' }
        $handoffEvents.Add('wait-exact-handle')
        if ($handoffScenario -eq 'delayed-exit') { $handoffEvents.Add('delayed-exit-observed') }
        $this.HasExited=$handoffScenario -ne 'exit-timeout'
        return $this.HasExited
    }
    $fakeHeld | Add-Member ScriptMethod Dispose { $handoffEvents.Add('handle-disposed') }
    function Assert-Single {
        $script:identityChecks++
        if ($handoffScenario -eq 'identity-mismatch' -or ($handoffScenario -eq 'pid-reuse' -and $script:identityChecks -ge 2)) { throw 'Fixture identity mismatch' }
    }
    function Get-Process { param($Id) $fakeHeld }
    function Stop-Process { param($InputObject,$ErrorAction) if (![object]::ReferenceEquals($InputObject,$fakeHeld)) { throw 'Termination did not use retained object' };$handoffEvents.Add('terminate-verified-handle') }
    function Write-HandoffEvent { param($phase,$failure=$null) $handoffEvents.Add($phase) }
    function Get-NetTCPConnection {
        param($State,$ErrorAction)
        if ($handoffScenario -in @('exact-listener','wildcard-listener')) { [pscustomobject]@{LocalPort=18762;LocalAddress=if ($handoffScenario -eq 'exact-listener') {'127.0.0.2'} else {'0.0.0.0'};OwningProcess=999} }
    }
    $handoffDenied=$false
    try { Stop-OwnedIngress } catch { $handoffDenied=$true }
    $expectedDenial=$handoffScenario -in @('exit-timeout','identity-mismatch','pid-reuse','exact-listener','wildcard-listener')
    if ($handoffDenied -ne $expectedDenial) { throw "Incorrect handoff result: $handoffScenario" }
    if ($handoffScenario -in @('identity-mismatch','pid-reuse') -and $handoffEvents.Contains('terminate-verified-handle')) { throw 'Identity failure terminated a process' }
    if ($handoffScenario -eq 'exit-timeout' -and $handoffEvents.Contains('termination-confirmed')) { throw 'Timeout accepted' }
    if (!$expectedDenial -and $handoffEvents.IndexOf('wait-exact-handle') -gt $handoffEvents.IndexOf('termination-confirmed')) { throw 'Exit accepted before wait' }
    if ($handoffScenario -eq 'bind-denied') {
        function Assert-Free { param($port) throw 'Forbidden active ingress probe' }
        function Start-Process { throw [Net.Sockets.SocketException]::new(10048) }
        $r26Proxy='fixture-proxy';$r26Node='fixture-node';$r26Root='C:/fixture';$r26Runtime='fixture-runtime'
        $actualBindDenied=$false
        try { Start-Owned 18762 $true | Out-Null } catch { if ($_.Exception -is [Net.Sockets.SocketException] -or $_.Exception.InnerException -is [Net.Sockets.SocketException]) { $actualBindDenied=$true } }
        if (!$actualBindDenied) { throw 'Actual bind failure was not preserved' }
        Remove-Item Function:Start-Process,Function:Assert-Free
    }
    [pscustomobject]@{scenario=$handoffScenario;status='PASS';events=@($handoffEvents);unrelatedProcessTerminated=$false} | ConvertTo-Json -Compress
}
Remove-Item Function:Get-Process,Function:Stop-Process,Function:Get-NetTCPConnection
$branch=$ast.Find({param($node) $node -is [Management.Automation.Language.IfStatementAst] -and $node.Extent.Text.StartsWith("if (`$Operation -eq 'Workers')")},$true)
if (!$branch) { throw 'Startup branch missing' }
$body=$branch.Clauses[0].Item2.Extent.Text
$startup=[scriptblock]::Create($body.Substring(1,$body.Length-2))
# Execute the actual startup branch with all process, network, filesystem and PHP calls replaced.
foreach ($scenario in @('success','worker-start','worker-health','handoff-authority','proxy-start','proxy-bind','uncertain-cleanup')) {
    $events=[Collections.Generic.List[string]]::new()
    $r26State=$null;$r26Runtime='run-test';$r26Root='C:/fixture';$r26Php='Invoke-FixturePhp';$r26Node='fixture-node';$r26Router='fixture-router';$r26Proxy='fixture-proxy';$PSScriptRootForTest=$PSScriptRoot
    $r26Options=@();$r26Single=@{pid=10;executable='fixture-php';startTime='fixture'};$LASTEXITCODE=0
    function Assert-Single { $events.Add('single-owned') }
    function Get-NetTCPConnection { [pscustomobject]@{OwningProcess=10;LocalAddress='127.0.0.2'} }
    function Assert-Free { param($port) }
    function Write-HandoffEvent { param($phase,$failure=$null) $events.Add("diagnostic-$phase") }
    function Stop-OwnedIngress { $events.Add('stop-10');$events.Add('exit-confirmed') }
    function Assert-Plain { param($target) }
    function Lock-Node { param($candidate) [IO.MemoryStream]::new() }
    function Join-Path { param($Path,$ChildPath) 'fixture-path' }
    function Save-State { param($value) }
    function Start-Sleep { param($Milliseconds) }
    function Start-Owned {
        param($port,$proxy=$false)
        $events.Add("start-$port")
        if ($scenario -eq 'worker-start' -and $port -eq 18764) { throw 'fixture start failure' }
        if ($scenario -eq 'proxy-start' -and $port -eq 18762) { throw 'fixture proxy launch failure' }
        @{pid=$port;port=$port}
    }
    function Check-Workers {
        param($records)
        if (@($records).Count -ne 4) { throw 'Incorrect worker count' }
        $events.Add('workers-verified')
        if ($scenario -in @('worker-health','uncertain-cleanup')) { throw 'fixture health failure' }
    }
    function Invoke-FixturePhp { $events.Add('authority');$global:LASTEXITCODE=if ($scenario -eq 'handoff-authority') { 1 } else { 0 } }
    function Check-Binds { param($records) $events.Add('binds');if ($scenario -eq 'proxy-bind' -and @($records).Count -eq 5) { throw 'fixture proxy failure' } }
    function Stop-Process { param($Id) $events.Add("stop-$Id") }
    function Assert-Process { param($record) $events.Add("owned-$($record.pid)");if ($scenario -eq 'uncertain-cleanup' -and $record.pid -eq 18764) { throw 'fixture uncertain identity' } }
    $failed=$false
    try { . $startup } catch { $failed=$true; if ($scenario -eq 'success') { throw } }
    if ($scenario -eq 'success') {
        if ($failed -or $r26State.mode -ne 'workers' -or $events.IndexOf('workers-verified') -gt $events.IndexOf('stop-10') -or $events.IndexOf('stop-10') -gt $events.IndexOf('start-18762')) { throw 'Startup order failed' }
    } else {
        if (!$failed) { throw 'Failure was swallowed' }
        if ($scenario -notin @('proxy-start','proxy-bind') -and ($events.Contains('start-18762') -or $events.Contains('stop-10'))) { throw 'Failed worker released ingress or started proxy' }
        foreach ($workerPort in 18763..18766) {
            if ($events.Contains("start-$workerPort") -and !($scenario -eq 'worker-start' -and $workerPort -eq 18764) -and !($scenario -eq 'uncertain-cleanup' -and $workerPort -eq 18764) -and !$events.Contains("stop-$workerPort")) { throw 'Owned worker was not cleaned up' }
        }
        if ($scenario -eq 'uncertain-cleanup' -and ($events.Contains('stop-18764') -or $r26State.mode -ne 'failed')) { throw 'Uncertain process was stopped or forgotten' }
    }
    [pscustomobject]@{scenario=$scenario;status='PASS';events=@($events)} | ConvertTo-Json -Compress
}
Remove-Item Function:Join-Path
foreach ($recoveryFunction in @('Assert-RecoveryVacant','Recover-AbsentIngress')) {
    $recoveryDefinition=$ast.Find({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $recoveryFunction},$true)
    . ([scriptblock]::Create($recoveryDefinition.Extent.Text))
}
foreach ($recoveryScenario in @('vacant','live-ingress','reused-worker-pid','live-proxy','listener','unrecorded-process','wrong-mode')) {
    $r26Runtime='run-recovery-fixture';$r26Single=@{pid=10};$r26State=@{runtime=$r26Runtime;mode='failed';workers=@(@{pid=20});proxy=@{pid=30}}
    if ($recoveryScenario -eq 'wrong-mode') { $r26State.mode='workers' }
    function Get-CimInstance {
        param($ClassName,$Filter)
        if (($recoveryScenario -eq 'live-ingress' -and $Filter -eq 'ProcessId=10') -or ($recoveryScenario -eq 'reused-worker-pid' -and $Filter -eq 'ProcessId=20') -or ($recoveryScenario -eq 'live-proxy' -and $Filter -eq 'ProcessId=30')) { [pscustomobject]@{CommandLine='unrelated process'} }
        if ($recoveryScenario -eq 'unrecorded-process' -and $Filter.StartsWith('Name=')) { [pscustomobject]@{CommandLine=$r26Runtime} }
    }
    function Get-NetTCPConnection { if ($recoveryScenario -eq 'listener') { [pscustomobject]@{LocalPort=18762} } }
    $recoveryDenied=$false
    try { Assert-RecoveryVacant } catch { $recoveryDenied=$true }
    if ($recoveryDenied -ne ($recoveryScenario -ne 'vacant')) { throw 'Recovery vacancy assertion failed' }
    [pscustomobject]@{scenario=('recovery-'+$recoveryScenario);status='PASS';processesTerminated=0} | ConvertTo-Json -Compress
}
foreach ($recoveryScenario in @('success','launch-failure','health-failure','authority-failure','registry-conflict','identity-mismatch')) {
    function Join-Path { param($Path,$ChildPath) if (!$Path) { 'fixture-control.php' } else { Microsoft.PowerShell.Management\Join-Path $Path $ChildPath } }
    $recoveryEvents=[Collections.Generic.List[string]]::new()
    $r26Root=Join-Path (Split-Path -Parent $PSScriptRoot) ('.recovery/recovery-fixture-'+[guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $r26Root | Out-Null
    $r26SinglePath=Join-Path $r26Root 'server.json';$r26StatePath=Join-Path $r26Root 'four-worker.json'
    [IO.File]::WriteAllText($r26SinglePath,'old-server');[IO.File]::WriteAllText($r26StatePath,'old-topology')
    $r26Options=@('fixture-safety-option');$r26Php='Invoke-RecoveryPhp';$r26Router='fixture-router';$r26Runtime='run-fixture';$LASTEXITCODE=0
    function Assert-RecoveryVacant { $recoveryEvents.Add('vacancy-verified') }
    function Assert-Plain { param($target) }
    function Start-Owned { param($port) if ($port -ne 18762) { throw 'Unexpected recovery port' };$recoveryEvents.Add('launch-single');if ($recoveryScenario -eq 'launch-failure') { throw 'Fixture launch failure' };@{pid=100;executable='fixture-php';startTime='fixture';script='fixture-router';port=18762} }
    function Assert-Single { $recoveryEvents.Add('single-verified') }
    function Check-Binds { param($records) $recoveryEvents.Add('binding-verified') }
    function Assert-Process { param($record) if ($record.pid -ne 100 -or $recoveryScenario -eq 'identity-mismatch') { throw 'Fixture identity mismatch' };[pscustomobject]@{CommandLine='fixture-safety-option'} }
    function Invoke-RestMethod { if ($recoveryScenario -eq 'health-failure') { throw 'Fixture denied health' };[pscustomobject]@{runtime=$r26Runtime;sapi='cli-server';console=$false;testing=$false;schema_ready=$true} }
    function Invoke-RecoveryPhp { $global:LASTEXITCODE=if ($recoveryScenario -eq 'authority-failure') {1} else {0};if ($recoveryScenario -eq 'registry-conflict') { [IO.File]::WriteAllText($r26StatePath,'competing-registry') } }
    function Save-State { param($value) $value | ConvertTo-Json | Set-Content -LiteralPath $r26StatePath }
    function Get-Process { param($Id) $cleanupFixture=[pscustomobject]@{Handle=[IntPtr]123};$cleanupFixture | Add-Member ScriptMethod WaitForExit {param($milliseconds) $true};$cleanupFixture | Add-Member ScriptMethod Dispose {}; $cleanupFixture }
    function Stop-Process { param($InputObject) $recoveryEvents.Add('cleanup-owned-candidate') }
    $recoveryFailed=$false
    try { Recover-AbsentIngress } catch { $recoveryFailed=$true; if ($recoveryScenario -eq 'success') { throw } }
    if ($recoveryFailed -ne ($recoveryScenario -ne 'success')) { throw "Unexpected recovery outcome: $recoveryScenario" }
    if (@(Get-ChildItem $r26Root -Filter '*-before.json').Count -ne 2) { throw 'Recovery snapshots missing' }
    if ($recoveryScenario -eq 'success') { $registered=Get-Content $r26SinglePath -Raw | ConvertFrom-Json;if ($registered.pid -ne 100 -or $registered.runtime -ne $r26Runtime) { throw 'Actual candidate not registered' } }
    elseif ((Get-Content $r26SinglePath -Raw) -ne 'old-server') { throw 'Failed recovery rewrote server registry' }
    if ($recoveryScenario -in @('launch-failure','identity-mismatch') -and $recoveryEvents.Contains('cleanup-owned-candidate')) { throw 'Unverified candidate terminated' }
    [pscustomobject]@{scenario=('recovery-'+$recoveryScenario);status='PASS';events=@($recoveryEvents)} | ConvertTo-Json -Compress
}
