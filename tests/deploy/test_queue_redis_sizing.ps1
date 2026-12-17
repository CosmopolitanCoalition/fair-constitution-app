$ErrorActionPreference = 'Stop'
# Evaluate only the real sizing function. Docker, logging and .env I/O are
# in-memory stubs; the installer body is never executed.
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
Set-Location -LiteralPath $repo
$parseErrors = $null; $tokens = $null
$ast = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $repo 'get-started.ps1'), [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count) { throw ($parseErrors | Out-String) }
$fn = $ast.Find({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Configure-HostMemory' }, $true)
. ([scriptblock]::Create($fn.Extent.Text))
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
Write-Output "Queue Redis sizing passed: $cases host/profile cases, $stops floor stops, $kept installed small boxes kept running, automatic profile redetection, open profile and operator pins."
