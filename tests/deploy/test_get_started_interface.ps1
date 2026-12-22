#
# test_get_started_interface.ps1 - the interface of a Windows install (W-1026).
#
# Reads the REAL get-started.ps1, takes its function Build-Interface out of it and runs it with
# docker, the settings file and the screen lines stubbed. No Docker, no network, no real install.
#
# Cases:
#   (1) no built interface: the build runs in the vite container with a memory cap from Docker
#   (2) a failed build stops the script and names the command
#   (3) the developer profile builds nothing
#   (4) CGA_INTERFACE_PREBUILT=1: a built interface is kept; without one the build runs
#   (5) a first install builds the interface when public/build has none, before the schema load
#   (6) no line outside a function calls a function that exists only inside another function (the
#       update build stopped at such a call)
#   (7) a database change that is applied and has the word "pending" in its name is not counted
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
function docker { return [long]8198909952 }
function Invoke-Docker { $script:calls += ($args -join ' '); $global:LASTEXITCODE = $script:rc }

$T = Join-Path ([System.IO.Path]::GetTempPath()) ('cga-face-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Force -Path (Join-Path $T 'public') | Out-Null
$keepPre = $env:CGA_INTERFACE_PREBUILT; $keepVite = $env:MEM_VITE
Push-Location $T
try {
    $env:CGA_INTERFACE_PREBUILT = ''
    Write-Host '(1) no built interface'
    Build-Interface
    Eq 'the build runs one time in the vite container' ($calls -join '|') 'compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size=1368 vite sh docker/vite/build-swap.sh'
    Eq 'the memory cap comes from Docker (a quarter of it)' $env:MEM_VITE '1954m'

    Write-Host '(2) a failed build'
    $script:rc = 1; $msg = ''
    try { Build-Interface } catch { $msg = $_.Exception.Message }
    if ($msg -like '*interface build failed*build-swap.sh*') { Pass 'a failed build stops the script and names the command' } else { Fail "a failed build stops the script (got '$msg')" }
    $script:rc = 0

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

if ($script:fails -eq 0) { Write-Host 'ALL PASS'; exit 0 }
Write-Host "$($script:fails) FAILED"; exit 1
