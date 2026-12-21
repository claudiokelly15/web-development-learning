[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidatePattern('^XLipaLab-[a-f0-9]{32}$')][string]$Lab,
    [Parameter(Mandatory)][ValidatePattern('^run-[a-f0-9]{32}$')][string]$Runtime,
    [ValidateSet('Inspect','Merchant','Chief','Staff','Stop','Review','CheckReview')][string]$Operation='Inspect'
)
# No password output, financial grants, fixture creation or automatic restart.
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$root=Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) $Lab
$scripts=Join-Path $root 'scripts'
$anchor=Join-Path $scripts '.staging'
$run=Join-Path $anchor $Runtime
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
function Assert-ReviewPath([string]$Path) {
    $cursor=[IO.Path]::GetFullPath($Path)
    while ($cursor) {
        if ((Get-Item -LiteralPath $cursor -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Alias denied' }
        $cursor=Split-Path -Parent $cursor
    }
}
Assert-ReviewPath $run
$acl=Get-Acl -LiteralPath $root
if (!$acl.AreAccessRulesProtected -or $acl.Owner -ne $identity.Name) { throw 'Private owner required' }
foreach ($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])) {
    if ($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Value -notin @($identity.User.Value,'S-1-5-18')) { throw 'Unexpected lab access' }
}
foreach ($file in 'R26-Four-Worker.ps1','Start-R27-Ingress.ps1','staging-control.php','p10-control.php','r27-acceptance-fixtures.php','Test-R27-Acceptance.cjs','r26-four-worker-proxy.cjs') {
    $target=Join-Path $scripts $file
    Assert-ReviewPath $target
    if ((Get-FileHash $target).Hash -ne (Get-FileHash (Join-Path $PSScriptRoot $file)).Hash) { throw 'Control version mismatch' }
}
if ((Get-Content -Raw "$anchor/current.json" | ConvertFrom-Json).runtime -cne $Runtime) { throw 'Wrong generation' }
if ($Operation -eq 'Stop') {
    & "$scripts/R26-Four-Worker.ps1" -Operation Stop
    return
}
& "$scripts/Start-R27-Ingress.ps1" -Operation Inspect -Runtime $Runtime
if ($LASTEXITCODE) { throw 'Inspection failed' }
$php="$HOME/.config/herd/bin/php85/php.exe"
$options=@('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
$status=& $php @options "$scripts/staging-control.php" ingress-status $Runtime
if ($LASTEXITCODE) { throw 'Signed status denied' }
$plan=$status | ConvertFrom-Json
if ($plan.phase -cne 'p10' -or $plan.runtime -cne $Runtime -or $plan.generation -cne $Runtime -or $plan.origin -cne 'http://127.0.0.2:18762') { throw 'Wrong review scope' }
if ($Operation -in 'Review','CheckReview') {
    foreach ($actor in $plan.actors) { Assert-ReviewPath (Join-Path $run "account-$($actor.actor).json") }
    & "$HOME/.config/herd/bin/nvm/v26.13.0/node.exe" "$PSScriptRoot/OwnerReview.cjs" $Lab $Runtime $Operation
    if ($LASTEXITCODE) { throw 'Owner review closed without a complete check' }
    return
}
Write-Output "Sign in at $($plan.origin)/xlipasignin.html before $([DateTimeOffset]::FromUnixTimeSeconds($plan.expires).ToLocalTime())"
if ($Operation -eq 'Inspect') { return }
$result=& $php @options "$scripts/r27-acceptance-fixtures.php" $Runtime verify
if ($LASTEXITCODE) { throw 'Financial evidence unavailable' }
$fixture=$result | ConvertFrom-Json
$role=@{Merchant='merchant';Chief='chief_admin';Staff='admin'}[$Operation]
$actors=@($plan.actors | Where-Object { $_.role -ceq $role -and ($role -ne 'merchant' -or $_.actor -eq $fixture.actor) })
if ($actors.Count -ne 1) { throw 'Ambiguous actor' }
$actor=$actors[0]
$path=Join-Path $run "account-$($actor.actor).json"
Assert-ReviewPath $path
$account=Get-Content -Raw -LiteralPath $path | ConvertFrom-Json
if ($account.actor -ne $actor.actor -or $account.merchant -cne $actor.merchant -or $account.email -cnotmatch '^[a-z0-9-]+@example\.test$') { throw 'Identity mismatch' }
Write-Output "Private sign-in file (open locally only) $path"
if ($Operation -eq 'Staff') { Write-Output "$($plan.origin)/admin/staff"; return }
if ($Operation -eq 'Chief') { Write-Output "Chief dashboard $($plan.origin)/admin/chief" }
$merchant=$fixture.merchant
$pages=if ($Operation -eq 'Chief') {
    @{'r27.chief.reports.read'='/admin/reports'}
} else {
    @{'r27.reports.read'="/merchants/$merchant/reports";'r27.notifications.read'="/merchants/$merchant/notifications"}
}
foreach ($action in $pages.Keys) {
    $spec=([ordered]@{merchant=$merchant;action=$action;resource=$pages[$action];method='GET';input=@();ttl=300} | ConvertTo-Json -Compress).Replace('"','\"')
    & $php @options "$scripts/p10-control.php" $Runtime grant $account.email $spec | Out-Null
    if ($LASTEXITCODE) { throw 'Read grant denied' }
    Write-Output "Five-minute review link (bounded by expiry) $($plan.origin)$($pages[$action])"
}
