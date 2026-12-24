#
# test_get_started_interface.ps1 - the interface of a Windows install (W-1026).
#
# Reads the REAL get-started.ps1, takes its function Build-Interface out of it and runs it with
# docker, the settings file and the screen lines stubbed. No Docker, no network, no real install.
#
# Cases:
#   (1) no built interface: the build runs in the vite container. Its memory cap is 75% of the
#       memory that is free in Docker at that moment, between 1536 MB and 6144 MB, and the heap of
#       node is 75% of the cap (the rule of get-started.sh; a quarter of Docker's memory ended a
#       first Windows install with "heap out of memory", 2026-12-23)
#   (2) a failed build runs once more with the workers stopped; a second failure stops the script
#       and names the command; the workers start again in both cases
#   (3) the developer profile builds nothing
#   (4) CGA_INTERFACE_PREBUILT=1: a built interface is kept; without one the build runs
#   (5) a first install builds the interface when public/build has none, before the schema load
#   (6) no line outside a function calls a function that exists only inside another function (the
#       update build stopped at such a call)
#   (7) a database change that is applied and has the word "pending" in its name is not counted
#   (8) a database with no migrations table gets the schema load, also when the settings file was
#       there before the first run (install-windows.ps1 with another prefix) or an earlier run stopped
#   (10) the wait for the first page gives a slow PC a minute or more for one answer
#   (9) a program that writes a line to its error output (a missing table, a warning of docker) still
#       gives its answer: the memory and the facts of the database are read
#
# Run from the repository:  powershell -NoProfile -ExecutionPolicy Bypass -File tests/deploy/test_get_started_interface.ps1
#
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$file = Join-Path (Split-Path -Parent (Split-Path -Parent $here)) 'get-started.ps1'
$script:fails = 0
function Pass($m) { Write-Host "  PASS: $m" }
function Fail($m) { Write-Host "  FAIL: $m"; $script:fails++ }
function Eq($label, $got, $want) { if ("$got" -eq "$want") { Pass $label } else { Fail "$label (want '$want' got '$got')" } }

$errs = $null; $tokens = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile($file, [ref]$tokens, [ref]$errs)
Eq 'get-started.ps1 parses' $errs.Count 0
$isFn = { param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] }
$fn = $ast.FindAll($isFn, $false) | Where-Object { $_.Name -eq 'Build-Interface' }
if (-not $fn) { Fail 'get-started.ps1 has the function Build-Interface'; exit 1 }
. ([scriptblock]::Create($fn.Extent.Text))

$script:calls = @(); $script:rc = 0; $script:profiles = ''; $script:said = @()
function Get-EnvValue($key) { if ($key -eq 'COMPOSE_PROFILES') { return $script:profiles }; return '' }
function Say($m) { $script:said += "$m" }
function Txt([string]$key, [string]$fallback, [hashtable]$fill) { if ($fill) { foreach ($k in @($fill.Keys)) { $fallback = $fallback.Replace('{' + $k + '}', [string]$fill[$k]) } }; return $fallback }
$free = $ast.FindAll($isFn, $false) | Where-Object { $_.Name -eq 'Get-DockerFreeMb' }
if (-not $free) { Fail 'get-started.ps1 has the function Get-DockerFreeMb'; exit 1 }
. ([scriptblock]::Create($free.Extent.Text))
# docker: "docker info" gives the memory of Docker; "docker compose run ... cat /proc/meminfo" gives
# the lines of the Linux that runs the containers.
$script:meminfo = @('MemTotal:        8006748 kB', 'MemFree:          812340 kB', 'MemAvailable:    4096000 kB')
function docker { if ("$args" -like 'info*') { return [long]8198909952 }; $script:asked += ($args -join ' '); return $script:meminfo }
# Invoke-Docker: each build takes the next exit code of $rcs (the last one stays).
$script:rcs = @(0); $script:asked = @()
function Invoke-Docker {
    $script:calls += ($args -join ' '); $global:LASTEXITCODE = 0
    if ("$args" -like '*build-swap.sh') { $global:LASTEXITCODE = $script:rcs[0]; if ($script:rcs.Count -gt 1) { $script:rcs = @($script:rcs[1..($script:rcs.Count - 1)]) } }
}

$T = Join-Path ([System.IO.Path]::GetTempPath()) ('cga-face-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path (Join-Path $T 'public') | Out-Null
$keepPre = $env:CGA_INTERFACE_PREBUILT; $keepVite = $env:MEM_VITE
Push-Location $T
try {
    $env:CGA_INTERFACE_PREBUILT = ''
    Write-Host '(1) no built interface'
    Eq 'the free memory of Docker is read in MB' (Get-DockerFreeMb) '4000'
    Eq 'it is read inside the build container' ($asked -join '|') 'compose run --rm --no-deps -T vite cat /proc/meminfo'
    Build-Interface
    Eq 'the build runs one time in the vite container' ($calls -join '|') 'compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size=2250 vite sh docker/vite/build-swap.sh'
    Eq 'the memory cap is 75% of the memory that is free in Docker' $env:MEM_VITE '3000m'
    $script:meminfo = @('MemAvailable:    1024000 kB'); $script:calls = @(); Build-Interface
    Eq 'a Docker with little free memory still gets the least cap' $env:MEM_VITE '1536m'
    $script:meminfo = @('MemAvailable:   20480000 kB'); $script:calls = @(); Build-Interface
    Eq 'the cap has a ceiling' $env:MEM_VITE '6144m'
    $script:meminfo = @('no such line'); $script:calls = @(); Build-Interface
    Eq 'free memory that cannot be read: 75% of half of the memory of Docker' $env:MEM_VITE '2931m'
    $script:meminfo = @('MemAvailable:    4096000 kB')

    Write-Host '(2) a failed build'
    $script:rcs = @(1, 0); $script:calls = @(); $script:said = @(); $msg = ''
    try { Build-Interface } catch { $msg = $_.Exception.Message }
    Eq 'a build that fails one time does not stop the script' $msg ''
    Eq 'the second try runs with the workers stopped, and they start again' ($calls -join '|') 'compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size=2250 vite sh docker/vite/build-swap.sh|compose stop horizon scheduler etl|compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size=2250 vite sh docker/vite/build-swap.sh|compose start horizon scheduler etl'
    if (($said -join '|') -like '*The workers stop for one more try with more memory.*') { Pass 'the person reads that a second try runs' } else { Fail 'the second try is not said' }
    $script:rcs = @(1); $script:calls = @(); $msg = ''
    try { Build-Interface } catch { $msg = $_.Exception.Message }
    if ($msg -like '*interface build failed*build-swap.sh*') { Pass 'two failed builds stop the script and name the command' } else { Fail "two failed builds stop the script (got '$msg')" }
    Eq 'the workers start again after two failed builds' $calls[-1] 'compose start horizon scheduler etl'
    $script:rcs = @(0)

    Write-Host '(3) the developer profile'
    $script:calls = @(); $script:profiles = 'voice,dev'; Build-Interface; $script:profiles = ''
    Eq 'the developer profile builds nothing' $calls.Count 0

    Write-Host '(4) an interface that was built before'
    $env:CGA_INTERFACE_PREBUILT = '1'; Build-Interface
    Eq 'the switch alone, with no built interface, still builds' $calls.Count 1
    New-Item -ItemType Directory -Force -Path 'public/build' | Out-Null; Set-Content 'public/build/manifest.json' '{}'
    $script:calls = @(); Build-Interface
    Eq 'a built interface is kept' $calls.Count 0
} finally {
    Pop-Location
    $env:CGA_INTERFACE_PREBUILT = $keepPre; $env:MEM_VITE = $keepVite
    Remove-Item -Recurse -Force $T -ErrorAction SilentlyContinue
}

Write-Host '(5) the first install builds it'
$text = [System.IO.File]::ReadAllText($file)
$first = $text.IndexOf("if (-not `$updated -and -not (Test-Path 'public/build/manifest.json')) { Build-Interface }")
$schema = $text.IndexOf("Txt 'S0_1_schema'")
$up = $text.IndexOf('Invoke-Docker compose up -d')
if ($first -gt $up -and $up -gt 0 -and $first -lt $schema) { Pass 'a box with no built interface builds it after the parts start and before the schema load' } else { Fail 'a box with no built interface builds it' }

Write-Host '(6) the names of functions'
$top = @($ast.FindAll($isFn, $false) | ForEach-Object { $_.Name })
$all = @($ast.FindAll($isFn, $true) | ForEach-Object { $_.Name })
$inner = @($all | Where-Object { $top -notcontains $_ } | Select-Object -Unique)
$bad = @($ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.CommandAst] }, $true) | Where-Object {
    $name = $_.GetCommandName(); if ($inner -notcontains $name) { return $false }
    $p = $_.Parent; while ($p -and $p -isnot [System.Management.Automation.Language.FunctionDefinitionAst]) { $p = $p.Parent }
    -not $p
} | ForEach-Object { "$($_.GetCommandName()) line $($_.Extent.StartLineNumber)" })
Eq 'no line outside a function calls an inner function' ($bad -join ', ') ''

Write-Host '(7) the count of database changes'
$cnt = $ast.FindAll($isFn, $false) | Where-Object { $_.Name -eq 'Get-PendingDbChanges' }
. ([scriptblock]::Create($cnt.Extent.Text))
function Get-WholeEnv($name, $default) { return 1 }
$script:list = @('  Migration name .... Batch / Status', '  2026_09_12_231000_pending_order_directory_index .... [1] Ran  ')
function docker { $global:LASTEXITCODE = 0; return $script:list }
Eq 'an applied change with that word in its name counts as applied' (Get-PendingDbChanges) '0'
$script:list += '  2027_01_28_120000_new .... Pending  '
Eq 'a change that is not applied is counted' (Get-PendingDbChanges) '1'

Write-Host '(8) a database with no schema'
$mis = $ast.FindAll($isFn, $false) | Where-Object { $_.Name -eq 'Test-SchemaMissing' }
if (-not $mis) { Fail 'get-started.ps1 has the function Test-SchemaMissing' } else {
    . ([scriptblock]::Create($mis.Extent.Text))
    $script:answer = 't'; $script:code = 0
    function docker { $global:LASTEXITCODE = $script:code; return $script:answer }
    Eq 'no migrations table: the schema is missing' (Test-SchemaMissing) 'True'
    $script:answer = 'f'; Eq 'a migrations table: it is not missing' (Test-SchemaMissing) 'False'
    $script:answer = 't'; $script:code = 1; Eq 'a database that does not answer is not called empty' (Test-SchemaMissing) 'False'
}
$ask = $text.IndexOf('$firstRun = Test-SchemaMissing')
if ($ask -gt $up -and $ask -lt $schema) { Pass 'the database is asked after the parts start and before the schema load' } else { Fail 'the database is asked before the schema load' }

Write-Host '(10) the wait for the page'
$wait = [regex]::Match($text, 'Invoke-WebRequest -UseBasicParsing -Uri \$url -TimeoutSec (\d+)')
if ($wait.Success -and [int]$wait.Groups[1].Value -ge 60) { Pass 'a first page that takes 45 seconds is not cut off' } else { Fail 'a first page that takes 45 seconds is not cut off' }

Write-Host '(9) an answer beside a warning'
Remove-Item function:docker
$T9 = Join-Path ([System.IO.Path]::GetTempPath()) ('cga-warn-' + [Guid]::NewGuid().ToString('N')); New-Item -ItemType Directory -Force -Path $T9 | Out-Null
Set-Content -LiteralPath (Join-Path $T9 'docker.bat') -Value "@echo off`r`necho WARNING: a line on the error output 1>&2`r`nif `"%1`"==`"info`" (echo 8198914048) else (echo db=ok)`r`nexit /b 0"
$keepPath = $env:Path; $env:Path = "$T9;$env:Path"
try {
    $facts = $ast.FindAll($isFn, $true) | Where-Object { $_.Name -eq 'Get-MemFacts' }
    . ([scriptblock]::Create($facts.Extent.Text))
    Eq 'the facts of the database are read' (Get-MemFacts)['db'] 'ok'
    $reads = @([regex]::Matches($text, "\(& \{ [^\n]*?docker info --format '\{\{\.(?:MemTotal|NCPU)\}\}' 2>\`$null \}\)") | ForEach-Object { $_.Value })
    Eq 'every read of the memory and the cores is one that goes on after a warning' $reads.Count ([regex]::Matches($text, "docker info --format '\{\{\.(?:MemTotal|NCPU)\}\}'").Count)
    $got = try { "$(Invoke-Expression $reads[0])".Trim() } catch { "stopped: $($_.Exception.Message)" }
    Eq 'the memory of Docker is read' $got '8198914048'
} finally { $env:Path = $keepPath; Remove-Item -Recurse -Force $T9 -ErrorAction SilentlyContinue }

if ($script:fails -eq 0) { Write-Host 'ALL PASS'; exit 0 }
Write-Host "$($script:fails) FAILED"; exit 1
