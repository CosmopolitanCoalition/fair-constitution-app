$ErrorActionPreference = 'Stop'
# Evaluate only the real sizing function. Docker, logging and .env I/O are
# in-memory stubs; the installer body is never executed.
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
Set-Location -LiteralPath $repo
$parseErrors = $null; $tokens = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $repo 'get-started.ps1'), [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count) { throw ($parseErrors | Out-String) }
# The sizing function and the pure functions it reads (the web app need, the speech sizes).
$sizingNames = @('Get-SchedulePeak', 'Get-FpmSet', 'Get-FpmWorkersAt', 'Get-FpmLimitMb', 'Get-AppWorkers', 'Get-AppNeedMb', 'Get-AppFloorMb', 'Get-VoiceSizes', 'Configure-HostMemory')
foreach ($fn in $ast.FindAll({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $sizingNames -contains $node.Name }, $false)) {
    . ([scriptblock]::Create($fn.Extent.Text))
}
function Get-EnvValue($key) { if ($script:settings.ContainsKey($key)) { return [string]$script:settings[$key] }; return '' }
function Set-EnvValue($key, $value) { $script:settings[$key] = [string]$value }
function Say($message) { }
function docker {
    if (($args -join ' ') -eq 'info --format {{.MemTotal}}') { return [long]$script:hostMb * 1MB }
    if (($args -join ' ') -eq 'info --format {{.NCPU}}') { return 8 }
    # The facts query of the memory profile (setup flow wave V2, W-0793): one psql call, one fact per line.
    if (($args -join ' ') -like 'compose exec -T postgres psql*') {
        return @('db=ok', 'db_mb=0', 'map_rows=0', 'map_accepted=0', 'geodata_work=0', "mapping_work=$($script:hasAutoscale)", 'node_kind=', 'joined=0')
    }
    throw "Unexpected Docker command: $args"
}
$Rederive = $true
$cases = 0
$stops = 0
foreach ($size in @(920, 1900, 3790, 7800, 3916, 7937, 15988, 32090, 64300, 96500, 128700, 193000)) {
    foreach ($profile in @('geodata', 'mapping', 'serving')) {
        $script:hostMb = $size
        $script:hasAutoscale = [int]($profile -eq 'mapping')
        $script:settings = @{ CGA_MEM_PROFILE=$profile; COMPOSE_FILE='docker-compose.yml:docker-compose.public.yml' }
        # The floor rule (W-0793): a host whose budget cannot hold every floor stops before any
        # limit is written. Such a host must be small; a host of 7800 MB or more never stops.
        try { Configure-HostMemory } catch {
            if ("$_" -notlike '*too small for the full install*') { throw }
            if ($size -ge 7800) { throw "A $size MB host stopped at the floor rule: $_" }
            if ($settings.ContainsKey('MEM_REDIS_QUEUE')) { throw "The floor stop wrote a memory limit: $size/$profile" }
            $stops++
            continue
        }
        $cap = [int]($settings.MEM_REDIS_QUEUE -replace '[^0-9]', '')
        $data = [int]($settings.REDIS_QUEUE_MAXMEMORY -replace '[^0-9]', '')
        if ($data * 5 -gt $cap * 2 -or $data -le 0 -or $cap -gt 2048) { throw "Persistence headroom failed: $size/$profile cap=$cap data=$data" }
        if ($size -ge 7937 -and $data -lt 192) { throw "Funded queue lost its minimum: $size/$profile" }
        $cases++
    }
}
$script:hostMb = 128700; $script:hasAutoscale = 1
$script:settings = @{ CGA_MEM_PROFILE='geodata' }
Configure-HostMemory
if ($settings.CGA_MEM_PROFILE -ne 'mapping') { throw 'Re-derive must redetect automatic profiles.' }
$script:settings = @{ CGA_MEM_PROFILE='open' }
Configure-HostMemory
if ($settings.CGA_MEM_PROFILE -ne 'open' -or $settings.REDIS_QUEUE_MAXMEMORY -ne '512mb') { throw 'Open profile must keep its existing data limit.' }
$script:settings = @{ CGA_MEM_PROFILE='serving'; MEM_REDIS_QUEUE='2500m'; DERIVED_KEYS='REDIS_QUEUE_MAXMEMORY' }
Configure-HostMemory
if ($settings.MEM_REDIS_QUEUE -ne '2500m' -or $settings.CGA_MEM_PROFILE -ne 'serving') { throw 'Operator pins must be retained.' }
if ($stops -eq 0) { throw "No small host reached the floor stop." }
# An installed full box (the ledger names its host) below the floors keeps running: no stop,
# and the queue keeps its persistence headroom.
$kept = 0
foreach ($size in @(1900, 3790, 3916)) {
    foreach ($profile in @('geodata', 'mapping', 'serving')) {
        $script:hostMb = $size
        $script:hasAutoscale = [int]($profile -eq 'mapping')
        $script:settings = @{ CGA_MEM_PROFILE=$profile; COMPOSE_FILE='docker-compose.yml:docker-compose.public.yml'; DERIVED_HOST_MB="$size" }
        Configure-HostMemory
        $cap = [int]($settings.MEM_REDIS_QUEUE -replace '[^0-9]', '')
        $data = [int]($settings.REDIS_QUEUE_MAXMEMORY -replace '[^0-9]', '')
        if ($cap -le 0 -or $data * 5 -gt $cap * 2) { throw "Installed box lost its queue: $size/$profile cap=$cap data=$data" }
        $kept++
    }
}
# THE VOYAGER CASE (2026-12-16): 7873 MB, map data loaded (the facts stub gives no map, so the
# stored fact and profile are set), six supervisors. The background jobs get at least their true
# start need (the whole idle tree), the database cap is above the clock cap, and the queue keeps
# its persistence headroom.
$sups = (Select-String -Path 'config/horizon.php' -Pattern "^        'supervisor-[a-z0-9-]+' => \[" | Measure-Object).Count
$hzFloor = 64 + (1 + $sups + 2 * $sups - 1) * 64
foreach ($size in @(7873, 7937, 15988, 64300)) {
    foreach ($profile in @('geodata', 'mapping', 'serving')) {
        $script:hostMb = $size
        $script:hasAutoscale = [int]($profile -eq 'mapping')
        $script:settings = @{ CGA_MEM_PROFILE=$profile; COMPOSE_FILE='docker-compose.yml:docker-compose.voice-assistant.yml' }
        Configure-HostMemory
        $hz = [int]($settings.MEM_HORIZON -replace '[^0-9]', '')
        if ($hz -lt $hzFloor) { throw "Background jobs below their start need: $size/$profile cap=$hz floor=$hzFloor" }
        if ($settings.CGA_SCALE_HORIZON -eq '0') { throw "Background jobs not started on a host that holds them: $size/$profile" }
    }
}
$script:hostMb = 7873; $script:hasAutoscale = 0
$script:settings = @{ CGA_MEM_PROFILE='serving'; CGA_MEM_PROFILE_PIN='1'; DERIVED_DB_MB='26592'; CGA_MAP_LOADED='1'; COMPOSE_FILE='docker-compose.yml:docker-compose.voice-assistant.yml' }
Configure-HostMemory
$hz = [int]($settings.MEM_HORIZON -replace '[^0-9]', ''); $pg = [int]($settings.POSTGRES_MEM_LIMIT -replace '[^0-9]', ''); $sc = [int]($settings.MEM_SCHEDULER -replace '[^0-9]', ''); $rq = [int]($settings.MEM_REDIS_QUEUE -replace '[^0-9]', '')
if ($sups -eq 6 -and $hzFloor -ne 1216) { throw "Six supervisors must give a start need of 1216 MB, got $hzFloor" }
if ($hz -lt $hzFloor) { throw "Voyager: background jobs cap $hz is below the start need $hzFloor" }
if ($pg -le $sc) { throw "Voyager: database cap $pg is not above the clock cap $sc" }
if ($rq -lt 240) { throw "Voyager: the queue lost its start need: $rq" }
# THE CLOCK FLOOR (Voyager 2026-12-17): the tick, the six engine pumps and two branches,
# 64 + 8 x 64 = 576 MB. With the pumps off (CGA_ENGINE_PUMPS=false) it is 64 + 4 x 64 = 320 MB.
if ($sc -lt 576) { throw "Voyager: the clock cap is $sc MB, below its start need of 576 MB with six engine pumps" }
# An installed 3790 MB public box (budget 3032 MB): the parts the box cannot run without take
# 2625 MB and 407 MB are left. With the pumps on the clock (576 MB) is not started; with the
# pumps off it starts at 320 MB.
foreach ($pumps in @('true', 'false')) {
    $script:hostMb = 3790; $script:hasAutoscale = 0
    $script:settings = @{ CGA_MEM_PROFILE='serving'; COMPOSE_FILE='docker-compose.yml:docker-compose.public.yml'; DERIVED_HOST_MB='3790'; CGA_ENGINE_PUMPS=$pumps }
    Configure-HostMemory
    $c = [int]($settings.MEM_SCHEDULER -replace '[^0-9]', '')
    if ($pumps -eq 'true' -and ($c -ne 576 -or $settings.CGA_SCALE_SCHEDULER -ne '0')) { throw "3790 MB, pumps on: the clock cap is $c MB and scale '$($settings.CGA_SCALE_SCHEDULER)', want 576 and not started" }
    if ($pumps -eq 'false' -and ($c -ne 320 -or $settings.CGA_SCALE_SCHEDULER -eq '0')) { throw "3790 MB, pumps off: the clock cap is $c MB and scale '$($settings.CGA_SCALE_SCHEDULER)', want 320 and started" }
    if ($pumps -eq 'false') { $scOff = $c }
}
Write-Output "Voyager case passed: background jobs $hz MB (start need $hzFloor), database $pg MB, clock $sc MB (3790 MB box with the pumps off $scOff MB), queue $rq MB."
Write-Output "Queue Redis sizing passed: $cases host/profile cases, $stops floor stops, $kept installed small boxes kept running, automatic profile redetection, open profile and operator pins."
