#
# test_box_five.ps1 - the Windows machine that holds the code runs as the fifth box (W-1025).
#
# Runs the REAL scripts/ops/fleet/box_five.ps1 on a temp app folder. docker, git and npm are stubs
# on PATH (a .bat that starts a small PowerShell stub and logs the call). The stub keeps the
# pending database changes in a small state file, so the test reads what the script really did.
# The web page /up is a local listener of the test. No Docker, no network, no real app.
#
# Cases:
#   (1) state on a current box: read only, healthy, 0 pending, interface current, the commit is the
#       code version; nothing is started, applied or built
#   (2) state with pending database changes and an old interface: not healthy (exit 1), still read only
#   (3) update: the parts start, migrate applies the pending changes, the old interface is built,
#       the app parts restart, the page answers: updated, healthy, 0 pending, interface current
#   (4) update on a current box: unchanged, no migrate, no build, no restart
#   (5) update with -Proof: the practice proof runs after the health check and its result is in the line
#   (6) a failed migrate: failed at the step migrate, exit 1, no restart
#   (7) a list of database changes that cannot be read is never "none": migrate runs
#   (9) an image older than its build files: state says old and not healthy; update builds it before
#       the parts start, and the next state says current; a failed image build stops the update
#   (10) sizes: a machine that changed after its last measurement is not healthy; update starts the
#       database, measures again before the parts start, and the limits fit; no .env stops the update
#   (11) a part that is off: named in the line, not healthy; one the memory plan switched off does not count
#   (12) a left link to the developer server makes the interface old; update removes it; the profile dev keeps it
#   (13) a second update of the same folder stops at the step lock and changes nothing
#   (8) the script never fetches, switches or resets the code
#
# Run from the repository:  powershell -NoProfile -ExecutionPolicy Bypass -File tests/deploy/test_box_five.ps1
#
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$repo = Split-Path -Parent (Split-Path -Parent $here)
$script = Join-Path $repo 'scripts\ops\fleet\box_five.ps1'
if (-not (Test-Path $script)) { Write-Host "box_five.ps1 not found at $script"; exit 2 }
$shell = (Get-Process -Id $PID).Path
$script:fails = 0
function Pass($m) { Write-Host "  PASS: $m" }
function Fail($m) { Write-Host "  FAIL: $m"; $script:fails++ }
function Eq($label, $got, $want) { if ("$got" -eq "$want") { Pass $label } else { Fail "$label (want '$want' got '$got')" } }
function Has($label, $file, $needle) { if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Pass $label } else { Fail "$label (missing: $needle)" } }
function HasNot($label, $file, $needle) { if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Fail "$label (present: $needle)" } else { Pass $label } }

$T = Join-Path ([System.IO.Path]::GetTempPath()) ('cga-five-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $T | Out-Null
$stub = @'
$name = $args[0]; $a = @($args | Select-Object -Skip 1); $full = ($a -join ' ')
Add-Content -LiteralPath $env:STUB_LOG -Value ("$name $full")
$pendingFile = Join-Path $env:STUB_DIR 'pending'
switch ($name) {
  'git' { if ($full -eq 'rev-parse HEAD') { Write-Output 'cccccccccccccccccccccccccccccccccccccccc' }; if ($full -like 'log -1*') { Write-Output '2026-12-14T10:00:00-05:00' }; exit 0 }
  'npm' {
    if ($full -eq 'run build') { $m = Join-Path (Get-Location).Path 'public\build\manifest.json'; New-Item -ItemType Directory -Force -Path (Split-Path -Parent $m) | Out-Null; Set-Content -LiteralPath $m -Value '{}' }
    exit 0
  }
  'docker' {
    if ($full -like 'info --format*') { Write-Output $(if ($env:STUB_HOST) { $env:STUB_HOST } else { '8589934592 8' }); exit 0 }
    if ($full -eq 'compose config --services') { Write-Output 'app'; Write-Output 'horizon'; Write-Output 'postgres'; exit 0 }
    if ($full -eq 'compose ps --services --status running') { foreach ($s in 'app', 'horizon', 'postgres') { if ($s -ne $env:STUB_OFF) { Write-Output $s } }; exit 0 }
    if ($full -eq 'compose images -q app') { Write-Output 'abcdef0123456789'; exit 0 }
    if ($full -like 'image inspect*') { if ($env:STUB_IMAGE_MADE) { Write-Output $env:STUB_IMAGE_MADE } else { Write-Output '2026-12-20T03:09:27.299122628Z' }; exit 0 }
    if ($full -eq 'compose build') { if ($env:STUB_BUILD_RC) { exit [int]$env:STUB_BUILD_RC }; exit 0 }
    if ($full -like '*migrate:status*') {
      if ($env:STUB_STATUS_RC) { exit [int]$env:STUB_STATUS_RC }
      $n = [int](Get-Content -Raw $pendingFile)
      Write-Output '  2026_01_01_000000_one ...... [1] Ran'
      Write-Output '  2026_09_12_231000_pending_order_index ...... [1] Ran'   # applied: its name is not its state
      for ($i = 0; $i -lt $n; $i++) { Write-Output "  2027_01_0${i}_000000_new ...... Pending" }
      exit 0
    }
    if ($full -like '*artisan migrate --force*') { if ($env:STUB_MIGRATE_RC) { exit [int]$env:STUB_MIGRATE_RC }; Set-Content -LiteralPath $pendingFile -Value '0'; exit 0 }
    if ($full -like '*node:version*') { Write-Output '{"version":"2027.1.0","commit":"cccccccccccccccccccccccccccccccccccccccc"}'; exit 0 }
    if ($full -like '*flows:prove-practice*') { Write-Output '618 steps passed'; if ($env:STUB_PROOF_RC) { exit [int]$env:STUB_PROOF_RC }; exit 0 }
    exit 0
  }
}
exit 0
'@
$bin = Join-Path $T 'bin'; New-Item -ItemType Directory -Force -Path $bin | Out-Null
Set-Content -LiteralPath (Join-Path $bin 'stub.ps1') -Value $stub
foreach ($p in @('docker', 'git', 'npm')) {
    Set-Content -LiteralPath (Join-Path $bin "$p.bat") -Value ("@echo off`r`n`"$shell`" -NoProfile -ExecutionPolicy Bypass -File `"%~dp0stub.ps1`" $p %*`r`nexit /b %ERRORLEVEL%")
}
$probe = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0); $probe.Start(); $port = $probe.LocalEndpoint.Port; $probe.Stop()
$job = Start-Job -ArgumentList $port -ScriptBlock {
    param($p)
    $l = New-Object System.Net.HttpListener; $l.Prefixes.Add("http://localhost:$p/"); $l.Start()
    while ($true) { $c = $l.GetContext(); $c.Response.StatusCode = 200; $c.Response.Close() }
}
Start-Sleep -Seconds 2

# New-App NAME PENDING INTERFACE: a temp app folder. INTERFACE: current | old | missing.
function New-App([string]$name, [int]$pending, [string]$interface) {
    $script:dir = Join-Path $T $name; $script:app = Join-Path $dir 'app'
    New-Item -ItemType Directory -Force -Path (Join-Path $app 'resources\js') | Out-Null
    Set-Content -LiteralPath (Join-Path $app 'docker-compose.yml') -Value 'services: {}'
    Set-Content -LiteralPath (Join-Path $dir 'pending') -Value "$pending"
    Set-Content -LiteralPath (Join-Path $app 'resources\js\app.js') -Value '// source'
    if ($interface -ne 'missing') {
        New-Item -ItemType Directory -Force -Path (Join-Path $app 'public\build') | Out-Null
        $m = Join-Path $app 'public\build\manifest.json'; Set-Content -LiteralPath $m -Value '{}'
        $when = if ($interface -eq 'old') { (Get-Date).AddHours(-2) } else { (Get-Date).AddHours(1) }
        (Get-Item -LiteralPath $m).LastWriteTimeUtc = $when.ToUniversalTime()
    }
    Set-Content -LiteralPath (Join-Path $app '.env') -Value "DERIVED_HOST_MB=8192`nDERIVED_HOST_CORES=8`nDERIVED_KEYS=MEM_APP`nMEM_APP=512m"
    Set-Content -LiteralPath (Join-Path $app 'get-started.ps1') -Value 'param([switch]$Rederive)
Add-Content -LiteralPath $env:STUB_LOG -Value "get-started Rederive=$Rederive"
if ($env:STUB_HOST -and $Rederive) { $mb = [math]::Floor([long]($env:STUB_HOST -split " ")[0] / 1MB); Set-Content -LiteralPath .env -Value "DERIVED_HOST_MB=$mb`nDERIVED_HOST_CORES=$(($env:STUB_HOST -split " ")[1])`nDERIVED_KEYS=MEM_APP`nMEM_APP=900m" }
exit 0'
    $script:log = Join-Path $dir 'log.txt'; Set-Content -LiteralPath $log -Value ''
    $script:out = Join-Path $dir 'out.txt'
}
function Run-Five([hashtable]$envs, [string[]]$more) {
    $keep = @{}
    $all = @{ STUB_LOG = $log; STUB_DIR = $dir; PATH = "$bin;$env:SystemRoot\System32;$env:SystemRoot"; BOX_FIVE_UP_URL = "http://localhost:$port/up"
        BOX_FIVE_WAIT = '4'; BOX_FIVE_STEP = '1'; STUB_STATUS_RC = ''; STUB_IMAGE_MADE = ''; STUB_BUILD_RC = ''; STUB_MIGRATE_RC = ''; STUB_PROOF_RC = ''; STUB_HOST = ''; STUB_OFF = '' }
    foreach ($k in $envs.Keys) { $all[$k] = $envs[$k] }
    foreach ($k in $all.Keys) { $keep[$k] = [Environment]::GetEnvironmentVariable($k); [Environment]::SetEnvironmentVariable($k, $all[$k]) }
    try {
        $argsAll = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, '-Folder', $app) + $more
        $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & $shell @argsAll *> $out
        $script:rc = $LASTEXITCODE
        $ErrorActionPreference = $prev
    } finally { foreach ($k in $keep.Keys) { [Environment]::SetEnvironmentVariable($k, $keep[$k]) } }
    $last = @(Get-Content $out | Where-Object { $_ -match '^\{.*\}$' }) | Select-Object -Last 1
    $script:j = if ($last) { $last | ConvertFrom-Json } else { $null }
    Eq 'the last line of the output is the JSON line' (@(Get-Content $out) | Select-Object -Last 1) $last
}

try {
    Write-Host '(1) state on a current box'
    New-App 'state' 0 'current'; Run-Five @{} @()
    Eq 'the state of a current box ends well' $rc 0
    Eq 'the line says: state, healthy, 0 pending, interface current' "$($j.state)|$($j.healthy)|$($j.pending)|$($j.interface)" 'state|True|0|current'
    Eq 'the code version is the commit of the folder' $j.commit 'cccccccccccccccccccccccccccccccccccccccc'
    Eq 'the version of the app is read' $j.version '2027.1.0'
    Eq 'the line names the box' $j.box 'box-five'
    foreach ($w in @('compose up', 'migrate --force', 'npm ', 'restart')) { HasNot "the state read does not call: $w" $log $w }

    Write-Host '(2) state with pending changes and an old interface'
    New-App 'behind' 3 'old'; Run-Five @{} @()
    Eq 'a box that is behind is not healthy (exit 1)' $rc 1
    Eq 'the line says: 3 pending, interface old, not healthy' "$($j.pending)|$($j.interface)|$($j.healthy)" '3|old|False'
    HasNot 'the state read applies nothing' $log 'migrate --force'

    Write-Host '(3) update'
    New-App 'update' 3 'old'; Run-Five @{} @('-Action', 'update')
    Eq 'the update ends well' $rc 0
    Eq 'the line says: updated, healthy, 0 pending, interface current' "$($j.state)|$($j.healthy)|$($j.pending)|$($j.interface)" 'updated|True|0|current'
    Has 'the parts are started' $log 'docker compose up -d'
    Has 'the database changes are applied' $log 'docker compose exec -T app php artisan migrate --force'
    Has 'the interface is built on this machine' $log 'npm run build'
    Has 'the app parts restart' $log 'docker compose restart app horizon scheduler'
    $lines = @(Get-Content $log)
    $iM = [array]::IndexOf($lines, ($lines | Where-Object { $_ -like '*migrate --force*' } | Select-Object -First 1))
    $iR = [array]::IndexOf($lines, ($lines | Where-Object { $_ -like '*compose restart*' } | Select-Object -First 1))
    if ($iM -ge 0 -and $iM -lt $iR) { Pass 'migrate runs before the restart' } else { Fail 'migrate runs before the restart' }

    Write-Host '(4) update on a current box'
    New-App 'same' 0 'current'; Run-Five @{} @('-Action', 'update')
    Eq 'the update of a current box ends well' $rc 0
    Eq 'the line says: unchanged, healthy' "$($j.state)|$($j.healthy)" 'unchanged|True'
    foreach ($w in @('migrate --force', 'npm ', 'compose restart')) { HasNot "a current box does not call: $w" $log $w }

    Write-Host '(5) update with the practice proof'
    New-App 'proof' 1 'current'; Run-Five @{} @('-Action', 'update', '-Proof')
    Eq 'the update with the proof ends well' $rc 0
    Eq 'the line says: proof passed' $j.proof 'passed'
    Has 'the practice proof runs in the app' $log 'docker compose exec -T app php artisan flows:prove-practice'
    Has 'the lines of the proof show' $out '618 steps passed'
    New-App 'proofbad' 0 'current'; Run-Five @{ STUB_PROOF_RC = '1' } @('-Action', 'update', '-Proof')
    Eq 'a proof that fails: exit 1, proof failed, not healthy' "$rc|$($j.proof)|$($j.healthy)" '1|failed|False'

    Write-Host '(6) a failed migrate'
    New-App 'badmigrate' 2 'current'; Run-Five @{ STUB_MIGRATE_RC = '1' } @('-Action', 'update')
    Eq 'a failed migrate: exit 1, failed at migrate, 2 still pending' "$rc|$($j.state)|$($j.step)|$($j.pending)" '1|failed|migrate|2'
    HasNot 'nothing restarts after a failed migrate' $log 'compose restart'

    Write-Host '(7) a list that cannot be read'
    New-App 'unknown' 0 'current'; Run-Five @{ STUB_STATUS_RC = '1' } @()
    Eq 'a list that cannot be read: pending -1, not healthy' "$rc|$($j.pending)|$($j.healthy)" '1|-1|False'

    Write-Host '(9) an image older than its build files'
    New-App 'image' 0 'current'
    New-Item -ItemType Directory -Force -Path (Join-Path $app 'docker\php') | Out-Null
    Set-Content -LiteralPath (Join-Path $app 'docker\php\Dockerfile') -Value 'FROM scratch'
    $oldImage = @{ STUB_IMAGE_MADE = '2026-08-29T03:09:27.299122628Z' }
    Run-Five $oldImage @()
    Eq 'an old image: the state says old and not healthy (exit 1)' "$rc|$($j.image)|$($j.healthy)" '1|old|False'
    HasNot 'the state read builds no image' $log 'docker compose build'
    Run-Five (@{ STUB_BUILD_RC = '1' } + $oldImage) @('-Action', 'update')
    Eq 'a failed image build stops the update at the step image' "$rc|$($j.state)|$($j.step)|$($j.image)" '1|failed|image|old'
    if (@(Get-Content $log) -contains 'docker compose up -d') { Fail 'no part starts after a failed image build' } else { Pass 'no part starts after a failed image build' }
    Run-Five $oldImage @('-Action', 'update')
    Eq 'the update builds the image and ends well' "$rc|$($j.state)|$($j.image)|$($j.healthy)" '0|updated|current|True'
    $lines = @(Get-Content $log)
    if ([array]::LastIndexOf($lines, 'docker compose build') -lt [array]::LastIndexOf($lines, 'docker compose up -d') -and $lines -contains 'docker compose build') { Pass 'the image is built before the parts start' } else { Fail 'the image is built before the parts start' }
    Set-Content -LiteralPath $log -Value ''; Run-Five $oldImage @('-Action', 'update')
    Eq 'the next update is unchanged' "$rc|$($j.state)|$($j.image)" '0|unchanged|current'
    HasNot 'the next update builds no image' $log 'docker compose build'
    Set-Content -LiteralPath (Join-Path $app 'docker\php\Dockerfile') -Value 'FROM scratch AS changed'; Run-Five $oldImage @()
    Eq 'a build file that changes again makes the image old' $j.image 'old'

    Write-Host '(10) the memory limits'
    New-App 'sizes' 0 'current'; $bigger = @{ STUB_HOST = '17179869184 12' }
    Run-Five @{} @()
    Eq 'limits that fit: current, all parts run' "$rc|$($j.sizes)|$($j.parts)|$($j.off)" '0|current|3/3|'
    Run-Five $bigger @()
    Eq 'a machine that changed is not healthy: sizes old (exit 1)' "$rc|$($j.sizes)|$($j.healthy)" '1|old|False'
    HasNot 'the state read measures nothing' $log 'get-started'
    Run-Five $bigger @('-Action', 'update')
    Eq 'the update measures again: updated, sizes current, healthy' "$rc|$($j.state)|$($j.sizes)|$($j.healthy)" '0|updated|current|True'
    $lines = @(Get-Content $log)
    $iD = [array]::IndexOf($lines, 'docker compose up -d --wait postgres'); $iG = [array]::IndexOf($lines, 'get-started Rederive=True'); $iU = [array]::IndexOf($lines, 'docker compose up -d')
    if ($iD -ge 0 -and $iD -lt $iG -and $iG -lt $iU) { Pass 'the database, the measurement, the parts, in this order' } else { Fail "the database, the measurement, the parts, in this order ($iD,$iG,$iU)" }
    Remove-Item -LiteralPath (Join-Path $app '.env'); Run-Five @{} @('-Action', 'update')
    Eq 'a folder with no settings file stops the update' "$rc|$($j.state)|$($j.step)" '1|failed|settings'

    Write-Host '(11) a part that is off'
    New-App 'off' 0 'current'; Run-Five @{ STUB_OFF = 'horizon' } @()
    Eq 'a part that is off is named, not healthy' "$rc|$($j.parts)|$($j.off)|$($j.healthy)" '1|2/3|horizon|False'
    Run-Five @{ STUB_OFF = 'horizon' } @('-Action', 'update')
    Eq 'a part that stays off after the start fails the update at the step health' "$rc|$($j.state)|$($j.step)" '1|failed|health'
    Add-Content -LiteralPath (Join-Path $app '.env') -Value 'CGA_SCALE_HORIZON=0'; Run-Five @{ STUB_OFF = 'horizon' } @()
    Eq 'a part the memory plan switched off does not count' "$rc|$($j.parts)|$($j.healthy)" '0|2/2|True'

    Write-Host '(12) the link to the developer server'
    New-App 'hot' 0 'current'; $hot = Join-Path $app 'public\hot'; Set-Content -LiteralPath $hot -Value 'http://localhost:5173'
    Run-Five @{} @()
    Eq 'a left link makes the interface old, not healthy' "$rc|$($j.interface)" '1|old'
    Run-Five @{} @('-Action', 'update')
    Eq 'the update removes the link and builds nothing' "$rc|$($j.interface)|$(Test-Path -LiteralPath $hot)" '0|current|False'
    HasNot 'the build that was there is used' $log 'npm run build'
    Set-Content -LiteralPath $hot -Value 'http://localhost:5173'; Add-Content -LiteralPath (Join-Path $app '.env') -Value 'COMPOSE_PROFILES=dev'
    Run-Five @{} @('-Action', 'update')
    Eq 'with the profile dev the link stays' "$rc|$(Test-Path -LiteralPath $hot)" '0|True'

    Write-Host '(13) two updates at one time'
    New-App 'lock' 2 'current'; $cache = Join-Path $app 'storage\framework\cache'; New-Item -ItemType Directory -Force -Path $cache | Out-Null
    $held = [System.IO.File]::Open((Join-Path $cache 'box-five.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
    try { Run-Five @{} @('-Action', 'update') } finally { $held.Dispose() }
    Eq 'the second update stops at the step lock' "$rc|$($j.state)|$($j.step)|$($j.pending)" '1|failed|lock|2'
    HasNot 'it starts nothing' $log 'compose up'

    Write-Host '(8) the code is never moved'
    $text = Get-Content -Raw $script
    foreach ($w in @('git fetch', 'git pull', 'git checkout', 'git reset', 'git switch', 'git clean', 'git stash')) {
        if ($text -like "*$w*") { Fail "the script holds: $w" } else { Pass "the script never calls: $w" }
    }
    if ($text -match '[^\x00-\x7F]') { Fail 'the script holds a character outside ASCII' } else { Pass 'the script is plain ASCII' }
    Has 'the fleet README names the fifth box' (Join-Path $repo 'scripts\ops\fleet\README.md') 'box_five.ps1'
} finally {
    Stop-Job $job -ErrorAction SilentlyContinue; Remove-Job $job -Force -ErrorAction SilentlyContinue
    Remove-Item -Recurse -Force $T -ErrorAction SilentlyContinue
}
Write-Host ''
if ($script:fails -eq 0) { Write-Host 'ALL PASS'; exit 0 }
Write-Host "$($script:fails) FAILED"; exit 1
