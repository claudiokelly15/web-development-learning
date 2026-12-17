# Create a private, disposable application copy. Never import runtime state.
[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$source = Split-Path -Parent $PSScriptRoot
$local = [Environment]::GetFolderPath('LocalApplicationData')
if (!$local -or $local -match 'OneDrive' -or $local -notmatch '^[A-Za-z]:\\') { throw 'Local storage required' }
function Assert-LocalPlain([string]$Path) {
    while ($Path) {
        if ((Get-Item -LiteralPath $Path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Alias denied' }
        $Path = Split-Path -Parent $Path
    }
}
Assert-LocalPlain $local
Assert-LocalPlain $source
$target = Join-Path $local ('XLipaLab-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $target | Out-Null
$sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
& icacls.exe $target '/inheritance:r' '/grant:r' "*${sid}:(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Private ACL required' }
foreach ($rule in (Get-Acl -LiteralPath $target).Access) {
    if ($rule.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value -notin @($sid,'S-1-5-18')) { throw 'Unexpected access' }
}
foreach ($dir in 'app','config','routes','resources/views','database/migrations','database/activation','public/assets','vendor') {
    $from = Join-Path $source "backend/$dir"
    Assert-LocalPlain $from
    if (Get-ChildItem -LiteralPath $from -Recurse -Force -Attributes ReparsePoint) { throw "Alias under $dir" }
    & robocopy.exe $from (Join-Path $target "backend/$dir") /E /XJ /R:0 /W:0 /COPY:DAT /XD .git /XF '.env*' '*.sqlite*' '*.pem' '*.key' 'auth.json' | Out-Null
    if ($LASTEXITCODE -gt 1) { throw "Incomplete copy of $dir" }
}
foreach ($dir in 'backend/bootstrap/cache','scripts/.staging','.recovery') {
    New-Item -ItemType Directory -Path (Join-Path $target $dir) | Out-Null
}
$files = @('backend/bootstrap/app.php','backend/bootstrap/providers.php','backend/composer.json','backend/composer.lock')
foreach ($name in 'staging-router.php','staging-control.php','financial-control.php','funds-control.php','p10-control.php','r26-four-worker-proxy.cjs','Start-R27-Ingress.ps1','R26-Four-Worker.ps1','r27-acceptance-fixtures.php','Test-R27-Acceptance.cjs','Test-P10-Browser.cjs') {
    $files += "scripts/$name"
}
foreach ($file in $files) {
    $from = Join-Path $source $file
    Assert-LocalPlain $from
    Copy-Item -LiteralPath $from -Destination (Join-Path $target $file)
}
$php = "$env:USERPROFILE/.config/herd/bin/php85/php.exe"
$options = @('-d','auto_prepend_file=','-d','auto_append_file=','-d','allow_url_fopen=0','-d','allow_url_include=0','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_create,socket_connect,socket_sendto,socket_sendmsg,mail,exec,shell_exec,system,passthru,popen,proc_open')
$hashes = foreach ($base in $source,$target) {
    Push-Location -LiteralPath $base
    try {
        $hash = & $php @options -r "require 'backend/vendor/autoload.php'; echo App\Staging\StagingIdentity::release();"
        if ($LASTEXITCODE -ne 0 -or $hash -cnotmatch '^[a-f0-9]{64}$') { throw 'Invalid release' }
        $hash
    } finally { Pop-Location }
}
if ($hashes.Count -ne 2 -or $hashes[0] -cne $hashes[1]) { throw 'Release mismatch' }
[pscustomobject]@{root=$target;release=$hashes[0]} | ConvertTo-Json -Compress
