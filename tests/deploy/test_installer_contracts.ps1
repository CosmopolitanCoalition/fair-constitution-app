#!/usr/bin/env pwsh
#
# test_installer_contracts.ps1 - deploy.ps1 installer failure/retry contract harness
# (Windows parity with tests/deploy/test_installer_contracts.sh, including the public-Matrix
# config-generation-failure and missing-output gate cases now mirrored in deploy.ps1).
#
# Runs the REAL deploy.ps1 in an isolated temp dir with a native `docker` stub
# (docker.bat -> docker_stub.ps1) on PATH. The stub logs every `php artisan` invocation to
# $env:ART_LOG, every raw docker invocation to $env:DOCKER_LOG, an ordering trace to
# $env:ORDER_LOG, and returns controlled exit codes (PostgreSQL readiness via a per-workspace
# counter file; resume/join rc via env). Because deploy.ps1 is the -File target, its own
# `exit N` / terminating error sets the child exit code the parent reads. .env / .env.example
# are synthetic. No Docker, no PostgreSQL, no live world is touched.
#
# Cases (every one a Windows failure/retry contract the register row names for deploy.ps1):
#   (1)  PG not-ready x3 then ready       -> TCP probe (-h 127.0.0.1), retried, migrate AFTER ready
#   (2)  -PublicUrl config-gen FAILURE    -> matrix:setup non-zero -> exit 1, "generation failed",
#                                            Matrix/MAS not started, APP_KEY preserved, staging cleaned
#   (3)  -PublicUrl MISSING OUTPUT        -> matrix:setup ok but bundle validation fails -> exit 1,
#                                            "did not pass validation", not started, APP_KEY preserved
#   (3v) -PublicUrl VALID existing bundle -> preserve, no matrix:setup, Matrix+MAS force-recreated
#                                            with the validated (never the committed dev) secrets
#   (4)  custom project (-Project X)      -> compose -p X, .env pins COMPOSE_PROJECT_NAME=X
#   (5)  existing project (.env pin)      -> reuse the pinned project, not the -Prefix default
#   (6a) own APP_KEY                      -> preserve byte-identical, no key:generate, no --rotate
#   (6b) example APP_KEY                  -> key:generate --force, federation:init, no --rotate
#   (7a) rerun --join, resume rc0         -> resume only, no cluster:join, no --rotate
#   (7b) rerun --join, resume rc3         -> resume tried, cluster:join once, no --rotate
#   (7c) rerun --join, resume rc4         -> fail loud non-zero, no re-adopt, no --rotate, mint recovery
#   (7d) rerun --join, resume rc3 + join rc1 (exhausted key) -> fail loud, mint recovery, no --rotate
#
# deploy.ps1 now mirrors the deploy.sh public-Matrix gate: on -PublicUrl it runs matrix:setup,
# validates the generated bundle with the same isolated check_public_matrix.py, refuses to start
# Matrix + MAS on a failed or missing bundle, and never falls back to the committed development
# Matrix secrets. Cases 2 / 3 / 3v exercise that gate (stubbed artisan + docker, no real Docker).
#
# Run from the worktree:  pwsh -NoProfile -File tests/deploy/test_installer_contracts.ps1
#
$ErrorActionPreference = 'Stop'

$here   = Split-Path -Parent $MyInvocation.MyCommand.Path
$repo   = Split-Path -Parent (Split-Path -Parent $here)
$deploy = Join-Path $repo 'deploy.ps1'
if (-not (Test-Path $deploy)) { Write-Error "deploy.ps1 not found at $deploy"; exit 2 }

$exampleKey = 'base64:EXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLE0='
$realKey    = 'base64:RealBoxKeyRealBoxKeyRealBoxKeyRealBoxKeyABC='

$script:fails = 0
function Pass($m) { Write-Host "  PASS: $m" }
function Fail($m) { Write-Host "  FAIL: $m"; $script:fails++ }
function AssertContains($label, $file, $needle) {
  if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Pass $label } else { Fail "$label (missing: $needle)" }
}
function AssertAbsent($label, $file, $needle) {
  if ((Test-Path $file) -and ((Get-Content -Raw $file) -like "*$needle*")) { Fail "$label (present but should be absent: $needle)" } else { Pass $label }
}
function AssertCount($label, $file, $needle, $n) {
  $c = 0
  if (Test-Path $file) { $c = @(Get-Content $file | Where-Object { $_ -like "*$needle*" }).Count }
  if ($c -eq $n) { Pass $label } else { Fail "$label (want $n got $c of: $needle)" }
}
# AssertCountAtLeast: the probe loop logs one line per attempt; only a floor is contractual.
function AssertCountAtLeast($label, $file, $needle, $n) {
  $c = 0
  if (Test-Path $file) { $c = @(Get-Content $file | Where-Object { $_ -like "*$needle*" }).Count }
  if ($c -ge $n) { Pass $label } else { Fail "$label (want >=$n got $c of: $needle)" }
}
# AssertBefore: earlier marker first appears on a LINE above later (earlier ran first).
function AssertBefore($label, $file, $earlier, $later) {
  $lines = @(); if (Test-Path $file) { $lines = @(Get-Content $file) }
  $le = -1; $ll = -1
  for ($i = 0; $i -lt $lines.Count; $i++) {
    if ($le -lt 0 -and $lines[$i] -like "*$earlier*") { $le = $i }
    if ($ll -lt 0 -and $lines[$i] -like "*$later*")   { $ll = $i }
  }
  if ($le -lt 0) { Fail "$label (earlier marker never logged: $earlier)"; return }
  if ($ll -lt 0) { Fail "$label (later marker never logged: $later)"; return }
  if ($le -lt $ll) { Pass $label } else { Fail "$label ($earlier at $le not before $later at $ll)" }
}

$stubPs1 = @'
$a = @($args)
$art   = $env:ART_LOG
$order = $env:ORDER_LOG
$dock  = $env:DOCKER_LOG
$full = ($a -join ' ')
if ($dock)  { Add-Content -LiteralPath $dock -Value $full }
# nginx start marker (docker compose ... up -d nginx) so ordering can be proven.
if ($order -and ($full -match ' up .*nginx')) { Add-Content -LiteralPath $order -Value 'NGINX_UP' }
# Isolated python checks (identity name probe / bundle validation) run via `docker run`.
# The bundle check returns STUB_BUNDLE_RC (default 1 = invalid, forces the regen path, parity
# with the .sh stub). The name probe reports a fresh box.
if ($full -match 'deploy-check.py bundle') {
  if ($order) { Add-Content -LiteralPath $order -Value 'BUNDLE_CHECK' }
  $brc = 1; if ($env:STUB_BUNDLE_RC) { $brc = [int]$env:STUB_BUNDLE_RC }
  exit $brc
}
if ($full -match 'deploy-check.py name') { Write-Output 'fresh'; exit 0 }
# PostgreSQL readiness probe: fail STUB_PG_FAILS times (per-workspace counter), then ready.
if ($full -match 'pg_isready') {
  $cf = $env:PG_COUNT_FILE
  $n = 0
  if ($cf -and (Test-Path $cf)) { $n = [int](Get-Content -Raw $cf) }
  $n++
  if ($cf) { Set-Content -LiteralPath $cf -Value $n }
  $need = 0; if ($env:STUB_PG_FAILS) { $need = [int]$env:STUB_PG_FAILS }
  if ($n -le $need) {
    if ($order) { Add-Content -LiteralPath $order -Value 'PG_PROBE_FAIL' }
    exit 1
  }
  if ($order) { Add-Content -LiteralPath $order -Value 'PG_PROBE_OK' }
  exit 0
}
# Matrix logical-DB existence guard: report present so no CREATE DATABASE is issued.
if ($full -match 'pg_database') { Write-Output '1'; exit 0 }
# artisan invocations: log + controlled rc for the join detect-and-branch.
$idx = [Array]::IndexOf($a, 'artisan')
if ($idx -ge 0) {
  $cmd = ($a[($idx + 1)..($a.Count - 1)]) -join ' '
  if ($art)   { Add-Content -LiteralPath $art -Value $cmd }
  if ($order) { Add-Content -LiteralPath $order -Value "ARTISAN $cmd" }
  $sub = [string]$a[$idx + 1]
  if ($sub -eq 'federation:resume-join') { exit ([int]$env:STUB_RESUME_RC) }
  if ($sub -eq 'cluster:join')           { exit ([int]$env:STUB_CLUSTER_JOIN_RC) }
  if ($sub -eq 'matrix:setup')           { exit ([int]$env:STUB_MATRIX_SETUP_RC) }
  exit 0
}
exit 0
'@

$stubBat = "@echo off`r`npwsh -NoProfile -File `"%~dp0docker_stub.ps1`" %*`r`nexit /b %ERRORLEVEL%`r`n"

# New-Workspace: synthetic .env / .env.example, docker stub on ./bin. $EnvExtra adds .env lines
# (e.g. a COMPOSE_PROJECT_NAME pin) BEFORE deploy.ps1 reads them. -Public also lays down the
# source files the public-Matrix staging block copies (registration/mas-synapse/livekit configs
# and the deploy-check script) so the gate has real files to stage, plus the mas output dir.
function New-Workspace($currentKey, [string[]]$EnvExtra, [switch]$Public) {
  $ws = Join-Path ([System.IO.Path]::GetTempPath()) ("instps_" + [System.Guid]::NewGuid().ToString('N'))
  New-Item -ItemType Directory -Path $ws | Out-Null
  New-Item -ItemType Directory -Path (Join-Path $ws 'bin') | Out-Null
  Copy-Item $deploy (Join-Path $ws 'deploy.ps1')
  Set-Content -LiteralPath (Join-Path $ws '.env.example') -Value "APP_KEY=$exampleKey"
  $envLines = @("APP_KEY=$currentKey")
  if ($EnvExtra) { $envLines += $EnvExtra }
  Set-Content -LiteralPath (Join-Path $ws '.env') -Value $envLines
  Set-Content -LiteralPath (Join-Path $ws 'bin/docker_stub.ps1') -Value $stubPs1
  Set-Content -LiteralPath (Join-Path $ws 'bin/docker.bat')      -Value $stubBat -NoNewline
  if ($Public) {
    New-Item -ItemType Directory -Path (Join-Path $ws 'docker/matrix/mas') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $ws 'docker/matrix/appservice') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $ws 'docker/matrix/conf.d') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $ws 'docker/livekit') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $ws 'scripts/deploy') -Force | Out-Null
    Set-Content -LiteralPath (Join-Path $ws 'docker/matrix/appservice/registration.yaml') -Value 'stub'
    Set-Content -LiteralPath (Join-Path $ws 'docker/matrix/conf.d/20-mas.yaml') -Value 'stub'
    Set-Content -LiteralPath (Join-Path $ws 'docker/livekit/livekit.yaml') -Value 'use_external_ip: true'
    Set-Content -LiteralPath (Join-Path $ws 'scripts/deploy/check_public_matrix.py') -Value 'stub'
  }
  return $ws
}

# Invoke-Case: run deploy.ps1 in $ws with the stub on PATH. $stub carries per-case env
# (Pg failures, resume/join rc). $deployArgs are the deploy.ps1 parameters for the case.
function Invoke-Case($ws, [hashtable]$stub, [string[]]$deployArgs) {
  $env:ART_LOG              = (Join-Path $ws 'art.log')
  $env:ORDER_LOG            = (Join-Path $ws 'order.log')
  $env:DOCKER_LOG           = (Join-Path $ws 'docker.log')
  $env:PG_COUNT_FILE        = (Join-Path $ws 'pg.count')
  $env:STUB_PG_FAILS        = [string]([int]$stub.PgFails)
  $env:STUB_RESUME_RC       = [string]([int]$stub.Resume)
  $env:STUB_CLUSTER_JOIN_RC = [string]([int]$stub.Join)
  $env:STUB_MATRIX_SETUP_RC = [string]([int]$stub.MatrixSetup)
  $env:STUB_BUNDLE_RC       = [string]([int]$stub.Bundle)
  $oldPath = $env:Path
  $env:Path = (Join-Path $ws 'bin') + [IO.Path]::PathSeparator + $oldPath
  try {
    & pwsh -NoProfile -File (Join-Path $ws 'deploy.ps1') @deployArgs *> (Join-Path $ws 'out.log')
    return $LASTEXITCODE
  } finally {
    $env:Path = $oldPath
    Remove-Item Env:\STUB_PG_FAILS, Env:\STUB_RESUME_RC, Env:\STUB_CLUSTER_JOIN_RC, Env:\PG_COUNT_FILE, Env:\STUB_MATRIX_SETUP_RC, Env:\STUB_BUNDLE_RC -ErrorAction SilentlyContinue
  }
}

# --------------------------------------------------------------------------------------------
Write-Host "== (1) PostgreSQL not-ready x3 then ready: TCP probe, retried, migrate after ready =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 3; Resume = 0; Join = 0 } @('-SelfUrl','http://box.invalid:8080')
$ord = Join-Path $ws 'order.log'; $doc = Join-Path $ws 'docker.log'; $art = Join-Path $ws 'art.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains     "TCP probe -h 127.0.0.1"     $doc "pg_isready -h 127.0.0.1"
AssertCountAtLeast "3 not-ready probes retried"  $ord "PG_PROBE_FAIL" 3
AssertContains     "reached ready"               $ord "PG_PROBE_OK"
AssertBefore       "ready before migrate"        $ord "PG_PROBE_OK" "ARTISAN migrate"
# redis_queue is the queue's single home and is NOT behind a profile. Pin it into the stack up
# so it can never be dropped again (WoS 2026-09-08: down redis_queue -> app 500 getaddrinfo).
AssertContains     "stack up includes redis_queue" $doc "up -d --build app postgres redis redis_queue horizon scheduler"
Remove-Item -Recurse -Force $ws

Write-Host "== (2) -PublicUrl config generation FAILURE (matrix:setup non-zero) =="
$ws = New-Workspace $realKey @() -Public
$beforeKey = (Get-Content (Join-Path $ws '.env') | Where-Object { $_ -like 'APP_KEY=*' })
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0; MatrixSetup = 1; Bundle = 1 } `
        @('-PublicUrl','https://earth.example.org','-MediaIp','203.0.113.10','-Project','t2')
$out = Join-Path $ws 'out.log'; $art = Join-Path $ws 'art.log'
if ($rc -eq 1) { Pass "non-zero exit (1)" } else { Fail "non-zero exit (got $rc)" }
AssertContains "generation-failed message"  $out "Public Matrix configuration generation failed"
AssertContains "not started"                 $out "Matrix and MAS were not started"
AssertContains "matrix:setup was attempted"  $art "matrix:setup"
AssertAbsent   "no success banner"           $out "Instance up"
AssertAbsent   "identity not rotated"        $art "federation:init --rotate"
AssertAbsent   "no key regeneration"         $art "key:generate"
$afterKey = (Get-Content (Join-Path $ws '.env') | Where-Object { $_ -like 'APP_KEY=*' })
if ($afterKey -eq $beforeKey) { Pass "APP_KEY preserved" } else { Fail "APP_KEY preserved (got '$afterKey')" }
$stale = @(Get-ChildItem -Path $ws -Directory -Filter '.matrix-deploy.*' -Force -ErrorAction SilentlyContinue).Count
if ($stale -eq 0) { Pass "staging dir cleaned" } else { Fail "staging dir cleaned (found $stale)" }
Remove-Item -Recurse -Force $ws

Write-Host "== (3) -PublicUrl MISSING OUTPUT (matrix:setup ok, bundle validation fails) =="
$ws = New-Workspace $realKey @() -Public
$beforeKey = (Get-Content (Join-Path $ws '.env') | Where-Object { $_ -like 'APP_KEY=*' })
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0; MatrixSetup = 0; Bundle = 1 } `
        @('-PublicUrl','https://earth.example.org','-MediaIp','203.0.113.10','-Project','t3')
$out = Join-Path $ws 'out.log'; $art = Join-Path $ws 'art.log'
if ($rc -eq 1) { Pass "non-zero exit (1)" } else { Fail "non-zero exit (got $rc)" }
AssertContains "validation-failed message"   $out "did not pass validation"
AssertContains "not started"                 $out "Matrix and MAS were not started"
AssertContains "matrix:setup ran (gen ok)"   $art "matrix:setup"
AssertAbsent   "no success banner"           $out "Instance up"
AssertAbsent   "identity not rotated"        $art "federation:init --rotate"
$afterKey = (Get-Content (Join-Path $ws '.env') | Where-Object { $_ -like 'APP_KEY=*' })
if ($afterKey -eq $beforeKey) { Pass "APP_KEY preserved" } else { Fail "APP_KEY preserved (got '$afterKey')" }
$stale = @(Get-ChildItem -Path $ws -Directory -Filter '.matrix-deploy.*' -Force -ErrorAction SilentlyContinue).Count
if ($stale -eq 0) { Pass "staging dir cleaned" } else { Fail "staging dir cleaned (found $stale)" }
Remove-Item -Recurse -Force $ws

Write-Host "== (3v) -PublicUrl VALID existing bundle -> preserve, no matrix:setup, Matrix+MAS started =="
$ws = New-Workspace $realKey @() -Public
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0; MatrixSetup = 0; Bundle = 0 } `
        @('-PublicUrl','https://earth.example.org','-MediaIp','203.0.113.10','-Project','t3v')
$out = Join-Path $ws 'out.log'; $art = Join-Path $ws 'art.log'; $doc = Join-Path $ws 'docker.log'
if ($rc -eq 0) { Pass "exit 0 (valid bundle path completes)" } else { Fail "exit 0 (got $rc)" }
AssertContains "preserve message"            $out "Preserving the existing matched"
AssertAbsent   "no matrix:setup on preserve" $art "matrix:setup"
AssertContains "Matrix+MAS force-recreated"  $doc "up -d --force-recreate matrix mas"
AssertContains "started with validated cfg"  $out "validated public configuration"
Remove-Item -Recurse -Force $ws

Write-Host "== (4) custom project (-Project cga_custom) =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0 } @('-Project','cga_custom','-SelfUrl','http://box.invalid:8080')
$doc = Join-Path $ws 'docker.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "compose -p cga_custom used"      $doc "compose -p cga_custom"
AssertContains ".env pins COMPOSE_PROJECT_NAME"  (Join-Path $ws '.env') "COMPOSE_PROJECT_NAME=cga_custom"
Remove-Item -Recurse -Force $ws

Write-Host "== (5) existing project (.env pin, no -Project): reuse, not the -Prefix default =="
$ws = New-Workspace $realKey @('COMPOSE_PROJECT_NAME=worldbox')
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0 } @('-SelfUrl','http://box.invalid:8080')
$doc = Join-Path $ws 'docker.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "reused pinned project worldbox"  $doc "compose -p worldbox"
AssertAbsent   "did not fall back to -Prefix fc" $doc "compose -p fc "
Remove-Item -Recurse -Force $ws

Write-Host "== (6a) own APP_KEY -> preserve, no generate, no rotate =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0 } @('-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'; $out = Join-Path $ws 'out.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "preserving message"      $out "Preserving the existing APP_KEY"
AssertAbsent   "no key:generate"         $art "key:generate"
AssertAbsent   "no --rotate"             $art "federation:init --rotate"
AssertContains "plain federation:init"   $art "federation:init"
$keyLine = (Get-Content (Join-Path $ws '.env') | Where-Object { $_ -like 'APP_KEY=*' })
if ($keyLine -eq "APP_KEY=$realKey") { Pass "APP_KEY byte-identical" } else { Fail "APP_KEY byte-identical (got '$keyLine')" }
Remove-Item -Recurse -Force $ws

Write-Host "== (6b) example APP_KEY -> generate fresh, init not rotate =="
$ws = New-Workspace $exampleKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0 } @('-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'; $out = Join-Path $ws 'out.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "generating message"      $out "Generating a fresh APP_KEY"
AssertContains "key:generate --force"    $art "key:generate --force"
AssertContains "federation:init ran"     $art "federation:init"
AssertAbsent   "no --rotate on fresh"    $art "federation:init --rotate"
Remove-Item -Recurse -Force $ws

Write-Host "== (7a) rerun --join, resume rc0 -> resume only, no adopt, no rotate =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0 } @('-Join','http://host.invalid:8081','-Key','handle.secret','-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "resume-join ran"         $art "federation:resume-join"
AssertAbsent   "no cluster:join"         $art "cluster:join"
AssertAbsent   "no --rotate"             $art "federation:init --rotate"
Remove-Item -Recurse -Force $ws

Write-Host "== (7b) rerun --join, resume rc3 -> adopt once, no rotate =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 3; Join = 0 } @('-Join','http://host.invalid:8081','-Key','handle.secret','-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'
if ($rc -eq 0) { Pass "exit 0" } else { Fail "exit 0 (got $rc)" }
AssertContains "resume-join tried"       $art "federation:resume-join"
AssertCount    "cluster:join once"       $art "cluster:join" 1
AssertAbsent   "no --rotate"             $art "federation:init --rotate"
Remove-Item -Recurse -Force $ws

Write-Host "== (7c) rerun --join, resume rc4 -> fail loud, no re-adopt, no rotate =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 4; Join = 0 } @('-Join','http://host.invalid:8081','-Key','handle.secret','-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'; $out = Join-Path $ws 'out.log'
if ($rc -ne 0) { Pass "non-zero exit" } else { Fail "non-zero exit (got $rc)" }
AssertContains "resume-join tried"       $art "federation:resume-join"
AssertAbsent   "no silent re-adopt"      $art "cluster:join"
AssertAbsent   "identity not rotated"    $art "federation:init --rotate"
AssertContains "mint recovery printed"   $out "cluster:keys:mint --max-uses=1"
Remove-Item -Recurse -Force $ws

Write-Host "== (7d) rerun --join, resume rc3 then cluster:join rc1 (exhausted key) -> fail loud, mint recovery =="
$ws = New-Workspace $realKey @()
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 3; Join = 1 } @('-Join','http://host.invalid:8081','-Key','handle.secret','-SelfUrl','http://box.invalid:8080')
$art = Join-Path $ws 'art.log'; $out = Join-Path $ws 'out.log'
if ($rc -ne 0) { Pass "non-zero exit" } else { Fail "non-zero exit (got $rc)" }
AssertContains "resume-join tried"       $art "federation:resume-join"
AssertCount    "adopt attempted once"    $art "cluster:join" 1
AssertAbsent   "identity not rotated"    $art "federation:init --rotate"
AssertContains "mint recovery printed"   $out "cluster:keys:mint --max-uses=1"
Remove-Item -Recurse -Force $ws

# (8) -PublicUrl and the dev view-as key (operator order 2026-09-18; parity with the bash
# harness). An ABSENT CGA_IMPERSONATION reads as ON in config/cga.php and launch:assert-clean
# refuses a public launch, so the public deploy writes false when the key is absent and
# leaves a set key alone. The runs stop at the stubbed matrix:setup failure; .env is written first.
Write-Host "== (8a) -PublicUrl, CGA_IMPERSONATION absent -> written false =="
$ws = New-Workspace $realKey @() -Public
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0; MatrixSetup = 1; Bundle = 1 } `
        @('-PublicUrl','https://earth.example.org','-MediaIp','203.0.113.10','-Project','t8a')
AssertCount "key written false once" (Join-Path $ws '.env') "CGA_IMPERSONATION=false" 1
Remove-Item -Recurse -Force $ws

Write-Host "== (8b) -PublicUrl, CGA_IMPERSONATION=false already set -> left alone =="
$ws = New-Workspace $realKey @('CGA_IMPERSONATION=false') -Public
$rc = Invoke-Case $ws @{ PgFails = 0; Resume = 0; Join = 0; MatrixSetup = 1; Bundle = 1 } `
        @('-PublicUrl','https://earth.example.org','-MediaIp','203.0.113.10','-Project','t8b')
AssertCount "one key line, not two" (Join-Path $ws '.env') "CGA_IMPERSONATION=" 1
Remove-Item -Recurse -Force $ws

# (9) get-started.ps1 memory plan (setup flow wave V2): the profile from facts and the ordered
# allocator, the same rule as get-started.sh. Only Configure-HostMemory runs; Docker, .env and
# the output are in-memory stubs.
Write-Host "== (9) get-started.ps1 Configure-HostMemory: profile from facts, allocator, floor stop =="
& {
  $gs = Join-Path $repo 'get-started.ps1'
  $pe = $null; $tk = $null
  $ast = [System.Management.Automation.Language.Parser]::ParseFile($gs, [ref]$tk, [ref]$pe)
  if ($pe.Count) { Fail "get-started.ps1 parses"; return }
  # The sizing function and the pure functions it reads (the web app need, the speech sizes).
  $sizingNames = @('Get-SchedulePeak', 'Get-FpmSet', 'Get-FpmWorkersAt', 'Get-FpmLimitMb', 'Get-AppWorkers', 'Get-AppNeedMb', 'Get-AppFloorMb', 'Get-VoiceSizes', 'Configure-HostMemory')
  foreach ($fn in $ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $sizingNames -contains $n.Name }, $false)) {
    . ([scriptblock]::Create($fn.Extent.Text))
  }
  function Get-EnvValue($key) { if ($script:mset.ContainsKey($key)) { return [string]$script:mset[$key] }; return '' }
  function Set-EnvValue($key, $value) { $script:mset[$key] = [string]$value }
  function Say($m) { $script:mout += "$m`n" }
  function docker {
    $a = $args -join ' '
    if ($a -eq 'info --format {{.MemTotal}}') { return [long]$script:mhost * 1MB }
    if ($a -eq 'info --format {{.NCPU}}') { return 4 }
    if ($a -like '*psql*') { if ($script:mfacts) { return $script:mfacts } ; throw 'no database' }
    return $null
  }
  function Invoke-Mem($hostMb, $settings, $facts) {
    $script:mhost = $hostMb; $script:mset = $settings; $script:mfacts = $facts; $script:mout = ''
    $script:merr = ''
    Push-Location $repo
    try { Configure-HostMemory } catch { $script:merr = "$_" } finally { Pop-Location }
  }
  function Get-CapSum {
    $sum = 0
    foreach ($k in 'POSTGRES_MEM_LIMIT','MEM_HORIZON','MEM_APP','ETL_MEM_LIMIT','MEM_REDIS_CACHE','MEM_REDIS_QUEUE','MEM_MATRIX','MEM_SCHEDULER','MEM_MAS','MEM_NGINX') {
      # A part that is not started (CGA_SCALE_<PART>=0) holds no memory, so its cap is not counted.
      if ($k -eq 'MEM_HORIZON' -and $script:mset['CGA_SCALE_HORIZON'] -eq '0') { continue }
      if ($k -eq 'MEM_SCHEDULER' -and $script:mset['CGA_SCALE_SCHEDULER'] -eq '0') { continue }
      $sum += [int](($script:mset[$k]) -replace '[^0-9]', '')
    }
    return $sum
  }
  # The true start need of the background jobs, stated here again on purpose: the shared pages
  # and the kernel memory (64 MB), and 64 MB for the master, each supervisor and each idle lane
  # (two a pool, one for the last pool).
  $hzSups = (Select-String -Path (Join-Path $repo 'config/horizon.php') -Pattern "^        'supervisor-[a-z0-9-]+' => \[" | Measure-Object).Count
  $hzFloor = 64 + (1 + $hzSups + 2 * $hzSups - 1) * 64
  $loaded = @('db=ok', 'db_mb=30000', 'map_rows=1', 'map_accepted=1', 'geodata_work=0', 'mapping_work=0', 'node_kind=full', 'joined=0')
  $geo    = @('db=ok', 'db_mb=40', 'map_rows=0', 'map_accepted=0', 'geodata_work=1', 'mapping_work=0', 'node_kind=', 'joined=0')

  # 9a: the reported fault state. Map loaded, autoscale_runs empty: serving, not geodata.
  Invoke-Mem 7900 @{} $loaded
  if ($script:mset.CGA_MEM_PROFILE -eq 'serving' -and $script:mset.CGA_MEM_PROFILE_AUTO -eq 'serving') { Pass "9a map loaded -> serving" } else { Fail "9a map loaded gave '$($script:mset.CGA_MEM_PROFILE)'" }
  $pg = [int]($script:mset.POSTGRES_MEM_LIMIT -replace '[^0-9]', ''); $sc = [int]($script:mset.MEM_SCHEDULER -replace '[^0-9]', '')
  if ($pg -gt $sc) { Pass "9a database cap $pg > clock cap $sc" } else { Fail "9a database cap $pg is not above the clock cap $sc" }
  if ((Get-CapSum) -le [int](7900 * 80 / 100)) { Pass "9a caps fit the budget" } else { Fail "9a caps $(Get-CapSum) exceed the budget" }
  if ($script:mset.DERIVED_DB_MB -eq '30000' -and $script:mset.CGA_MAP_LOADED -eq '1') { Pass "9a facts stored" } else { Fail "9a facts not stored" }

  # 9b: geodata work on a home box leads.
  Invoke-Mem 15988 @{} $geo
  if ($script:mset.CGA_MEM_PROFILE -eq 'geodata') { Pass "9b geodata work -> geodata" } else { Fail "9b gave '$($script:mset.CGA_MEM_PROFILE)'" }

  # 9c: a public box stays serving while geodata work runs (the deploy.sh serving rule).
  Invoke-Mem 15988 @{ COMPOSE_FILE = 'docker-compose.yml:docker-compose.public.yml'; CGA_MEM_PROFILE = 'serving'; CGA_MEM_PROFILE_AUTO = 'serving' } $geo
  if ($script:mset.CGA_MEM_PROFILE -eq 'serving' -and $script:mout -like '*public address*') { Pass "9c public box -> serving" } else { Fail "9c public box gave '$($script:mset.CGA_MEM_PROFILE)'" }

  # 9d: an operator pin stays.
  Invoke-Mem 15988 @{ CGA_MEM_PROFILE = 'mapping'; CGA_MEM_PROFILE_AUTO = 'serving' } $loaded
  if ($script:mset.CGA_MEM_PROFILE -eq 'mapping' -and $script:mset.CGA_MEM_PROFILE_AUTO -eq 'serving') { Pass "9d operator pin kept" } else { Fail "9d pin gave '$($script:mset.CGA_MEM_PROFILE)'" }

  # 9e: no database answer and no earlier profile: provisional, from the stored facts.
  Invoke-Mem 7900 @{} $null
  if ($script:mset.CGA_MEM_PROFILE_PROVISIONAL -eq '1' -and $script:mout -like '*provisional*') { Pass "9e provisional profile" } else { Fail "9e provisional mark '$($script:mset.CGA_MEM_PROFILE_PROVISIONAL)'" }

  # 9f: the floors do not fit a 4 GB board: a plain stop, no memory limit written.
  Invoke-Mem 3790 @{} $loaded
  if ($script:merr -like '*too small for the full install*' -and -not $script:mset.ContainsKey('MEM_HORIZON')) { Pass "9f floor stop, no cap written" } else { Fail "9f floor stop: '$($script:merr)'" }
  # 9f2: the same board, installed full by an earlier run (the ledger names its host): no stop.
  # The parts get their start need in the order of the work of the box. The parts the box cannot
  # run without take 2625 MB of the budget of 3032 MB, so 407 MB are left. The clock (start need
  # 576 MB: the tick, the six engine pumps and two branches, Voyager 2026-12-17) and the
  # background jobs do not fit, so they are not started (CGA_SCALE_SCHEDULER=0,
  # CGA_SCALE_HORIZON=0) and keep a cap at their start need: a cap below it makes the part stop
  # and start again without end. With the clock at 320 MB the clock started on this board. The
  # caps of the parts that run stay in the budget.
  Invoke-Mem 3790 @{ DERIVED_HOST_MB = '3790'; COMPOSE_FILE = 'docker-compose.yml:docker-compose.public.yml' } $loaded
  if ($script:merr -eq '' -and $script:mset.ContainsKey('MEM_HORIZON') -and $script:mout -like '*keeps running*') { Pass "9f2 installed box keeps running" } else { Fail "9f2 installed box: '$($script:merr)'" }
  if ((Get-CapSum) -le [int](3790 * 80 / 100)) { Pass "9f2 caps of the running parts fit the budget" } else { Fail "9f2 caps $(Get-CapSum) exceed the budget" }
  $hz = [int]($script:mset.MEM_HORIZON -replace '[^0-9]', '')
  if ($script:mset.CGA_SCALE_HORIZON -eq '0' -and $hz -ge $hzFloor -and $script:mout -like '*are not started: clock, background jobs*') { Pass "9f2 the background jobs are not started and keep a cap at the start need ($hz >= $hzFloor)" } else { Fail "9f2 background jobs: scale '$($script:mset.CGA_SCALE_HORIZON)', cap $hz, floor $hzFloor" }
  $sc = [int]($script:mset.MEM_SCHEDULER -replace '[^0-9]', ''); $pg = [int]($script:mset.POSTGRES_MEM_LIMIT -replace '[^0-9]', '')
  if ($sc -eq 576 -and $script:mset.CGA_SCALE_SCHEDULER -eq '0') { Pass "9f2 the clock is not started and keeps a cap at its start need ($sc)" } else { Fail "9f2 clock: scale '$($script:mset.CGA_SCALE_SCHEDULER)', cap $sc, want 576" }
  if ($pg -ge 1024) { Pass "9f2 the database runs at or above its start need" } else { Fail "9f2 database $pg" }
  # 9f3: a board so small that the database and the web app do not fit: every part gets a share.
  Invoke-Mem 1900 @{ DERIVED_HOST_MB = '1900' } $loaded
  if ($script:merr -eq '' -and $script:mout -like '*in proportion to its start need*' -and $script:mset.CGA_SCALE_HORIZON -ne '0') { Pass "9f3 a 1900 MB installed box shares the budget and says so" } else { Fail "9f3: '$($script:merr)'" }

  # 9g: caps never pass the budget and never fall under a floor, over the host sizes that run.
  foreach ($h in 7800, 7937, 15988, 32090, 64300) {
    Invoke-Mem $h @{} $loaded
    $hz = [int]($script:mset.MEM_HORIZON -replace '[^0-9]', ''); $rq = [int]($script:mset.MEM_REDIS_QUEUE -replace '[^0-9]', '')
    if ($script:merr -eq '' -and (Get-CapSum) -le [int]($h * 80 / 100) -and $rq -ge 240 -and $hz -ge $hzFloor) { Pass "9g $h MB fits, background jobs $hz >= $hzFloor" } else { Fail "9g $h MB: caps $(Get-CapSum), background jobs $hz (floor $hzFloor), error '$($script:merr)'" }
  }

  # 9h: THE VOYAGER CASE (2026-12-16). 7873 MB, 4 cores, map data loaded, a database of 26 GB,
  # six supervisors, the speech services on. The background jobs died 18 times at a 1089 MB cap.
  # Their cap is at or above the true start need, and the database cap is above the clock cap.
  $voyager = @('db=ok', 'db_mb=26592', 'map_rows=1', 'map_accepted=1', 'geodata_work=0', 'mapping_work=0', 'node_kind=full', 'joined=0')
  Invoke-Mem 7873 @{ COMPOSE_FILE = 'docker-compose.yml:docker-compose.voice-assistant.yml' } $voyager
  $hz = [int]($script:mset.MEM_HORIZON -replace '[^0-9]', ''); $pg = [int]($script:mset.POSTGRES_MEM_LIMIT -replace '[^0-9]', ''); $sc = [int]($script:mset.MEM_SCHEDULER -replace '[^0-9]', '')
  if ($script:merr -eq '' -and $script:mset.CGA_MEM_PROFILE -eq 'serving') { Pass "9h Voyager: serving, no stop" } else { Fail "9h Voyager: '$($script:merr)' profile '$($script:mset.CGA_MEM_PROFILE)'" }
  if ($hzSups -eq 6 -and $hzFloor -eq 1216) { Pass "9h six supervisors give a start need of 1216 MB" } else { Fail "9h supervisors $hzSups, start need $hzFloor" }
  if ($hz -ge $hzFloor -and $hz -gt 1089) { Pass "9h background jobs cap $hz >= start need $hzFloor" } else { Fail "9h background jobs cap $hz is below the start need $hzFloor" }
  # Wave V9: the speech services are parts of the plan (before, the plan and the speech limits
  # were 9369 MB together on this 7873 MB box). The start needs are 5397 MB with the web app at
  # its true start need (465 MB), the clock at 576 MB (the tick, the six engine pumps and two
  # branches; Voyager 2026-12-17: at 320 MB the ticks took 25 to 54 seconds) and speech
  # (1364 MB: speech to text starts at its largest measured size, 980 MB). 901 MB are left. The
  # full need of the database is 1662 MB above its start need, so it does not fit. The parts are
  # served strictly in the order of the box's work (Voyager 2026-12-17): the database is first,
  # so it gets all that is left (1024 + 517 = 1541 MB) and the parts after it keep their start
  # needs.
  $vw = [int]($script:mset.VOICE_WHISPER_MEM -replace '[^0-9]', ''); $vl = [int]($script:mset.VOICE_LIVE_MEM -replace '[^0-9]', ''); $vp = [int]($script:mset.VOICE_PIPER_MEM -replace '[^0-9]', ''); $ap = [int]($script:mset.MEM_APP -replace '[^0-9]', '')
  if ($pg -eq 1541 -and $hz -eq $hzFloor -and $ap -eq 465 -and $sc -eq 576) { Pass "9h the database gets all that is left ($pg) and the parts after it keep their start needs" } else { Fail "9h database cap $pg (want 1925), background jobs $hz, web app $ap, clock $sc (want 576)" }
  if ($script:mout -like '*Each part gets what it needs to start. A computer with*' -and $script:mout -like '*The part database is next in the order. It gets all that is left: 1541 MB of its need of*' -and $script:mout -notlike '*in this order: -*') { Pass "9h the plan names the part that gets the rest and prints no empty list" } else { Fail "9h plan text: $($script:mout)" }
  if ($vw -ge 980 -and $vl -ge 256 -and $vp -ge 128) { Pass "9h the speech services are in the plan with their start needs ($vw, $vl, $vp)" } else { Fail "9h speech caps $vw, $vl, $vp" }
  if ($ap -ge 465) { Pass "9h the web app has its start need ($ap >= 465)" } else { Fail "9h web app cap $ap, start need 465" }
  if (((Get-CapSum) + $vw + $vl + $vp) -le [int](7873 * 80 / 100)) { Pass "9h the caps with speech ($((Get-CapSum) + $vw + $vl + $vp)) fit the budget" } else { Fail "9h the caps with speech ($((Get-CapSum) + $vw + $vl + $vp)) exceed the budget" }
  if ($pg -gt $sc -and $sc -ge 576) { Pass "9h database cap $pg > clock cap $sc >= 576" } else { Fail "9h database cap $pg, clock cap $sc" }
  if ((Get-CapSum) -le [int](7873 * 80 / 100)) { Pass "9h caps $(Get-CapSum) fit the budget" } else { Fail "9h caps $(Get-CapSum) exceed the budget" }
  if ($script:mset.CGA_SCALE_HORIZON -ne '0' -and $script:mset.CGA_SCALE_SCHEDULER -ne '0') { Pass "9h every part is started" } else { Fail "9h a part is not started" }
  if ($script:mout -notlike '*The speech services are not in this plan*') { Pass "9h no line says speech is outside the plan" } else { Fail "9h the plan still says speech is outside" }

  # 9i: a stored cap below the start need (the Voyager .env) is measured again on a plain run.
  $stored = @{}; foreach ($k in $script:mset.Keys) { $stored[$k] = $script:mset[$k] }
  $stored['MEM_HORIZON'] = '1089m'
  Invoke-Mem 7873 $stored $voyager
  $hz = [int]($script:mset.MEM_HORIZON -replace '[^0-9]', '')
  if ($hz -ge $hzFloor -and $script:mout -like '*(1089 MB) is below what it needs to start (1216 MB)*') { Pass "9i the stored 1089 MB cap is replaced ($hz) and the reason is said" } else { Fail "9i stored cap: now $hz" }
  # 9j: the same cap set by hand (not in the ledger) is kept, and the script says so.
  $pinned = @{}; foreach ($k in $script:mset.Keys) { $pinned[$k] = $script:mset[$k] }
  $pinned['MEM_HORIZON'] = '1089m'
  $pinned['DERIVED_KEYS'] = (@($pinned['DERIVED_KEYS'] -split ',' | Where-Object { $_ -ne 'MEM_HORIZON' }) -join ',')
  Invoke-Mem 7873 $pinned $voyager
  if ($script:mset.MEM_HORIZON -eq '1089m' -and $script:mout -like '*is set by hand to 1089 MB*') { Pass "9j a cap set by hand is kept and the script says it is too low" } else { Fail "9j pin: '$($script:mset.MEM_HORIZON)'" }
  # 9j2: the same pin written with g (1g = 1024 MB, below 1216) gets the same line, as in get-started.sh.
  $pinned['MEM_HORIZON'] = '1g'
  Invoke-Mem 7873 $pinned $voyager
  if ($script:mset.MEM_HORIZON -eq '1g' -and $script:mout -like '*is set by hand to 1024 MB*') { Pass "9j2 a cap set by hand in g is read and the script says it is too low" } else { Fail "9j2 pin in g: '$($script:mset.MEM_HORIZON)'" }
  # 9j3: a plan that changed in the code (Voyager 2026-12-17: text to speech went from 256 to
  # 512 MB) is applied on a plain run. A value in the ledger follows the code. A value set by
  # hand (not in the ledger) stays. A second run changes nothing.
  $old = @{}; foreach ($k in $stored.Keys) { $old[$k] = $stored[$k] }
  Invoke-Mem 7873 $old $voyager
  $pipeNow = $script:mset.VOICE_PIPER_MEM
  $old = @{}; foreach ($k in $script:mset.Keys) { $old[$k] = $script:mset[$k] }
  $old['VOICE_PIPER_MEM'] = '256m'
  $old['MEM_NGINX'] = '40m'
  $old['DERIVED_KEYS'] = (@($old['DERIVED_KEYS'] -split ',' | Where-Object { $_ -ne 'MEM_NGINX' }) -join ',')
  Invoke-Mem 7873 $old $voyager
  if ($script:mset.VOICE_PIPER_MEM -eq $pipeNow -and $script:mout -like '*The memory plan in the code changed.*' -and $script:mout -like "*Changed VOICE_PIPER_MEM from 256m to $pipeNow.*") { Pass "9j3 a ledger value follows the code on a plain run ($pipeNow) and the change is named" } else { Fail "9j3 ledger value: '$($script:mset.VOICE_PIPER_MEM)', want '$pipeNow'" }
  if ($script:mset.MEM_NGINX -eq '40m') { Pass "9j3 a value set by hand stays" } else { Fail "9j3 hand value: '$($script:mset.MEM_NGINX)'" }
  $again = @{}; foreach ($k in $script:mset.Keys) { $again[$k] = $script:mset[$k] }
  Invoke-Mem 7873 $again $voyager
  if ($script:mout -notlike '*The memory plan in the code changed.*') { Pass "9j3 a second run changes nothing" } else { Fail "9j3 the second run changed the plan again" }

  # 9k: the choice does not depend on the place of a part in the order (review 2026-12-16). A
  # public box with a budget of 3500 or 3700 MB: the background jobs fit at their turn and the
  # parts after them did not. Without the background jobs the start needs (2608 MB) fit.
  foreach ($h in 4375, 4625) {
    Invoke-Mem $h @{ DERIVED_HOST_MB = "$h"; COMPOSE_FILE = 'docker-compose.yml:docker-compose.public.yml' } $loaded
    $low = @()
    foreach ($kv in @(@('POSTGRES_MEM_LIMIT',1024), @('MEM_APP',128), @('ETL_MEM_LIMIT',96), @('MEM_SCHEDULER',576), @('MEM_REDIS_CACHE',128), @('MEM_REDIS_QUEUE',240), @('MEM_MATRIX',128), @('MEM_MAS',128), @('MEM_NGINX',32), @('MEM_LIVEKIT',256), @('MEM_EDGE',128))) {
      if ([int](("$($script:mset[$kv[0]])") -replace '[^0-9]', '') -lt $kv[1]) { $low += "$($kv[0])=$($script:mset[$kv[0]])" }
    }
    if ($script:merr -eq '' -and $low.Count -eq 0 -and $script:mset.CGA_SCALE_HORIZON -eq '0' -and $script:mout -notlike '*in proportion to its start need*') { Pass "9k $h MB: the background jobs are not started and every other part holds its start need" } else { Fail "9k $h MB: below the start need: $($low -join ', '); scale '$($script:mset.CGA_SCALE_HORIZON)'; error '$($script:merr)'" }
  }
}

Write-Host ""
if ($script:fails -eq 0) {
  Write-Host "ALL INSTALLER CONTRACT CASES PASSED (pwsh)"
  exit 0
} else {
  Write-Host "$($script:fails) ASSERTION(S) FAILED (pwsh)"
  exit 1
}
