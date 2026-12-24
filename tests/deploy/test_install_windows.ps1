#
# test_install_windows.ps1 - the Windows install path (W-1026).
#
# Runs the REAL scripts/install/windows/install-windows.ps1 in a temp folder. docker, git, wsl and
# winget are stubs on PATH (a .bat that starts a small PowerShell stub and logs the call). The
# code source is a stub repository folder whose get-started.ps1 logs its call. The first start
# screen is a small local web listener of the test. No Docker, no network, no real install.
#
# Cases:
#   (1)  an old Windows build stops at step 1 (exit 2); nothing is downloaded
#   (2)  too little free disk space stops at step 2 (exit 2)
#   (3)  WSL that is not switched on stops at step 3 (exit 2) with the command to run
#   (4)  no Docker: step 4 stops (exit 2) and names the winget command; winget is not started
#   (5)  no Docker with -InstallMissing: winget installs it, then the run stops for a new sign-in
#   (6)  -CheckOnly on a PC with every part: exit 0, nothing is downloaded or started
#   (7)  a folder that holds files of something else is refused (exit 3)
#   (8)  a good run: the code is put in the folder, get-started.ps1 runs there with -NoPull, the
#        first start screen answers, exit 0; the steps file has the 10 steps, each with its time
#   (9)  another prefix and port are written to the settings file, with the other ports moved by
#        the same distance; no password and no key is written by this script
#   (10) get-started.ps1 that fails stops at step 9 (exit 5); a second run goes on in the same
#        folder and downloads nothing again
#   (11) a first start screen that never answers stops at step 10 (exit 6)
#   (14) virtualization switched off stops at step 3; with -InstallMissing the script switches on WSL and
#        stops for the restart
#   (15) a run that was cut off in the download starts the download again; one that was cut off while
#        the files moved moves the rest; a .download folder of something else is refused
#   (16) a second run with no -Prefix and no -Port keeps the names of the first run; another prefix is
#        refused; a database port in use is refused
#   (18) a port another program holds on every address of the PC (as Docker does) is refused
#   (19) a run that was cut off before the settings file was written goes on with its own names
#   (20) a prefix another Statecraft of this PC has is refused, also when that one is stopped
#   (21) another -Port on an install moves the ports and keeps the project, the key and hand-set lines
#   (22) a low web port gives a database port that exists
#   (17) the steps file keeps the lines of the run before, each with its run number
#   (13) -InterfaceFrom: the built interface is in the folder before get-started.ps1 runs, and
#        get-started.ps1 is told to build none; a folder with no built interface is refused (exit 2)
#
# Run from the repository:  powershell -NoProfile -ExecutionPolicy Bypass -File tests/deploy/test_install_windows.ps1
#
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$repo = Split-Path -Parent (Split-Path -Parent $here)
$script = Join-Path $repo 'scripts\install\windows\install-windows.ps1'
if (-not (Test-Path $script)) { Write-Host "install-windows.ps1 not found at $script"; exit 2 }
$shell = (Get-Process -Id $PID).Path

$script:fails = 0
function Pass($m) { Write-Host "  PASS: $m" }
function Fail($m) { Write-Host "  FAIL: $m"; $script:fails++ }
function Eq($label, $got, $want) { if ("$got" -eq "$want") { Pass $label } else { Fail "$label (want '$want' got '$got')" } }
function Has($label, $file, $needle) { if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Pass $label } else { Fail "$label (missing: $needle)" } }
function HasNot($label, $file, $needle) { if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Fail "$label (present: $needle)" } else { Pass $label } }

$T = Join-Path ([System.IO.Path]::GetTempPath()) ('cga-win-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path $T | Out-Null

# The stub of every outside program: logs the call, then acts on the few calls the script reads.
$stub = @'
$name = $args[0]; $a = @($args | Select-Object -Skip 1); $full = ($a -join ' ')
Add-Content -LiteralPath $env:STUB_LOG -Value ("$name $full")
switch ($name) {
  'wsl'    { if ($a[0] -eq '--install') { exit 0 }; if ($env:STUB_WSL_RC) { exit [int]$env:STUB_WSL_RC }; exit 0 }
  'docker' { if ($full -like 'container inspect*') { if ($full -eq "container inspect $($env:STUB_CONTAINER)") { exit 0 }; exit 1 }; if ($env:STUB_DOCKER_RC) { exit [int]$env:STUB_DOCKER_RC }; exit 0 }
  'winget' { exit 0 }
  'git' {
    if ($a[0] -eq 'clone') {
      if ($env:STUB_CLONE_RC) { New-Item -ItemType Directory -Force -Path $a[$a.Count - 1] | Out-Null; Set-Content -LiteralPath (Join-Path $a[$a.Count - 1] 'half.txt') -Value 'half'; exit [int]$env:STUB_CLONE_RC }
      $dest = $a[$a.Count - 1]; $from = $a[$a.Count - 2]
      New-Item -ItemType Directory -Force -Path $dest | Out-Null
      Copy-Item -Path (Join-Path $from '*') -Destination $dest -Recurse -Force
    }
    exit 0
  }
}
exit 0
'@
function New-Bin([string]$dir, [string[]]$programs) {
    New-Item -ItemType Directory -Force -Path $dir | Out-Null
    Set-Content -LiteralPath (Join-Path $dir 'stub.ps1') -Value $stub
    foreach ($p in $programs) {
        Set-Content -LiteralPath (Join-Path $dir "$p.bat") -Value ("@echo off`r`n`"$shell`" -NoProfile -ExecutionPolicy Bypass -File `"%~dp0stub.ps1`" $p %*`r`nexit /b %ERRORLEVEL%")
    }
}
$binAll = Join-Path $T 'bin-all'; New-Bin $binAll @('docker', 'git', 'wsl', 'winget')
$binNoDocker = Join-Path $T 'bin-nodocker'; New-Bin $binNoDocker @('git', 'wsl', 'winget')

# The stub code source: what a clone of the repository holds, as far as the script reads it.
$src = Join-Path $T 'source'; New-Item -ItemType Directory -Force -Path $src | Out-Null
Set-Content -LiteralPath (Join-Path $src 'docker-compose.yml') -Value 'services: {}'
Set-Content -LiteralPath (Join-Path $src '.env.example') -Value "APP_KEY=`r`nDB_PASSWORD=`r`n# NGINX_HOST_PORT=8080`r`nNGINX_HOST_PORT=8080"
Set-Content -LiteralPath (Join-Path $src 'get-started.ps1') -Value @'
param([switch]$NoPull)
Add-Content -LiteralPath $env:STUB_LOG -Value ("get-started NoPull=$NoPull pwd=" + (Get-Location).Path)
Add-Content -LiteralPath $env:STUB_LOG -Value ("prebuilt=" + $env:CGA_INTERFACE_PREBUILT + " manifest=" + (Test-Path "public/build/manifest.json"))
Write-Host 'a line of get-started'
if ($env:STUB_GS_RC) { exit [int]$env:STUB_GS_RC }
exit 0
'@

function Facts([int]$build, [int]$free) {
    $f = Join-Path $T ("facts-$build-$free.json")
    Set-Content -LiteralPath $f -Value ("{`"build`": $build, `"caption`": `"Windows 11 Pro`", `"bits64`": true, `"memory_mb`": 16000, `"free_gb`": $free}")
    return $f
}
# Run-Case NAME BIN ENV ARGS: runs the script in a child shell with a PATH that holds the stubs
# and the Windows system folders only. Sets $script:rc, $script:log, $script:out, $script:steps.
function Run-Case([string]$name, [string]$bin, [hashtable]$envs, [string[]]$more) {
    $dir = Join-Path $T $name; New-Item -ItemType Directory -Force -Path $dir | Out-Null
    $script:log = Join-Path $dir 'log.txt'; $script:out = Join-Path $dir 'out.txt'; $script:steps = Join-Path $dir 'steps.tsv'
    if (-not (Test-Path $script:log)) { Set-Content -LiteralPath $script:log -Value '' }
    $keep = @{}
    $all = @{ STUB_LOG = $script:log; CGA_WIN_FACTS = (Facts 26100 200); PATH = "$bin;$env:SystemRoot\System32;$env:SystemRoot"
        STUB_WSL_RC = ''; STUB_DOCKER_RC = ''; STUB_GS_RC = ''; STUB_CLONE_RC = ''; STUB_CONTAINER = ''; CGA_WIN_TEST = '1'; CGA_WIN_SCREEN_URL = $script:screenUrl; CGA_WIN_SCREEN_SECONDS = '20'; CGA_WIN_SCREEN_STEP = '1'; CGA_WIN_DOCKER_SECONDS = '0' }
    foreach ($k in $envs.Keys) { $all[$k] = $envs[$k] }
    foreach ($k in $all.Keys) { $keep[$k] = [Environment]::GetEnvironmentVariable($k); [Environment]::SetEnvironmentVariable($k, $all[$k]) }
    try {
        $argsAll = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, '-Source', $src, '-StepsFile', $script:steps) + $more
        $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & $shell @argsAll *> $script:out
        $script:rc = $LASTEXITCODE
        $ErrorActionPreference = $prev
    } finally { foreach ($k in $keep.Keys) { [Environment]::SetEnvironmentVariable($k, $keep[$k]) } }
}

# The first start screen of the test: a local listener that answers 200.
$port = 0
$probe = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0); $probe.Start(); $port = $probe.LocalEndpoint.Port; $probe.Stop()
$script:screenUrl = "http://localhost:$port/first-start"
$job = Start-Job -ArgumentList $port -ScriptBlock {
    param($p)
    $l = New-Object System.Net.HttpListener; $l.Prefixes.Add("http://localhost:$p/"); $l.Start()
    while ($true) { $c = $l.GetContext(); $b = [Text.Encoding]::UTF8.GetBytes('first start'); $c.Response.StatusCode = 200; $c.Response.OutputStream.Write($b, 0, $b.Length); $c.Response.Close() }
}
Start-Sleep -Seconds 2

try {
    Write-Host '(1) an old Windows'
    Run-Case 'old' $binAll @{ CGA_WIN_FACTS = (Facts 17763 200) } @('-Folder', (Join-Path $T 'old\app'))
    Eq 'an old Windows build stops the run (exit 2)' $rc 2
    Has 'the line names the build that is needed' $out 'build 19041 or later'
    HasNot 'nothing is downloaded on an old Windows' $log 'git clone'
    Has 'the steps file says where the run stopped' $steps "1`twindows`tstopped"

    Write-Host '(2) too little disk space'
    Run-Case 'disk' $binAll @{ CGA_WIN_FACTS = (Facts 26100 5) } @('-Folder', (Join-Path $T 'disk\app'))
    Eq 'too little free disk space stops the run (exit 2)' $rc 2
    Has 'the line names the free space' $out '5 GB free'

    Write-Host '(3) WSL is not switched on'
    Run-Case 'wsl' $binAll @{ STUB_WSL_RC = '1' } @('-Folder', (Join-Path $T 'wsl\app'))
    Eq 'WSL that is not switched on stops the run (exit 2)' $rc 2
    Has 'the line names the command' $out 'wsl --install'

    Write-Host '(4) no Docker'
    Run-Case 'nodocker' $binNoDocker @{} @('-Folder', (Join-Path $T 'nodocker\app'))
    Eq 'a PC with no Docker stops the run (exit 2)' $rc 2
    Has 'the line names the winget command' $out 'winget install -e --id Docker.DockerDesktop'
    HasNot 'winget is not started without the switch' $log 'winget install'

    Write-Host '(5) no Docker, with -InstallMissing'
    Run-Case 'install' $binNoDocker @{} @('-Folder', (Join-Path $T 'install\app'), '-InstallMissing')
    Eq 'after the install of Docker the run stops for a new sign-in (exit 2)' $rc 2
    Has 'winget installs Docker Desktop' $log 'winget install -e --id Docker.DockerDesktop'
    Has 'the line says to sign in again' $out 'sign in again'

    Write-Host '(6) check only'
    Run-Case 'check' $binAll @{} @('-Folder', (Join-Path $T 'check\app'), '-CheckOnly')
    Eq 'the check of a PC with every part ends well' $rc 0
    HasNot 'the check downloads nothing' $log 'git clone'
    HasNot 'the check starts nothing' $log 'get-started'
    if (Test-Path $steps) { Fail 'the check wrote a steps file' } else { Pass 'the check writes no steps file' }
    if (Test-Path (Join-Path $T 'check\app')) { Fail 'the check made the install folder' } else { Pass 'the check makes no folder' }

    Write-Host '(7) a folder that is not clean'
    $dirty = Join-Path $T 'dirty\app'; New-Item -ItemType Directory -Force -Path $dirty | Out-Null; Set-Content -LiteralPath (Join-Path $dirty 'note.txt') -Value 'other files'
    Run-Case 'dirty' $binAll @{} @('-Folder', $dirty)
    Eq 'a folder with other files is refused (exit 3)' $rc 3
    HasNot 'nothing is downloaded into a folder that is not clean' $log 'git clone'

    Write-Host '(8) a good run'
    $app = Join-Path $T 'good\app'
    Run-Case 'good' $binAll @{} @('-Folder', $app)
    Eq 'a good run ends well' $rc 0
    # The stub shell drops the "--" of the call (PowerShell reads it as the end of its own switches).
    Has 'the code is put in the folder with git' $log "git clone --config core.longpaths=true --depth 1 -b main $src $app.download"
    Has 'get-started.ps1 runs in the folder with no code update' $log "get-started NoPull=True pwd=$app"
    Has 'the lines of get-started.ps1 show' $out 'a line of get-started'
    Has 'the last line names the first start screen' $out '/first-start'
    $rows = @(Get-Content $steps)
    Eq 'the steps file has a head line, the 10 steps and the whole time' $rows.Count 12
    if (Test-Path "$app.download") { Fail 'the download folder is still there' } else { Pass 'the download folder is gone' }
    $names = (@($rows | Select-Object -Skip 1 | ForEach-Object { ($_ -split "`t")[1] }) -join ',')
    Eq 'the steps are in order' $names 'windows,memory,wsl,docker,git,folder,code,settings,start,screen,whole'
    $bad = @($rows | Select-Object -Skip 1 | Where-Object { $f = $_ -split "`t"; $f[2] -ne 'ok' -or $f[3] -notmatch '^\d+$' }).Count
    Eq 'each step is ok and has its time in seconds' $bad 0
    if (Test-Path (Join-Path $app '.env')) { Fail 'the default run wrote a settings file' } else { Pass 'with the default names the script writes no settings file (get-started.ps1 makes it)' }

    Write-Host '(9) another prefix and port'
    $app9 = Join-Path $T 'second\app'
    Run-Case 'second' $binAll @{} @('-Folder', $app9, '-Prefix', 'fct', '-Port', '8090')
    Eq 'a run with another prefix and port ends well' $rc 0
    $envFile = Join-Path $app9 '.env'
    Has 'the prefix is in the settings file' $envFile 'CONTAINER_PREFIX=fct'
    Has 'the project name is in the settings file' $envFile 'COMPOSE_PROJECT_NAME=fct'
    Has 'the web port is in the settings file' $envFile 'NGINX_HOST_PORT=8090'
    Has 'the database port moves by the same distance' $envFile 'POSTGRES_HOST_PORT=127.0.0.1:5442'
    Has 'the interface port moves by the same distance' $envFile 'VITE_HOST_PORT=5183'
    Eq 'the old web port line is replaced' @(Get-Content $envFile | Where-Object { $_ -match '^NGINX_HOST_PORT=' }).Count 1
    Eq 'the script writes no password and no key' @(Get-Content $envFile | Where-Object { $_ -match '^(APP_KEY|DB_PASSWORD)=.+' }).Count 0

    Write-Host '(10) get-started.ps1 fails, then a second run'
    $app10 = Join-Path $T 'retry\app'
    Run-Case 'retry' $binAll @{ STUB_GS_RC = '3' } @('-Folder', $app10)
    Eq 'a failed start stops the run (exit 5)' $rc 5
    Has 'the steps file says where the run stopped' $steps "9`tstart`tstopped"
    Set-Content -LiteralPath $log -Value ''
    Run-Case 'retry' $binAll @{} @('-Folder', $app10)
    Eq 'the second run goes on in the same folder and ends well' $rc 0
    HasNot 'the second run downloads nothing again' $log 'git clone'
    Has 'the second run starts the app' $log 'get-started NoPull=True'

    $rows = @(Get-Content $steps | Select-Object -Skip 1 | ForEach-Object { ,@($_ -split "`t") })
    Eq '(17) the steps file keeps the 9 lines of run 1 and adds the 11 of run 2' (@($rows | Where-Object { $_[5] -eq '1' }).Count, @($rows | Where-Object { $_[5] -eq '2' }).Count -join ',') '9,11'
    Eq '(17) each line has the moment its step started' @($rows | Where-Object { $_[6] -notmatch '^\d{4}-\d\d-\d\dT' }).Count 0

    Write-Host '(14) virtualization and WSL'
    $novirt = Join-Path $T 'novirt.json'; Set-Content -LiteralPath $novirt -Value '{"build": 26100, "caption": "Windows 11 Pro", "bits64": true, "memory_mb": 16000, "free_gb": 200, "virtual": false}'
    Run-Case 'novirt' $binAll @{ CGA_WIN_FACTS = $novirt } @('-Folder', (Join-Path $T 'novirt\app'))
    Eq 'virtualization that is off stops the run (exit 2)' $rc 2
    Has 'the line says where to switch it on' $out 'firmware settings'
    Run-Case 'wslon' $binAll @{ STUB_WSL_RC = '1' } @('-Folder', (Join-Path $T 'wslon\app'), '-InstallMissing')
    Eq 'after WSL is switched on the run stops for the restart (exit 2)' $rc 2
    Has 'the script switches on WSL' $log 'wsl --install --no-distribution'
    Has 'the line says to restart' $out 'Restart the PC'
    HasNot 'no WSL switch without -InstallMissing' (Join-Path $T 'wsl\log.txt') 'wsl --install'

    Write-Host '(15) a run that was cut off'
    $app15 = Join-Path $T 'cut\app'
    Run-Case 'cut' $binAll @{ STUB_CLONE_RC = '1' } @('-Folder', $app15)
    Eq 'a download that fails stops the run (exit 4)' $rc 4
    Run-Case 'cut' $binAll @{} @('-Folder', $app15)
    Eq 'the next run downloads again and ends well' $rc 0
    if ((Test-Path (Join-Path $app15 'half.txt')) -or -not (Test-Path (Join-Path $app15 'get-started.ps1'))) { Fail 'the half download is gone and the code is complete' } else { Pass 'the half download is gone and the code is complete' }
    # Cut off while the files moved: one file is still in the download folder.
    New-Item -ItemType Directory -Force -Path "$app15.download\code" | Out-Null
    Set-Content -LiteralPath "$app15.download\.statecraft-install" -Value 'started'; Set-Content -LiteralPath "$app15.download\complete" -Value ''
    Move-Item -LiteralPath (Join-Path $app15 'get-started.ps1') -Destination "$app15.download\code"; Set-Content -LiteralPath $log -Value ''
    Run-Case 'cut' $binAll @{} @('-Folder', $app15)
    Eq 'a run that was cut off while the files moved ends well' $rc 0
    HasNot 'it downloads nothing again' $log 'git clone'
    New-Item -ItemType Directory -Force -Path (Join-Path $T 'foreign\app.download') | Out-Null; Set-Content -LiteralPath (Join-Path $T 'foreign\app.download\note.txt') -Value 'x'
    Run-Case 'foreign' $binAll @{} @('-Folder', (Join-Path $T 'foreign\app'))
    Eq 'a download folder of something else is refused (exit 3)' $rc 3
    if (Test-Path (Join-Path $T 'foreign\app.download\note.txt')) { Pass 'its files stay' } else { Fail 'its files stay' }

    [System.IO.File]::WriteAllLines((Join-Path $T 'cut\steps.tsv'), @("step`tname`tresult`tseconds`tnote`trun`tstarted", "9`tstart`trunning`t0`t`t4`t2026-12-24T10:00:00"))
    Run-Case 'cut' $binAll @{} @('-Folder', $app15)
    Has 'a step that was running when the PC went off is named cut off' $steps "9`tstart`tcut off`t0`t`t4"
    HasNot 'no line says running after the end' $steps "`trunning`t"

    Write-Host '(16) the names of the first run'
    Run-Case 'second' $binAll @{} @('-Folder', $app9)
    Eq 'a second run with no names ends well' $rc 0
    Has 'the prefix stays' $envFile 'CONTAINER_PREFIX=fct'
    Has 'the last line names the port of the first run' $out 'http://localhost:8090/first-start'
    Run-Case 'second' $binAll @{} @('-Folder', $app9, '-Prefix', 'other')
    Eq 'another prefix on an install is refused (exit 3)' $rc 3
    Has 'the settings file is as it was' $envFile 'CONTAINER_PREFIX=fct'
    Run-Case 'hyphen' $binAll @{} @('-Folder', (Join-Path $T 'hyphen\app'), '-Prefix', 'lane-one', '-Port', '18090')
    Eq 'a prefix with a hyphen is taken' $rc 0
    # The web port of this case is 2648 above the taken port, so the taken port is one that leaves room.
    foreach ($taken in 41000..41400) { try { $busy = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, $taken); $busy.Start(); break } catch { } }
    Run-Case 'dbport' $binAll @{} @('-Folder', (Join-Path $T 'dbport\app'), '-Prefix', 'dbp', '-Port', ($taken - 5432 + 8080))
    $busy.Stop()
    Eq 'a database port in use is refused (exit 3)' $rc 3
    Has 'the line names the database port' $out "The port $taken is in use"

    Write-Host '(18) a port in use on every address'
    $busy = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Any, 0); $busy.Start(); $taken = $busy.LocalEndpoint.Port
    Run-Case 'anyport' $binAll @{} @('-Folder', (Join-Path $T 'anyport\app'), '-Prefix', 'anyp', '-Port', $taken)
    $busy.Stop()
    Eq 'a web port held on every address is refused (exit 3)' $rc 3
    HasNot 'nothing is downloaded then' $log 'git clone'

    Write-Host '(19) cut off before the settings file'
    $app19 = Join-Path $T 'early\app'
    Run-Case 'early' $binAll @{ STUB_CLONE_RC = '1' } @('-Folder', $app19, '-Prefix', 'early', '-Port', '18190')
    Eq 'the first run stops in the download' $rc 4
    Run-Case 'early' $binAll @{} @('-Folder', $app19)
    Eq 'the next run with no names ends well' $rc 0
    Has 'it has the prefix of the first run' (Join-Path $app19 '.env') 'CONTAINER_PREFIX=early'
    Has 'it has the port of the first run' (Join-Path $app19 '.env') 'NGINX_HOST_PORT=18190'
    Remove-Item -LiteralPath (Join-Path $app19 '.env')
    Run-Case 'early' $binAll @{} @('-Folder', $app19)
    Has 'also when the code was there and the settings file was not' (Join-Path $app19 '.env') 'CONTAINER_PREFIX=early'

    Write-Host '(20) a prefix in use'
    Run-Case 'taken' $binAll @{ STUB_CONTAINER = 'fcx_app' } @('-Folder', (Join-Path $T 'taken\app'), '-Prefix', 'fcx', '-Port', '18290')
    Eq 'the prefix of another Statecraft is refused (exit 3)' $rc 3
    Has 'the line names the prefix' $out 'the prefix fcx'
    HasNot 'nothing is downloaded then' $log 'git clone'
    Run-Case 'early' $binAll @{ STUB_CONTAINER = 'early_app' } @('-Folder', $app19)
    Eq 'an install with its own containers goes on' $rc 0

    Write-Host '(21) another port on an install'
    $env21 = Join-Path $app10 '.env'   # the default names: get-started.ps1 wrote this file, with no project name
    Set-Content -LiteralPath $env21 -Value "APP_KEY=stub`r`nNGINX_HOST_PORT=8080`r`nPOSTGRES_HOST_PORT=127.0.0.1:6000"
    Run-Case 'retry' $binAll @{} @('-Folder', $app10)
    Has 'a port set by hand stays when the web port does not change' $env21 'POSTGRES_HOST_PORT=127.0.0.1:6000'
    Run-Case 'retry' $binAll @{} @('-Folder', $app10, '-Port', '18390')
    Eq 'the run with another port ends well' $rc 0
    Has 'the web port moves' $env21 'NGINX_HOST_PORT=18390'
    Has 'the key stays' $env21 'APP_KEY=stub'
    HasNot 'no project name is added: it would start an empty database' $env21 'COMPOSE_PROJECT_NAME'

    Write-Host '(22) a low port'
    Run-Case 'low' $binAll @{} @('-Folder', (Join-Path $T 'low\app'), '-Prefix', 'low', '-Port', '1999')
    Eq 'a low web port is taken' $rc 0
    Has 'its database port exists' (Join-Path $T 'low\app\.env') 'POSTGRES_HOST_PORT=127.0.0.1:7431'

    Write-Host '(11) the first start screen never answers'
    $free = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0); $free.Start(); $dead = $free.LocalEndpoint.Port; $free.Stop()
    Run-Case 'noscreen' $binAll @{ CGA_WIN_SCREEN_URL = "http://localhost:$dead/first-start"; CGA_WIN_SCREEN_SECONDS = '2' } @('-Folder', (Join-Path $T 'noscreen\app'))
    Eq 'a screen that never answers stops the run (exit 6)' $rc 6
    Has 'the line says how to see what the parts do' $out 'docker compose logs'

    Write-Host '(13) a built interface from another copy'
    $ready = Join-Path $T 'ready'; New-Item -ItemType Directory -Force -Path (Join-Path $ready 'assets') | Out-Null
    Set-Content -LiteralPath (Join-Path $ready 'assets\app.js') -Value '// built'
    Run-Case 'nomanifest' $binAll @{} @('-Folder', (Join-Path $T 'nomanifest\app'), '-InterfaceFrom', $ready)
    Eq 'a folder with no built interface is refused (exit 2)' $rc 2
    HasNot 'nothing is downloaded then' $log 'git clone'
    Set-Content -LiteralPath (Join-Path $ready 'manifest.json') -Value '{}'
    (Get-Item (Join-Path $ready 'manifest.json')).LastWriteTimeUtc = [DateTime]::UtcNow.AddDays(-9)
    Run-Case 'ready-run' $binAll @{} @('-Folder', (Join-Path $T 'ready-run\app'), '-InterfaceFrom', $ready)
    Eq 'a run with a built interface ends well' $rc 0
    Has 'get-started.ps1 finds the interface and is told to build none' $log 'prebuilt=1 manifest=True'
    if (Test-Path (Join-Path $T 'ready-run\app\public\build\assets\app.js')) { Pass 'the asset files are in the folder too' } else { Fail 'the asset files are in the folder too' }
    if ((Get-Item (Join-Path $T 'ready-run\app\public\build\manifest.json')).LastWriteTimeUtc -gt [DateTime]::UtcNow.AddHours(-1)) { Pass 'the interface has the date of the install' } else { Fail 'the interface has the date of the install' }
    Has 'the steps file says which interface was used' $steps 'with the interface that was built before'
    Has 'the run before used no built interface' (Join-Path $T 'good\log.txt') 'prebuilt= manifest=False'

    Write-Host '(12) the written path'
    $doc = Join-Path $repo 'docs\guides\install\windows.md'
    Has 'the written path names the script' $doc 'install-windows.ps1'
    Has 'the written path names the steps file' $doc 'install-steps.tsv'
    Has 'the written path says what a blank Windows machine still has to prove' $doc 'What a blank Windows machine still has to prove'
    $text = Get-Content -Raw $script
    if ($text -match '[^\x00-\x7F]') { Fail 'the script holds a character outside ASCII (Windows PowerShell 5.1 reads the file wrong)' } else { Pass 'the script is plain ASCII' }
} finally {
    Stop-Job $job -ErrorAction SilentlyContinue; Remove-Job $job -Force -ErrorAction SilentlyContinue
    Remove-Item -Recurse -Force $T -ErrorAction SilentlyContinue
}
Write-Host ''
if ($script:fails -eq 0) { Write-Host 'ALL PASS'; exit 0 }
Write-Host "$($script:fails) FAILED"; exit 1
