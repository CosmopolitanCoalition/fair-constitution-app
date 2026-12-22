param(
    # state: read only. update: start what is off, apply the database changes, build the interface
    # when it is old, restart the app parts, check the health.
    [ValidateSet('state', 'update')][string]$Action = 'state',
    # The app folder of this box (default: the repository this script is in).
    [string]$Folder = '',
    [string]$Box = 'box-five',
    # Run the practice proof after the update (flows:prove-practice): every guided flow is walked
    # in practice inside a rehearsal that is rolled back.
    [switch]$Proof,
    # Leave the interface as it is (for a desk that builds it in another step).
    [switch]$NoInterface
)

# box_five.ps1 (W-1025): the Windows machine that holds the code is the fifth box of the fleet.
#
# The other boxes are updated over ssh with box_update.sh: they fetch the code. This machine IS
# where the code is written, so this script never fetches, never switches a branch and never
# resets a file. It makes the app that runs here match the code that is here:
#
#   docker      Docker Desktop answers (update: it is started when it is off)
#   parts       the parts of the app run (update: docker compose up -d)
#   image       the image of the app is made from the build files of this code (update: it is built)
#   migrate     no database change is pending (update: php artisan migrate --force)
#   interface   the built interface is not older than its source files (update: it is built)
#   restart     update only: the app, the caches, horizon and the scheduler
#   health      the web page /up answers, the database changes are applied, the interface is current
#   proof       update with -Proof: the practice proof
#
# Progress lines go to the screen. The LAST line of standard output is one line of JSON, with the
# same names as box_update.sh and four more:
#   {"box","from","to","state","version","commit","healthy","seconds","step","pending","interface","image","proof"}
# state: state | updated | unchanged | failed. "commit" is the code version for the Status tab.
# Exit code: 0 healthy (state, updated or unchanged); 1 not healthy or a failed step.
#
#   powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1
#   powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1 -Action update -Proof
#
# Settings for the tests (environment): BOX_FIVE_UP_URL (the health address), BOX_FIVE_WAIT
# (seconds to wait for Docker and for the web page, default 300), BOX_FIVE_STEP (seconds between
# two tries, default 5).

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
if ($Folder -eq '') { $Folder = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $MyInvocation.MyCommand.Path))) }
$Folder = [System.IO.Path]::GetFullPath($Folder)
if ($Box -notmatch '^[A-Za-z0-9._-]{1,40}$') { Write-Host 'The box name is not plain.'; exit 1 }
if (-not (Test-Path -LiteralPath (Join-Path $Folder 'docker-compose.yml'))) { Write-Host "No app at $Folder (no docker-compose.yml)."; exit 1 }
Set-Location -LiteralPath $Folder
$T0 = Get-Date
$Wait = 300; if ($env:BOX_FIVE_WAIT -match '^\d+$') { $Wait = [int]$env:BOX_FIVE_WAIT }
$Pause = 5; if ($env:BOX_FIVE_STEP -match '^\d+$') { $Pause = [int]$env:BOX_FIVE_STEP }

function Say([string]$m) { Write-Host ("[{0} {1,5:N0}s] {2}" -f $Box, ((Get-Date) - $T0).TotalSeconds, $m) }
# Run PROGRAM ARGS...: returns @{ rc; out } and never throws on error text.
function Run {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try { $program = $args[0]; $rest = @($args | Select-Object -Skip 1); $out = @(& $program @rest 2>&1 | ForEach-Object { "$_" }); return @{ rc = $LASTEXITCODE; out = $out } }
    catch { return @{ rc = 1; out = @($_.Exception.Message) } } finally { $ErrorActionPreference = $prev }
}
function Get-EnvPort {
    $port = 8080
    $file = Join-Path $Folder '.env'
    if (Test-Path -LiteralPath $file) {
        foreach ($l in [System.IO.File]::ReadAllLines($file)) { if ($l -match '^\s*NGINX_HOST_PORT\s*=\s*"?(?:[0-9.]+:)?(\d+)') { $port = [int]$Matches[1] } }
    }
    return $port
}
function Get-Commit { $r = Run git rev-parse HEAD; if ($r.rc -eq 0 -and $r.out.Count -gt 0) { return ("" + $r.out[0]).Trim() }; return '' }
function Test-Docker { return ((Run docker info).rc -eq 0) }
# Get-Pending: the number of database changes that are not applied, or -1 when it cannot be read.
# A list that cannot be read is never "none".
function Get-Pending {
    $r = Run docker compose exec -T app php artisan migrate:status
    if ($r.rc -ne 0 -or @($r.out | Where-Object { $_ -cmatch '(Ran|Pending)\s*$' }).Count -eq 0) { return -1 }
    # The state is the last word of a line. The name of a change can hold the word "pending".
    return @($r.out | Where-Object { $_ -cmatch 'Pending\s*$' }).Count
}
# Get-Interface: current | old | missing. Old: a source file of the interface is newer than the build.
function Get-Interface {
    $manifest = Join-Path $Folder 'public\build\manifest.json'
    if (-not (Test-Path -LiteralPath $manifest)) { return 'missing' }
    $built = (Get-Item -LiteralPath $manifest).LastWriteTimeUtc
    foreach ($p in @('resources\js', 'resources\css', 'resources\views', 'scripts\i18n', 'package.json', 'package-lock.json', 'vite.config.js')) {
        $full = Join-Path $Folder $p
        if (-not (Test-Path -LiteralPath $full)) { continue }
        $newer = Get-ChildItem -LiteralPath $full -Recurse -File -ErrorAction SilentlyContinue | Where-Object { $_.LastWriteTimeUtc -gt $built } | Select-Object -First 1
        if ($newer) { return 'old' }
    }
    return 'current'
}
# Get-ImageFiles: the build files of the images of the app parts. Get-ImagePrint: one short text that
# changes when any of them changes.
$ImageFiles = @('docker\php\Dockerfile', 'docker\etl\Dockerfile')
$ImageStamp = Join-Path $Folder 'storage\framework\cache\box-five-image.txt'
function Get-ImagePrint {
    $text = ''
    foreach ($p in $ImageFiles) {
        $full = Join-Path $Folder $p
        if (Test-Path -LiteralPath $full) { $text += $p + '=' + (Get-FileHash -LiteralPath $full -Algorithm SHA256).Hash + ';' }
    }
    return $text
}
# Get-Image: current | old | unknown. Current: this script built the image from these build files, or
# the image is newer than the last change of the build files in the code history. "docker compose
# up -d" alone keeps an old image, and the app then lacks the programs a newer build file adds.
function Get-Image {
    $print = Get-ImagePrint
    if ($print -eq '') { return 'current' }
    if ((Test-Path -LiteralPath $ImageStamp) -and ([System.IO.File]::ReadAllText($ImageStamp).Trim() -eq $print)) { return 'current' }
    $r = Run docker compose images -q app
    $id = @($r.out | Where-Object { $_ -match '^(sha256:)?[0-9a-f]{12,64}$' }) | Select-Object -First 1
    if ($r.rc -ne 0 -or -not $id) { return 'unknown' }
    $made = Run docker image inspect --format '{{.Created}}' $id
    $change = Run git log -1 --format=%cI -- docker/php/Dockerfile docker/etl/Dockerfile
    try {
        $madeAt = [DateTimeOffset]::Parse(("" + $made.out[0]).Trim(), [Globalization.CultureInfo]::InvariantCulture)
        $changeAt = [DateTimeOffset]::Parse(("" + $change.out[0]).Trim(), [Globalization.CultureInfo]::InvariantCulture)
    } catch { return 'unknown' }
    if ($madeAt -lt $changeAt) { return 'old' }
    return 'current'
}
function Test-Up {
    $url = "http://localhost:$(Get-EnvPort)/up"
    if ($env:BOX_FIVE_UP_URL) { $url = $env:BOX_FIVE_UP_URL }
    try { return ([int](Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 10).StatusCode -eq 200) } catch { return $false }
}
function Get-Version {
    $r = Run docker compose exec -T app php artisan node:version --json
    if ($r.rc -ne 0) { return '' }
    foreach ($l in $r.out) { if ($l -match '"version"\s*:\s*"([^"]*)"') { return $Matches[1] } }
    return ''
}
function Finish([string]$state, [string]$step, [string]$from, [string]$proof) {
    $pending = -1; $up = $false; $version = ''; $image = 'unknown'
    if (Test-Docker) { $pending = Get-Pending; $up = Test-Up; $version = Get-Version; $image = Get-Image }
    $interface = Get-Interface
    $healthy = ($up -and $pending -eq 0 -and $interface -eq 'current' -and $image -ne 'old' -and $state -ne 'failed' -and $proof -ne 'failed')
    $commit = Get-Commit
    $o = [ordered]@{ box = $Box; from = $from; to = $commit; state = $state; version = $version; commit = $commit; healthy = $healthy
        seconds = [int]((Get-Date) - $T0).TotalSeconds; step = $step; pending = $pending; interface = $interface; image = $image; proof = $proof }
    Write-Output ($o | ConvertTo-Json -Compress)
    if ($healthy) { exit 0 }
    exit 1
}
function Fail([string]$step, [string]$why, [string]$from) { Say ("STOPPED at {0}: {1}" -f $step, $why); Finish 'failed' $step $from 'not run' }

$from = Get-Commit
if ($Action -eq 'state') {
    Say ("Reading the state of the app in {0}. Nothing is changed." -f $Folder)
    Finish 'state' 'state' $from 'not run'
}

$changed = $false
Say 'docker: checking that Docker Desktop answers'
if (-not (Test-Docker)) {
    $exe = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
    if (Test-Path -LiteralPath $exe) { Say 'docker: starting Docker Desktop'; Start-Process -FilePath $exe | Out-Null }
    $waited = 0
    while (-not (Test-Docker)) {
        if ($waited -ge $Wait) { Fail 'docker' 'Docker Desktop does not answer. Open Docker Desktop and wait until it says "Engine running".' $from }
        Start-Sleep -Seconds $Pause; $waited += [Math]::Max(1, $Pause)
    }
    $changed = $true
}
$image = Get-Image
Say ("image: the image of the app is {0}" -f $image)
if ($image -eq 'old') {
    $r = Run docker compose build
    if ($r.rc -ne 0) { Fail 'image' ('The image build failed: ' + ($r.out | Select-Object -Last 1)) $from }
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $ImageStamp) | Out-Null
    [System.IO.File]::WriteAllText($ImageStamp, (Get-ImagePrint))
    $changed = $true
}
Say 'parts: starting the parts of the app that are off'
$r = Run docker compose up -d
if ($r.rc -ne 0) { Fail 'parts' ('docker compose up -d failed: ' + ($r.out | Select-Object -Last 1)) $from }
$waited = 0
while ((Run docker compose exec -T app test -f vendor/autoload.php).rc -ne 0) {
    if ($waited -ge $Wait) { Fail 'parts' 'The app part did not get ready.' $from }
    Start-Sleep -Seconds $Pause; $waited += [Math]::Max(1, $Pause)
}
$pending = Get-Pending
Say ("migrate: {0} database changes are pending" -f $(if ($pending -lt 0) { 'an unknown number of' } else { $pending }))
if ($pending -ne 0) {
    $r = Run docker compose exec -T app php artisan migrate --force
    if ($r.rc -ne 0) { Fail 'migrate' ('migrate failed: ' + ($r.out | Select-Object -Last 1)) $from }
    $changed = $true
    $pending = Get-Pending
    if ($pending -ne 0) { Fail 'migrate' 'Database changes are still pending after migrate.' $from }
}
$interface = Get-Interface
Say ("interface: the built interface is {0}" -f $interface)
if ($interface -ne 'current' -and -not $NoInterface) {
    # The build runs on this machine (Node of Windows), where the memory is; the app parts read public/build.
    if (-not (Get-Command npm -ErrorAction SilentlyContinue)) { Fail 'interface' 'The interface is old and this machine has no npm to build it.' $from }
    if (-not (Test-Path -LiteralPath (Join-Path $Folder 'node_modules'))) {
        $r = Run npm ci
        if ($r.rc -ne 0) { Fail 'interface' ('npm ci failed: ' + ($r.out | Select-Object -Last 1)) $from }
    }
    $r = Run npm run build
    if ($r.rc -ne 0) { Fail 'interface' ('The interface build failed: ' + ($r.out | Select-Object -Last 1)) $from }
    $changed = $true
    if ((Get-Interface) -ne 'current') { Fail 'interface' 'The interface is still old after the build.' $from }
}
if ($changed) {
    Say 'restart: the app, the caches, horizon and the scheduler'
    $r = Run docker compose exec -T app php artisan optimize:clear
    if ($r.rc -ne 0) { Fail 'restart' 'The caches could not be cleared.' $from }
    $r = Run docker compose restart app horizon scheduler
    if ($r.rc -ne 0) { Fail 'restart' ('The restart failed: ' + ($r.out | Select-Object -Last 1)) $from }
}
Say 'health: waiting for the web page'
$waited = 0
while (-not (Test-Up)) {
    if ($waited -ge $Wait) { Fail 'health' 'The web page /up does not answer.' $from }
    Start-Sleep -Seconds $Pause; $waited += [Math]::Max(1, $Pause)
}
$proofState = 'not run'
if ($Proof) {
    Say 'proof: the practice proof (every guided flow, in a rehearsal that is rolled back)'
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    & docker compose exec -T app php artisan flows:prove-practice 2>&1 | ForEach-Object { Write-Host ("      | {0}" -f $_) }
    $proofState = if ($LASTEXITCODE -eq 0) { 'passed' } else { 'failed' }
    $ErrorActionPreference = $prev
    Say ("proof: {0}" -f $proofState)
}
Finish $(if ($changed) { 'updated' } else { 'unchanged' }) $(if ($proofState -eq 'failed') { 'proof' } else { 'done' }) $from $proofState
