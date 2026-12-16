param(
    # Accepted for older guides. The installer no longer asks for a map-data
    # folder (W-0610): the map data page in the app gets the map data.
    [switch]$Reconfigure,
    # Re-derive host-sized values after a resize (operator order 2026-08-30,
    # the cloud-box enabler): re-measures the host and overwrites every value
    # still listed in the .env DERIVED_KEYS ledger, reports what changed, and
    # stops. Hand-pinned values (edited AND removed from DERIVED_KEYS) are
    # never clobbered. Recreate postgres / redis_queue afterwards.
    [switch]$Rederive,
    # Start without checking for a code update. A box that takes code only on
    # the desk's word (GOOD TO PULL) sets CGA_NO_PULL=1 in .env once, or in the
    # shell; every run then skips the update check. -Rederive skips it always.
    [switch]$NoPull,
    # The light install for a small computer (the same choice as get-started.sh --light): the
    # prebuilt image and interface of a release, nothing built. Needs bash (Git for Windows).
    [switch]$Light,
    # The full install, even on a small computer (get-started.sh --full).
    [switch]$Full
)

# Cosmopolitan Governance App - get started (Windows 10/11)
#
# Installs nothing by hand: it checks Docker, downloads the app, measures the
# host, starts every part, and opens the setup page. It does not ask for a
# map-data folder: the map data page in the app gets the map data.
#
# Run from anywhere (downloads the app for you). Download this file, read it, then run it
# (lane sec-box, W-0661: nothing from the network is piped into a shell):
#   irm https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.ps1 -OutFile get-started.ps1
#   notepad get-started.ps1
#   powershell -ExecutionPolicy Bypass -File .\get-started.ps1
#
# Or, if you already downloaded the code, run it from inside that folder:
#   .\get-started.ps1              (first run, or normal start)
#   .\get-started.ps1 -Reconfigure (accepted for older guides; the map-data question is gone)
#   .\get-started.ps1 -Light       (the light install: prebuilt image and interface, nothing built)
#   .\get-started.ps1 -Full        (the full install, even on a small computer)
#
# A FIRST install on a computer below the full set's memory need chooses the light install by
# itself (the rule of scripts/install/light_lib.sh, cga_install_mode). When no release is
# published, it takes the full install and says so. An installed box keeps its kind.
#
# Works in stock Windows PowerShell 5.1 and PowerShell 7. To point the app at a
# map-data folder (automation), set $env:CGA_ARCHIVE_PATH before running.

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'   # progress bars slow downloads badly in PowerShell 5.1
try {
    [Net.ServicePointManager]::SecurityProtocol = `
        [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
} catch { }

$Repo   = 'CosmopolitanCoalition/fair-constitution-app'
$Branch = 'main'

function Say([string]$msg) { Write-Host $msg -ForegroundColor Cyan }

# The terminal text of the setup flow (setup flow W-0770, wave V2): the same file as get-started.sh,
# scripts/install/setup_text.env. Txt KEY FALLBACK [@{ NAME = value }] returns the line KEY of that
# file when the file is in the current folder, and the fallback otherwise (the Docker check runs
# before the code is downloaded). Each fallback is the same text as its line in the file
# (tests/Feature/SetupInstallerTextTest.php checks that). Every {NAME} of the table is filled in.
function Txt([string]$key, [string]$fallback, [hashtable]$fill) {
    $text = $fallback
    $file = Join-Path (Get-Location).Path 'scripts/install/setup_text.env'
    if (Test-Path -LiteralPath $file -PathType Leaf) {
        foreach ($line in [System.IO.File]::ReadAllLines($file)) {
            if ($line.StartsWith("$key=")) { $text = $line.Substring($key.Length + 1); break }
        }
    }
    if ($fill) { foreach ($k in $fill.Keys) { $text = $text.Replace('{' + $k + '}', [string]$fill[$k]) } }
    return $text
}

# Read a line from the console. Returns $default when non-interactive or blank.
# Works in an interactive PowerShell window (Read-Host reads the console);
# degrades to $default in automation.
function Ask([string]$prompt, [string]$default) {
    if (-not [Environment]::UserInteractive) { return $default }
    try {
        $ans = Read-Host $prompt
    } catch { return $default }
    if ([string]::IsNullOrWhiteSpace($ans)) { return $default }
    return $ans.Trim()
}

function Get-EnvValue([string]$key) {
    if (-not (Test-Path '.env')) { return '' }
    $m = Select-String -Path '.env' -Pattern ("^\s*" + [regex]::Escape($key) + "\s*=(.*)$") | Select-Object -First 1
    if ($m) { return $m.Matches[0].Groups[1].Value.Trim() }
    return ''
}

function Set-EnvValue([string]$key, [string]$value) {
    $lines = @(Get-Content '.env')
    $found = $false
    $out = foreach ($l in $lines) {
        if ($l -match ("^\s*" + [regex]::Escape($key) + "\s*=")) { $found = $true; "$key=$value" }
        else { $l }
    }
    if (-not $found) { $out = @($out) + "$key=$value" }
    Set-Content '.env' $out
}

# Run docker (a native command) WITHOUT letting its normal progress output abort
# the script. docker streams all of its build/pull and "Container Running" progress
# to stderr, and Windows PowerShell 5.1 promotes the FIRST stderr line from a native
# command to a TERMINATING error while $ErrorActionPreference = 'Stop' - which killed
# the run on the first "Image ... Building" line of a cold build. Relax the preference
# just for the call (docker's own exit code is the real signal, read via $LASTEXITCODE),
# and print its progress as plain lines instead of scary red NativeCommandError records.
function Invoke-Docker {
    $prev = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & docker @args 2>&1 | ForEach-Object {
            # Native stderr arrives as ErrorRecords; the raw line is Exception.Message
            # (empty for docker's blank progress lines) - ToString() would print the
            # exception TYPE name for those, so use the message.
            if ($_ -is [System.Management.Automation.ErrorRecord]) { Write-Host $_.Exception.Message }
            else { Write-Host $_ }
        }
    } finally {
        $ErrorActionPreference = $prev
    }
}

# git is a native command too - clone/fetch/pull all narrate PROGRESS on stderr
# and would abort the script under 'Stop' exactly like docker (see Invoke-Docker).
function Invoke-Git {
    $prev = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & git @args 2>&1 | ForEach-Object {
            if ($_ -is [System.Management.Automation.ErrorRecord]) { Write-Host $_.Exception.Message }
            else { Write-Host $_ }
        }
    } finally {
        $ErrorActionPreference = $prev
    }
}

# Map data (W-0610, map-sources lane). The installer never asks for a map-data
# folder. The map data section in the app (Settings, What runs where, Map data) shows where the map
# data comes from, in order: this box, a linked node, the official public sources.
# Two quiet cases still set the folder, with no question:
#   - $env:CGA_ARCHIVE_PATH is set (automation).
#   - The folder is still the default and a known map-data folder exists.
function Configure-MapData([bool]$firstRun) {
    $current   = Get-EnvValue 'ARCHIVE_PATH'
    $isDefault = ($current -eq '' -or $current -eq './data/archive')

    if ($env:CGA_ARCHIVE_PATH) {
        $p = ($env:CGA_ARCHIVE_PATH.Trim().Trim('"').Trim("'") -replace '\\', '/').TrimEnd('/')
        Set-EnvValue 'ARCHIVE_PATH' $p
        Set-EnvValue 'PROTOMAPS_DIR' "$p/protomaps_pmtiles"
        Say ("      " + (Txt 'S0_1_map_env' 'Map-data folder set from CGA_ARCHIVE_PATH: {PATH}' @{ PATH = $p }))
        return
    }

    # A folder that is already set stays as it is.
    if (-not $isDefault) { return }

    $candidates = @(
        'D:\fair-constitution-map-files',
        (Join-Path $HOME 'fair-constitution-map-files'),
        (Join-Path $HOME 'Downloads\fair-constitution-map-files')
    )
    foreach ($c in $candidates) {
        # A candidate on a drive that does not exist (e.g. D:\ on a single-C: PC) makes
        # Join-Path throw a terminating DriveNotFoundException under 'Stop' - catch and skip.
        try {
            if ((Test-Path (Join-Path $c 'geoBoundaries_repo')) -or (Test-Path (Join-Path $c 'worldpop_100m_latest'))) {
                $found = ($c -replace '\\', '/').TrimEnd('/')
                Set-EnvValue 'ARCHIVE_PATH' $found
                Set-EnvValue 'PROTOMAPS_DIR' "$found/protomaps_pmtiles"
                Say ("      " + (Txt 'S0_1_map_found' 'Found map-data files in {PATH}. The app reads them from there.' @{ PATH = $c }))
                return
            }
        } catch { }
    }
    Say ("      " + (Txt 'S0_1_map_app' 'Map data: open Settings, What runs where, Map data in the app. It copies the map from a linked node or the official public sources.'))
}

# -- 1. Is Docker installed and running? -------------------------------------
Say (Txt 'S0_1_step1' '[1/5] Checking Docker...')
# Docker is missing (setup flow W-0770): the guide names the way for Windows, and for a box with
# no internet. The text is the S0_0_ text of scripts/install/setup_text.env.
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    Say (Txt 'S0_0_missing' 'Docker is not installed.')
    Say (Txt 'S0_0_guide' 'How to install Docker: https://github.com/CosmopolitanCoalition/fair-constitution-app/blob/main/docs/guides/install/docker.md')
    Say (Txt 'S0_0_guide_again' 'Run this script again when Docker is installed.')
    exit 1
}
cmd /c "docker info >nul 2>&1"
if ($LASTEXITCODE -ne 0) {
    throw (Txt 'S0_0_not_running_win' 'Docker is installed but not running. Open Docker Desktop, wait until it says "Engine running", then run this again.')
}

# -- 2. Find or download the app code ----------------------------------------
$justDownloaded = $false
if (Test-Path (Join-Path (Get-Location) 'docker-compose.yml')) {
    $AppDir = (Get-Location).Path
    Say (Txt 'S0_1_step2_here' '[2/5] Using the app code in this folder: {APP_DIR}' @{ APP_DIR = $AppDir })
} else {
    $AppDir = Join-Path $HOME 'fair-constitution-app'
    if (Test-Path (Join-Path $AppDir 'docker-compose.yml')) {
        Say (Txt 'S0_1_step2_found' '[2/5] Found the app at {APP_DIR}' @{ APP_DIR = $AppDir })
    } else {
        $justDownloaded = $true
        # If an incomplete earlier copy already exists (an abandoned clone, a manual ZIP,
        # a partial move), downloading into it would nest or fail. Set the old copy aside.
        if (Test-Path $AppDir) {
            $bak = "$AppDir.old"
            if (Test-Path $bak) { Remove-Item -Recurse -Force $bak }
            Rename-Item -LiteralPath $AppDir -NewName (Split-Path $bak -Leaf)
            Say ("      " + (Txt 'S0_1_win_set_aside' 'Set aside an incomplete earlier copy at {PATH}' @{ PATH = $bak }))
        }
        if (Get-Command git -ErrorAction SilentlyContinue) {
            # Prefer git (the bash installer always has): a cloned install can
            # UPDATE in place on every re-run. A ZIP install has no update
            # channel at all - that gap stranded real installs on day-one code.
            Say (Txt 'S0_1_step2' '[2/5] Downloading the app to {APP_DIR} ...' @{ APP_DIR = $AppDir })
            Invoke-Git clone --depth 1 -b $Branch "https://github.com/$Repo.git" $AppDir
            if ($LASTEXITCODE -ne 0) {
                throw (Txt 'S0_1_win_git_failed' 'Could not download the app with git. Check your internet connection (a corporate proxy or VPN can block github.com), then run this again.')
            }
        } else {
            Say (Txt 'S0_1_step2_zip' '[2/5] Downloading the app to {APP_DIR} (no git found - using a ZIP) ...' @{ APP_DIR = $AppDir })
            $zip = Join-Path $env:TEMP 'fair-constitution-app.zip'
            $zipUri = "https://github.com/$Repo/archive/refs/heads/$Branch.zip"
            # Retry the download with a friendly message - a novice on flaky wifi should not
            # get a raw red WebException and give up (this is the first and flakiest network
            # step, and it runs under $ErrorActionPreference='Stop').
            $downloaded = $false
            for ($try = 1; $try -le 3; $try++) {
                try {
                    Invoke-WebRequest -UseBasicParsing -Uri $zipUri -OutFile $zip -TimeoutSec 120
                    $downloaded = $true; break
                } catch {
                    if ($try -lt 3) {
                        Say ("      " + (Txt 'S0_1_win_retry' 'Download attempt {TRY} failed ({ERROR}). Retrying...' @{ TRY = $try; ERROR = $_.Exception.Message }))
                        Start-Sleep -Seconds 5
                    }
                }
            }
            if (-not $downloaded) {
                throw (Txt 'S0_1_win_zip_failed' 'Could not download the app from GitHub after several tries. Check your internet connection (a corporate proxy or VPN can block github.com), then run this again.')
            }
            $extract = Join-Path $env:TEMP ('cga-extract-' + [Guid]::NewGuid().ToString('N'))
            Expand-Archive -Path $zip -DestinationPath $extract -Force
            Move-Item (Join-Path $extract "fair-constitution-app-$Branch") $AppDir
            Remove-Item $zip -Force -ErrorAction SilentlyContinue
            Remove-Item $extract -Recurse -Force -ErrorAction SilentlyContinue
        }
    }
}
Set-Location $AppDir

# -- 2b. Keep an existing install up to date ----------------------------------
# Re-running the start command IS the update path: pull the latest code and,
# when it changed, apply it inside the running app after step 5 (database
# migrations + interface build + worker restart). ZIP-era installs get
# connected to the update channel once; settings (.env) and data are untracked
# and untouched by any of this.
#
# THE UPDATE CHECK IS SKIPPED (operator order 2026-09-18; WoS demo box
# 2026-09-17) under -Rederive, which re-measures the host and must never change
# the code as a side effect, and under -NoPull / CGA_NO_PULL=1 (the shell or
# .env), for a box that takes code only on the desk's GOOD TO PULL.
$updated = $false
$skipPull = [bool]$NoPull -or ($env:CGA_NO_PULL -match '^(1|true|on|yes)$')
if (-not $skipPull -and (Test-Path '.env')) {
    $skipPull = [bool](@(Get-Content '.env') | Where-Object { $_ -match '^CGA_NO_PULL=\s*(1|true|on|yes)\s*$' })
}
if ($Rederive) {
    Say ("      " + (Txt 'S0_1_win_skip_rederive' 'Update check skipped (-Rederive never changes the code).'))
} elseif ($skipPull) {
    Say ("      " + (Txt 'S0_1_win_skip_nopull' 'Update check skipped (-NoPull / CGA_NO_PULL=1): this box updates on the desk''s word only.'))
} elseif (-not $justDownloaded -and (Get-Command git -ErrorAction SilentlyContinue)) {
    if (-not (Test-Path '.git')) {
        Say ("      " + (Txt 'S0_1_update_connect' 'Connecting this install to the update channel (one-time)...'))
        Invoke-Git init
        Invoke-Git remote add origin "https://github.com/$Repo.git"
        Invoke-Git fetch --depth 1 origin $Branch
        Invoke-Git checkout -f -B $Branch "origin/$Branch"
        $updated = ($LASTEXITCODE -eq 0)
    } else {
        try { $before = & git rev-parse HEAD } catch { $before = '' }
        Say ("      " + (Txt 'S0_1_update_check' 'Checking for updates...'))
        Invoke-Git pull --ff-only origin $Branch
        try { $after = & git rev-parse HEAD } catch { $after = $before }
        $updated = ($LASTEXITCODE -eq 0) -and $after -and ($before -ne $after)
        if ($updated) { Say ("      " + (Txt 'S0_1_update_downloaded' 'Update downloaded - it will be applied after the app starts.')) }
    }
}

# -- 3. First-run settings file ----------------------------------------------
$firstRun = -not (Test-Path '.env')
if ($firstRun) {
    Copy-Item '.env.example' '.env'
    Say (Txt 'S0_1_step3' '[3/5] Created your settings file (.env) from the defaults.')
} else {
    Say (Txt 'S0_1_step3_keep' '[3/5] Keeping your existing settings file (.env).')
}

# A blank setting gets a value chosen on this box (setup flow W-0770, the same as get-started.sh).
# A value that is already set is never changed: the database password is fixed when the database
# is first made, and the app key encrypts stored secrets. A comment after the = is not a value.
function Test-EnvBlank([string]$key) {
    return ((Get-EnvValue $key) -replace '#.*$', '').Trim() -eq ''
}
function New-RandomBytes([int]$count) {
    $bytes = New-Object byte[] $count
    $rng = New-Object System.Security.Cryptography.RNGCryptoServiceProvider
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    return ,$bytes
}
if (Test-EnvBlank 'DB_PASSWORD') {
    $dbPassword = -join ((New-RandomBytes 24) | ForEach-Object { $_.ToString('x2') })
    Set-EnvValue 'DB_PASSWORD' $dbPassword
    Say ("      " + (Txt 'S0_1_db_password' 'Chose a random database password (DB_PASSWORD in .env).'))
}
if (Test-EnvBlank 'APP_KEY') {
    Set-EnvValue 'APP_KEY' ('base64:' + [Convert]::ToBase64String((New-RandomBytes 32)))
    Say ("      " + (Txt 'S0_1_app_key' 'Made this node''s own app key (APP_KEY in .env).'))
}

# The addresses of the setup page (W-0770): this machine, and one address for each network this
# computer is on, for another device on that network. CGA_LAN_URL (no path) is the address of the
# network that holds the route to the internet. It is written on every run, so a new address from
# the router reaches the app (config('cga.lan_url')).
$port = 8080
$portValue = ((Get-EnvValue 'NGINX_HOST_PORT') -replace '#.*$', '').Trim()
if ($portValue -match '(\d+)$') { $port = [int]$Matches[1] }
$url = "http://localhost:$port/setup"
$lanIps = @()
try {
    $routeIf = @(Get-NetRoute -DestinationPrefix '0.0.0.0/0' -ErrorAction Stop |
        Sort-Object { $_.RouteMetric + $_.InterfaceMetric } | ForEach-Object { $_.InterfaceIndex })
    $addrs = @(Get-NetIPAddress -AddressFamily IPv4 -ErrorAction Stop | Where-Object {
        $_.IPAddress -notlike '127.*' -and $_.IPAddress -notlike '169.254.*' -and
        $_.InterfaceAlias -notlike 'vEthernet*' -and $_.InterfaceAlias -notlike '*WSL*' -and
        $_.InterfaceAlias -notlike '*Loopback*'
    })
    # The network with the route to the internet first, then the others; one address per network.
    $ordered = @($addrs | Sort-Object { $i = [array]::IndexOf($routeIf, $_.InterfaceIndex); if ($i -lt 0) { 999 } else { $i } })
    $seen = @{}
    foreach ($a in $ordered) {
        if (-not $seen.ContainsKey($a.InterfaceIndex)) { $seen[$a.InterfaceIndex] = $true; $lanIps += $a.IPAddress }
    }
} catch {
    try {
        $lanIps = @([System.Net.Dns]::GetHostAddresses([System.Net.Dns]::GetHostName()) |
            Where-Object { $_.AddressFamily -eq 'InterNetwork' -and $_.ToString() -notlike '127.*' -and $_.ToString() -notlike '169.254.*' } |
            ForEach-Object { $_.ToString() })
    } catch { $lanIps = @() }
}
$lanUrls = @($lanIps | ForEach-Object { "http://${_}:$port/setup" })
# The address of this box without a path: the home network address when there is one.
$boxUrl = if ($lanIps.Count -gt 0) { "http://$($lanIps[0]):$port" } else { "http://localhost:$port" }
if ($lanIps.Count -gt 0) {
    Set-EnvValue 'CGA_LAN_URL' "http://$($lanIps[0]):$port"
}

# The peak of the schedule: the largest number of runInBackground() commands that start in the
# same minute of a day. The same method as cga_sched_peak in scripts/install/light_lib.sh (read
# that comment); tests/deploy/test_sizing_family.sh checks the bash one on a sample file.
function Get-SchedulePeak([string]$path) {
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { return 0 }
    $buf = (@(Get-Content -LiteralPath $path) | Where-Object { $_ -notmatch '^\s*(//|/\*|\*)' }) -join ' '
    $cnt = New-Object int[] 1440
    $words = @{ Two = 2; Three = 3; Four = 4; Five = 5; Ten = 10; Fifteen = 15; Thirty = 30 }
    foreach ($st in $buf.Split(';')) {
        if (-not $st.Contains('->runInBackground()')) { continue }
        $step = 0; $hourAt = -1; $one = @()
        if ($st -match '->every(Minute|Second)\(' -or $st -match '->every[A-Za-z]*Seconds\(') { $step = 1 }
        elseif ($st -match '->every(Two|Three|Four|Five|Ten|Fifteen|Thirty)Minutes\(') { $step = $words[$Matches[1]] }
        elseif ($st -match '->hourlyAt\((\d+)\)' -and [int]$Matches[1] -lt 60) { $hourAt = [int]$Matches[1] }
        elseif ($st -match '->hourly\(' -or $st -match '->every[A-Za-z]*Hours\(') { $hourAt = 0 }
        elseif ($st -match '(\d?\d):([0-5]\d)' -and ([int]$Matches[1] * 60 + [int]$Matches[2]) -lt 1440) { $one = @([int]$Matches[1] * 60 + [int]$Matches[2]) }
        elseif ($st -match '->twiceDaily\((\d+) *, *(\d+)') { $one = @((([int]$Matches[1]) % 24) * 60, (([int]$Matches[2]) % 24) * 60) | Select-Object -Unique }
        elseif ($st -match '->twiceDaily\(') { $one = @(60, 780) }
        elseif ($st -match '->(daily|weekly|monthly|quarterly|yearly|weekdays|weekends|sundays|mondays|tuesdays|wednesdays|thursdays|fridays|saturdays|lastDayOfMonth)') { $one = @(0) }
        else { $step = 1 }
        if ($step -gt 0) { for ($m = 0; $m -lt 1440; $m += $step) { $cnt[$m]++ } }
        elseif ($hourAt -ge 0) { for ($h = 0; $h -lt 24; $h++) { $cnt[$h * 60 + $hourAt]++ } }
        else { foreach ($m in $one) { $cnt[$m]++ } }
    }
    return ($cnt | Measure-Object -Maximum).Maximum
}

# Host-derived memory posture (operator ruling 2026-08-02: never hard-code
# what the hardware can answer — this stack must scale from a Raspberry Pi
# to big iron). Measure host RAM once and write the container caps + PG
# tuning into .env; docker-compose.yml consumes them with safe fallbacks.
# WRITE-IF-ABSENT: an operator's hand-set value is never clobbered.
function Configure-HostMemory {
    # Docker's OWN memory ceiling is the truthful host: on native Linux (a
    # Pi, a server) it equals machine RAM; on Docker Desktop it is the VM's
    # allocation — sizing against raw machine RAM there would over-commit
    # the VM and resurrect the mutual postgres/etl OOM.
    $totalMb = 0
    try {
        $memBytes = [long](& docker info --format '{{.MemTotal}}' 2>$null)
        if ($memBytes -gt 0) { $totalMb = [int]([math]::Floor($memBytes / 1MB)) }
    } catch { }
    if ($totalMb -le 0) {
        try {
            $totalMb = [int]([math]::Floor((Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory / 1MB))
        } catch { }
    }
    if ($totalMb -le 0) { return }   # can't measure — compose fallbacks apply
    # This function also runs alone (tests/deploy/test_queue_redis_sizing.ps1 loads only it): the
    # two helpers it reads fall back to the plain text and the plain count there.
    if (-not (Get-Command Txt -CommandType Function -ErrorAction SilentlyContinue)) {
        function Txt([string]$key, [string]$fallback, [hashtable]$fill) {
            $t = $fallback; if ($fill) { foreach ($k in $fill.Keys) { $t = $t.Replace('{' + $k + '}', [string]$fill[$k]) } }; return $t
        }
    }
    if (-not (Get-Command Get-SchedulePeak -CommandType Function -ErrorAction SilentlyContinue)) {
        function Get-SchedulePeak([string]$path) { return (Select-String -Path $path -Pattern '->runInBackground\(\)' -ErrorAction SilentlyContinue | Measure-Object).Count }
    }

    function Clamp([double]$v, [int]$lo, [int]$hi) { [int][math]::Max($lo, [math]::Min($hi, [math]::Floor($v))) }
    # THE CLOSED BUDGET (operator ruling 2026-09-01, the WoS reclaim-
    # livelock freeze): every service cap is a SHARE of one derived
    # budget (HOST_BUDGET_PCT of host RAM) and the shares sum to 1000
    # per mille — the application total can never pass the host. The
    # reserved ~20% is the kernel's working room. Enforcement is the
    # cgroup OOM killer: app fails, host lives. The live wall stays as
    # the etl's graceful governor; the cap is the guarantee (revises the
    # 2026-08-06 etl-uncapped ruling, operator word 2026-09-01). Two
    # profiles: 'geodata' (etl-led ingest) and 'mapping' (horizon-led
    # drawing). Mirrors get-started.sh exactly.
    $budgetPct = 80
    $cur = Get-EnvValue 'HOST_BUDGET_PCT'
    if ($cur -ne '') { $budgetPct = [int]$cur }
    $budgetMb = [int]($totalMb * $budgetPct / 100)
    $profile = Get-EnvValue 'CGA_MEM_PROFILE'
    if ($profile -eq '' -or ($Rederive -and $profile -in @('geodata', 'mapping'))) {
        $profile = 'geodata'
        try {
            $probe = & docker compose exec -T postgres psql -U ($(Get-EnvValue 'DB_USERNAME'), 'fc_user' | Where-Object { $_ })[0] -d ($(Get-EnvValue 'DB_DATABASE'), 'fair_constitution' | Where-Object { $_ })[0] -t -A -c 'SELECT 1 FROM autoscale_runs LIMIT 1' 2>$null
            if ("$probe" -match '1') { $profile = 'mapping' }
        } catch { }
    }
    # 'open' (operator pin only): the legacy overcommit posture — postgres
    # 60% of host, everything else uncapped. The E-box speed gate
    # (2026-09-01) proved closed shares must come from REAL peaks (cgroup
    # memory.peak over a run), not snapshots. Mirrors get-started.sh.
    if ($profile -eq 'open') {
        $sh = @{ pg=0; etl=0; horizon=0; app=0; vite=0; rcache=0; rqueue=0; aux=0 }
        $pgMb = Clamp ($totalMb * 0.60) 1024 262144
    } elseif ($profile -eq 'mapping') {
        $sh = @{ pg=260; etl=15;  horizon=430; app=25; vite=70; rcache=75; rqueue=60; aux=65 }
    } elseif ($profile -eq 'serving') {
        # A public box after setup: reads, rooms, login. Postgres and the app carry the load;
        # Horizon runs background jobs only; no ingest. Mirrors get-started.sh.
        $sh = @{ pg=380; etl=10;  horizon=200; app=140; vite=20; rcache=80; rqueue=40; aux=130 }
    } else {
        $sh = @{ pg=340; etl=340; horizon=100; app=30; vite=50; rcache=60; rqueue=40; aux=40 }
    }
    $auxMb = Clamp ($budgetMb * $sh.aux / 1000.0) 640 4096
    $open  = ($profile -eq 'open')

    # ── THE ALLOCATOR (operator order 2026-09-19; mirrors get-started.sh) ──────
    # Every service keeps its NEED; only the WANT above the need is shared, by
    # one factor, so the profile ratios hold and the sum equals the budget. No
    # scaler, no donor. A service the box does not run holds its need as a cap
    # and claims nothing. See get-started.sh for the full contract; the size
    # family is gated by tests/deploy/test_sizing_family.sh.
    $hzSups = (Select-String -Path 'config/horizon.php' -Pattern "^        'supervisor-[a-z0-9-]+' => \[" -ErrorAction SilentlyContinue | Measure-Object).Count
    if ($hzSups -lt 1) { $hzSups = 6 }
    $hzMaster = [int](Clamp ($totalMb * 16 / 1024.0) 64 256)
    $needHorizon = $hzMaster + ($hzSups + 2 * $hzSups - 1) * 64 + 2 * 192
    # The scheduler need comes from the peak of the schedule (setup flow wave V2), not from the
    # count of every background command.
    $bg = [Math]::Max(1, [int](Get-SchedulePeak 'routes/console.php'))
    $needScheduler = 128 + ($bg + 1) * 96

    $cprof = ',' + (Get-EnvValue 'COMPOSE_PROFILES') + ','
    $cfile = Get-EnvValue 'COMPOSE_FILE'
    $runVite    = if ($cprof -like '*,dev,*')   { 1 } else { 0 }
    $runLivekit = if ($cprof -like '*,voice,*') { 1 } else { 0 }
    $runEdge    = 0
    if ($cfile -like '*docker-compose.public.yml*') { $runEdge = 1; $runLivekit = 1 }

    $svc = [System.Collections.ArrayList]::new()
    function Claim($name, $need, $want, $ceiling, $runs) {
        if (-not $runs) { return @{ name=$name; cap=[int]$need; claim=$false } }
        $w = [int]$want; if ($w -gt $ceiling) { $w = $ceiling }; if ($w -lt $need) { $w = $need }
        return @{ name=$name; need=[int]$need; want=$w; claim=$true }
    }
    if ($open) {
        # 'open' keeps its legacy uncapped posture (host size everywhere).
        $rqDataMb = [int](Clamp ($totalMb / 20.0) 192 512)
    } else {
        [void]$svc.Add((Claim 'pg_mb'         1024            ($budgetMb * $sh.pg      / 1000) 262144 $true))
        [void]$svc.Add((Claim 'mem_horizon'   $needHorizon    ($budgetMb * $sh.horizon / 1000)  65536 $true))
        [void]$svc.Add((Claim 'mem_app'       128             ($budgetMb * $sh.app     / 1000)   8192 $true))
        [void]$svc.Add((Claim 'mem_vite'      256             ($budgetMb * $sh.vite    / 1000)   4096 $runVite))
        [void]$svc.Add((Claim 'mem_etl'       96              ($budgetMb * $sh.etl     / 1000) 262144 $true))
        [void]$svc.Add((Claim 'rc_mb'         256             ($budgetMb * $sh.rcache  / 1000)  16384 $true))
        # Persistent queue: 40% data + 40% copy-on-write + 20% overhead.
        [void]$svc.Add((Claim 'rq_mb'         480             ($budgetMb * $sh.rqueue  / 1000)   2048 $true))
        [void]$svc.Add((Claim 'mem_matrix'    160             ($auxMb * 30 / 100)                4096 $true))
        [void]$svc.Add((Claim 'mem_scheduler' $needScheduler  ($auxMb * 40 / 100)                2048 $true))
        [void]$svc.Add((Claim 'mem_mas'       128             ($auxMb * 10 / 100)                1024 $true))
        [void]$svc.Add((Claim 'mem_nginx'     32              ($auxMb * 5  / 100)                 512 $true))
        [void]$svc.Add((Claim 'mem_livekit'   256             ($auxMb * 10 / 100)                2048 $runLivekit))
        [void]$svc.Add((Claim 'mem_edge'      128             ($auxMb * 5  / 100)                1024 $runEdge))
        $sumNeed = 0; $sumWant = 0
        foreach ($c in $svc) { if ($c.claim) { $sumNeed += $c.need; $sumWant += $c.want } }
        $caps = @{}
        foreach ($c in $svc) {
            if (-not $c.claim) { $caps[$c.name] = $c.cap; continue }
            if ($sumWant -le $budgetMb) { $caps[$c.name] = $c.want }
            elseif ($sumNeed -le $budgetMb) { $caps[$c.name] = [int]($c.need + ($c.want - $c.need) * ($budgetMb - $sumNeed) / [double]($sumWant - $sumNeed)) }
            else { $v = [int]($c.need * $budgetMb / [double]$sumNeed); if ($v -lt 8) { $v = 8 }; $caps[$c.name] = $v }
        }
        $pgMb = $caps['pg_mb']; $rcMb = $caps['rc_mb']; $rqMb = $caps['rq_mb']
        if ($sumWant -le $budgetMb) { }
        elseif ($sumNeed -le $budgetMb) { Say ("      " + (Txt 'S0_1_mem_needs' 'Every part gets its need. The rest is shared by the profile.')) }
        else {
            $minHost = [int]($sumNeed * 100 / $budgetPct) + 1
            Say ("      " + (Txt 'S0_1_win_mem_short' 'The needs ({NEED} MB) are larger than the budget ({BUDGET} MB). Every cap is made smaller to fit, so this computer is never over-committed. A computer with {MIN} MB holds every need.' @{ NEED = $sumNeed; BUDGET = $budgetMb; MIN = $minHost }))
        }
    }

    # THE HEADROOM LAW (2026-08-02, the AUS-ADM0 backend kill-loop): a giant
    # boundary INSERT is ONE backend whose transient is set by the DATA (the
    # largest single feature on Earth), not by this host — so shared_buffers
    # must stay SMALL to leave (cap - shared_buffers) as backend headroom.
    # The first derivation here (12.5% of host = 977MB on a 7.6GB box) shaved
    # legacy Phase-L's 4.0GB headroom to 3.6GB and turned a surviving 3.9GB
    # giant into a kernel kill-loop. Buffers are a cache — Postgres works
    # fine with a modest one (the OS page cache covers the rest, which is
    # what PG_EFFECTIVE_CACHE tells the planner). 512MB is plenty at any
    # scale this app runs at; work_mem is per-sort-per-connection and 64MB
    # is already generous.
    # Cores for the parallel posture (lane 2G's audit, operator order
    # 2026-08-30). Docker's own count is the truthful host, same as memory.
    $cores = 0
    try { $cores = [int](& docker info --format '{{.NCPU}}' 2>$null) } catch { }
    if ($cores -le 0) { try { $cores = [int]$env:NUMBER_OF_PROCESSORS } catch { } }
    if ($cores -le 0) { $cores = 4 }

    # Ceilings lifted where they only bound big iron (audit 2026-08-30).
    # KEPT deliberately: shared_buffers <= 512MB (the headroom law) and
    # global work_mem <= 64MB (lanes raise their own sessions).
    $derived = [ordered]@{
        POSTGRES_MEM_LIMIT = "${pgMb}m"
        PG_SHARED_BUFFERS  = (Clamp ($pgMb / 9.0) 128  512).ToString() + 'MB'
        PG_EFFECTIVE_CACHE = (Clamp ($pgMb * 0.80) 256 210000).ToString() + 'MB'
        PG_WORK_MEM        = (Clamp ($pgMb / 72.0)   8   64).ToString() + 'MB'
        PG_MAINTENANCE_MEM = (Clamp ($pgMb / 9.0) 128 4096).ToString() + 'MB'
        PG_MAX_WAL         = (Clamp ($pgMb * 1.60) 512 65536).ToString() + 'MB'
        PG_MIN_WAL         = (Clamp ($pgMb * 0.20) 512 8192).ToString() + 'MB'
        PG_WAL_BUFFERS     = (Clamp ($pgMb / 72.0) 16 128).ToString() + 'MB'
        PG_SHM_SIZE        = (Clamp ($pgMb / 4.0) 1024 8192).ToString() + 'm'
        PG_MAX_CONNECTIONS = (Clamp ($pgMb / 23.0) 100 800).ToString()
        # Budget-ledger keys. maxmemory = 85% of each redis container cap,
        # so eviction (or the queue's volatile-ttl shed) always fires
        # before the cgroup killer reaps the whole redis.
        HOST_BUDGET_PCT = $budgetPct.ToString()
        MEM_HORIZON = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_horizon'])m" })
        MEM_APP     = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_app'])m" })
        MEM_VITE    = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_vite'])m" })
        ETL_MEM_LIMIT = $(if ($open) { '0' } else { "$($caps['mem_etl'])m" })
        MEM_REDIS_CACHE = $(if ($open) { "${totalMb}m" } else { "${rcMb}m" })
        MEM_REDIS_QUEUE = $(if ($open) { "${totalMb}m" } else { "${rqMb}m" })
        MEM_MATRIX    = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_matrix'])m" })
        MEM_SCHEDULER = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_scheduler'])m" })
        MEM_MAS       = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_mas'])m" })
        MEM_NGINX     = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_nginx'])m" })
        MEM_LIVEKIT   = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_livekit'])m" })
        MEM_EDGE      = $(if ($open) { "${totalMb}m" } else { "$($caps['mem_edge'])m" })
        REDIS_CACHE_MAXMEMORY = $(if ($open) { (Clamp ($totalMb / 10.0) 768 8192).ToString() + 'mb' } else { ([int]($rcMb * 0.85)).ToString() + 'mb' })
        # Parallel posture: workers=cores, parallel=cores/2, per_gather
        # small (many concurrent lanes beat wide gathers), maintenance=cores/4.
        PG_MAX_WORKER_PROCESSES = (Clamp $cores 8 64).ToString()
        PG_MAX_PARALLEL_WORKERS = (Clamp ($cores / 2.0) 2 32).ToString()
        PG_PARALLEL_PER_GATHER  = (Clamp ($cores / 6.0) 1 4).ToString()
        PG_PARALLEL_MAINTENANCE = (Clamp ($cores / 4.0) 1 8).ToString()
        # The queue redis (volatile-ttl: TTL'd horizon metadata self-trims,
        # queue payloads never evict) sizes from its budget share.
        REDIS_QUEUE_MAXMEMORY   = $(if ($open) { "${rqDataMb}mb" } else { ([int][Math]::Floor($rqMb * 0.40)).ToString() + 'mb' })
        PG_AUTOVACUUM_COST_LIMIT = (Clamp (200 * $cores / 2.0) 200 2000).ToString()
    }

    # THE RE-DERIVE MECHANISM (operator order 2026-08-30): the DERIVED_KEYS
    # ledger in .env lists every value this function owns. -Rederive
    # overwrites values still in the ledger; a hand-pinned value (edited
    # AND removed from the ledger) is never clobbered. A missing ledger
    # bootstraps itself: a current value equal to its fresh derivation is
    # self-evidently derived. Mirrors get-started.sh exactly.
    $ledger = @((Get-EnvValue 'DERIVED_KEYS') -split ',' | Where-Object { $_ -ne '' })
    $ledgerBoot = ($ledger.Count -eq 0)
    # THE LEDGER BOOT DERIVES EVERYTHING + THE HOST-SIZE RE-DERIVE (WoS
    # 2026-09-02): before the ledger existed nothing was a pin, so the first
    # run owns every key; a changed host size re-derives every ledger value.
    $derived['DERIVED_HOST_MB'] = "$totalMb"
    $prevHost = Get-EnvValue 'DERIVED_HOST_MB'
    if ($prevHost -ne '' -and $prevHost -ne "$totalMb" -and -not $Rederive) {
        $Rederive = $true
        Say ("  " + (Txt 'S0_1_host_ram_changed' 'host RAM changed ({FROM} -> {TO} MB): re-deriving every ledger value' @{ FROM = $prevHost; TO = $totalMb }))
    }
    # THE CORES TRIGGER (operator order 2026-09-19, mirrors get-started.sh): a
    # resize that changes the cores and keeps the RAM re-derives too.
    $derived['DERIVED_HOST_CORES'] = "$cores"
    $prevCores = Get-EnvValue 'DERIVED_HOST_CORES'
    if ($prevCores -ne '' -and $prevCores -ne "$cores" -and -not $Rederive) {
        $Rederive = $true
        Say ("  " + (Txt 'S0_1_host_cores_changed' 'host cores changed ({FROM} -> {TO}): re-deriving every ledger value' @{ FROM = $prevCores; TO = $cores }))
    }
    $wrote = @()
    foreach ($k in $derived.Keys) {
        $cur = Get-EnvValue $k
        if ($cur -eq '') {
            Set-EnvValue $k $derived[$k]; $wrote += $k
            if ($ledger -notcontains $k) { $ledger += $k }
        } elseif ($ledgerBoot) {
            if ($cur -ne $derived[$k]) { Set-EnvValue $k $derived[$k]; $wrote += $k; Say ("      " + (Txt 'S0_1_derived_boot' 'derived {KEY}: {FROM} -> {TO} (ledger boot)' @{ KEY = $k; FROM = $cur; TO = $derived[$k] })) }
            if ($ledger -notcontains $k) { $ledger += $k }
        } elseif ($Rederive -and $ledger -contains $k -and $cur -ne $derived[$k]) {
            Set-EnvValue $k $derived[$k]; $wrote += $k
            Say ("      " + (Txt 'S0_1_rederived' 'rederived {KEY}: {FROM} -> {TO}' @{ KEY = $k; FROM = $cur; TO = $derived[$k] }))
        }
    }
    if ((Get-EnvValue 'REDIS_QUEUE_HOST') -eq '') { Set-EnvValue 'REDIS_QUEUE_HOST' 'redis_queue' }
    Set-EnvValue 'DERIVED_KEYS' ($ledger -join ',')
    if ($wrote.Count -gt 0) {
        Say ("      " + (Txt 'S0_1_win_mem_sized' 'Memory sized from this host ({HOST} MB RAM, {CORES} cores): budget {BUDGET}m ({PCT}%), profile {PROFILE}, postgres {PG}.' @{ HOST = $totalMb; CORES = $cores; BUDGET = $budgetMb; PCT = $budgetPct; PROFILE = $profile; PG = $derived.POSTGRES_MEM_LIMIT }))
    }
    Set-EnvValue 'CGA_MEM_PROFILE' $profile
}

# -Rederive (operator order 2026-08-30): after a host resize — the cloud
# burst box throttling up or down — re-measure, overwrite every value still
# in the DERIVED_KEYS ledger, report, and stop. Nothing boots here.
if ($Rederive) {
    Say (Txt 'S0_1_rederive_start' 'Re-deriving host-sized values (hand-pinned values - those removed from DERIVED_KEYS - stay untouched)...')
    Configure-HostMemory
    Say (Txt 'S0_1_rederive_done' 'Done. Changed values apply on service RECREATE:')
    Say ('  ' + (Txt 'S0_1_rederive_caps' 'every capped service - its MEM_* share of the closed budget'))
    Say ('  ' + (Txt 'S0_1_rederive_pg' 'postgres - POSTGRES_MEM_LIMIT + every PG_* value'))
    Say ('  ' + (Txt 'S0_1_rederive_redis' 'redis pair - REDIS_*_MAXMEMORY + MEM_REDIS_*'))
    Say ('  ' + (Txt 'S0_1_rederive_up' 'docker compose up -d   (when the box is quiet; recreates changed services)'))
    exit 0
}

# -- Light install (the same choice as scripts/install/light_lib.sh, cga_install_mode) ---------
# -Light / -Full decide. A box that was installed light stays light; any other installed box
# stays full. A FIRST install compares the memory Docker sees with the memory the full service set
# needs at rest, over the budget share (HOST_BUDGET_PCT, default 80). CGA_INSTALL_MODE=light|full
# in the environment overrides the choice, as in light_lib.sh.
function Get-FullNeedMb([int]$hostMb, [int]$sups, [int]$bg) {
    $master = [int][math]::Max(64, [math]::Min(256, [math]::Floor($hostMb * 16 / 1024)))
    $needHorizon = $master + ($sups + 2 * $sups - 1) * 64 + 2 * (256 - 64)
    $needScheduler = 128 + ($bg + 1) * 96
    return 1024 + $needHorizon + 128 + 96 + 256 + 480 + 160 + $needScheduler + 128 + 32
}
function Get-InstallKind {
    if ($Light) { return 'light' }
    if ($Full) { return 'full' }
    if ((Get-EnvValue 'CGA_INSTALL_PROFILE') -eq 'light') { return 'light' }
    if (-not $firstRun) { return 'full' }
    if ($env:CGA_INSTALL_MODE -in @('light', 'full')) { return $env:CGA_INSTALL_MODE }
    $hostMb = 0
    try { $hostMb = [int]([math]::Floor([long](& docker info --format '{{.MemTotal}}' 2>$null) / 1MB)) } catch { }
    if ($hostMb -le 0) { return 'full' }
    $pct = 80
    $p = Get-EnvValue 'HOST_BUDGET_PCT'
    if ($p -match '^\d+$') { $pct = [int]$p }
    $sups = (Select-String -Path 'config/horizon.php' -Pattern "^        'supervisor-[a-z0-9-]+' => \[" -ErrorAction SilentlyContinue | Measure-Object).Count
    if ($sups -lt 1) { $sups = 6 }
    $bg = [int](Get-SchedulePeak 'routes/console.php')
    if ($bg -lt 1) { $bg = 30 }
    $bound = [int][math]::Floor((Get-FullNeedMb $hostMb $sups $bg) * 100 / $pct)
    if ($hostMb -lt $bound) { return 'light' }
    return 'full'
}
$installKind = Get-InstallKind
# The light install needs a published release. A first install that chose light by itself and
# finds no release takes the full install, built on this computer (as get-started.sh does).
if ($installKind -eq 'light' -and -not $Light -and -not $env:CGA_VERSION -and (Get-EnvValue 'CGA_VERSION') -eq '') {
    $relBase = if ($env:CGA_RELEASE_BASE) { $env:CGA_RELEASE_BASE } else { "https://github.com/$Repo/releases" }
    $relFound = $true
    try {
        Invoke-WebRequest -UseBasicParsing -Method Head -Uri "$relBase/latest/download/VERSION" -TimeoutSec 30 | Out-Null
    } catch {
        $code = 0
        try { $code = [int]$_.Exception.Response.StatusCode } catch { }
        if ($code -eq 404) { $relFound = $false }
    }
    if (-not $relFound) {
        Say ("      " + (Txt 'S0_1_no_release' 'This computer is below the full set''s planned memory, and no prebuilt release is published yet.'))
        Say ("      " + (Txt 'S0_1_full_here' 'It gets the full install, built here. The first start takes longer.'))
        $installKind = 'full'
    }
}
# The light installer is a bash script, run by the bash of Git for Windows. The name bash alone
# finds the WSL launcher in System32 first, so the path is found from git, or from the usual
# install folders. A bash under System32 or WindowsApps is never used.
function Find-GitBash {
    $candidates = @()
    $git = Get-Command git -ErrorAction SilentlyContinue
    if ($git) {
        # ...\Git\cmd\git.exe or ...\Git\bin\git.exe or ...\Git\mingw64\bin\git.exe
        $dir = Split-Path -Parent $git.Source
        foreach ($up in @($dir, (Split-Path -Parent $dir), (Split-Path -Parent (Split-Path -Parent $dir)))) {
            if ($up) { $candidates += (Join-Path $up 'bin\bash.exe') }
        }
    }
    foreach ($root in @($env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:LOCALAPPDATA)) {
        if ($root) {
            $candidates += (Join-Path $root 'Git\bin\bash.exe')
            $candidates += (Join-Path $root 'Programs\Git\bin\bash.exe')
        }
    }
    foreach ($c in $candidates) {
        if ($c -match '\\(System32|WindowsApps)\\') { continue }
        if (Test-Path -LiteralPath $c -PathType Leaf) { return $c }
    }
    return $null
}
$gitBash = $null
if ($installKind -eq 'light') { $gitBash = Find-GitBash }
# Without the bash of Git for Windows this computer takes the full install.
if ($installKind -eq 'light' -and -not $gitBash) {
    Say ("      " + (Txt 'S0_1_win_no_bash' 'The light install needs bash (Git for Windows), and it is not installed.'))
    Say ("      " + (Txt 'S0_1_win_full_here' 'This computer gets the full install, built here. The first start takes longer.'))
    $installKind = 'full'
}
if ($installKind -eq 'light') {
    Say (Txt 'S0_1_step4_light' '[4/5] This computer gets the light install: your own tools and your household. Hosting a community stays dormant here.')
    Configure-MapData $firstRun
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    if ($lanIps.Count -gt 0) { $env:CGA_LAN_IP = $lanIps[0] }
    try { & $gitBash scripts/install/light-install.sh } finally { $ErrorActionPreference = $prev }
    exit $LASTEXITCODE
}

# -- 4. Configure the build-dependent settings (before the containers build) --
Say (Txt 'S0_1_step4' '[4/5] Configuring...')
Configure-MapData $firstRun
Configure-HostMemory

# -- 5. Start the app --------------------------------------------------------
Say (Txt 'S0_1_step5' '[5/5] Starting the app. The FIRST run downloads and builds everything (10-30 minutes); later starts take seconds...')
Invoke-Docker compose up -d
if ($LASTEXITCODE -ne 0) {
    # A first boot occasionally trips over itself (a container loses a race and
    # restarts) - re-issuing the same command resumes and finishes the job.
    Say (Txt 'S0_1_start_retry' 'The first start reported a problem - giving it one more push (this is usually enough)...')
    Start-Sleep -Seconds 20
    Invoke-Docker compose up -d
}
if ($LASTEXITCODE -ne 0) {
    throw (Txt 'S0_1_win_start_failed' 'The app containers had trouble starting. This script is safe to run again and resumes where it left off - try that first. If it keeps failing, run "docker compose logs app --tail 50" in this folder and report what it says.')
}

# FRESH INSTALL: load the database schema (fresh-install walk, 2026-08-02 —
# a brand-new clone booted with an EMPTY database and /setup 500'd; the
# update branch below migrates, but a first install never did). The app
# container composer-installs on first boot (minutes); wait for its DONE
# stamp (vendor/.installed-hash — the deploy.ps1 pattern) before migrating.
if ($justDownloaded -or $firstRun) {
    Say (Txt 'S0_1_schema' 'Loading the database schema (waits for the first-boot dependency install)...')
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        for ($i = 0; $i -lt 240; $i++) {
            & docker compose exec -T app test -f vendor/.installed-hash 2>$null
            if ($LASTEXITCODE -eq 0) { break }
            Start-Sleep -Seconds 5
        }
    } finally { $ErrorActionPreference = $prev }
    Invoke-Docker compose exec -T app php artisan migrate --force
    if ($LASTEXITCODE -ne 0) {
        Start-Sleep -Seconds 15
        Invoke-Docker compose exec -T app php artisan migrate --force
    }
}

# Apply a downloaded update inside the running app: database migrations, a
# fresh interface build, and a worker restart so queued jobs load the new code.
if ($updated) {
    Say (Txt 'S0_1_update_apply' 'Applying the update (database changes + interface build)...')
    Invoke-Docker compose exec -T app php artisan migrate --force
    if ($LASTEXITCODE -ne 0) {
        # The database container can still be waking up right after `up -d`.
        Start-Sleep -Seconds 15
        Invoke-Docker compose exec -T app php artisan migrate --force
    }
    # Built bundle by default (WoS 2026-09-02): own derived cap, loud failure; the dev profile skips it.
    $profiles = Get-EnvValue 'COMPOSE_PROFILES'
    if ((",$profiles,") -like '*,dev,*') {
        Say ('  ' + (Txt 'S0_1_dev_profile' 'Developer profile: the Vite dev server serves the interface (no build).'))
    } else {
        # Cap plus an explicit V8 heap limit (WoS D2, 2026-09-02): Node died at a 505 MB heap under a 1024 MB cap.
        $buildMb = Clamp ($totalMb / 4.0) 1536 4096
        $heapMb = [int]($buildMb * 0.7)
        Say ('  ' + (Txt 'S0_1_build' 'Building the interface (memory cap {CAP}m, node heap {HEAP}m)...' @{ CAP = $buildMb; HEAP = $heapMb }))
        $env:MEM_VITE = "${buildMb}m"
        Invoke-Docker compose run --rm --no-deps -e "NODE_OPTIONS=--max-old-space-size=$heapMb" vite npm run build
        if ($LASTEXITCODE -ne 0) { throw (Txt 'S0_1_win_build_failed' 'The interface build failed under a {CAP}m cap. Run:  MEM_VITE={CAP}m docker compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size={HEAP} vite npm run build' @{ CAP = $buildMb; HEAP = $heapMb }) }
        Remove-Item -Force -ErrorAction SilentlyContinue public/hot
    }
    Invoke-Docker compose restart app horizon scheduler
    Say (Txt 'S0_1_update_applied' 'Update applied.')
}

# Wait for the web page to answer, then open the browser. $url and $lanUrls were set in step 3.
Say (Txt 'S0_1_waiting' 'Waiting for {URL} to come up (this is the long part on a first run)...' @{ URL = $url })
$deadline = (Get-Date).AddMinutes(40)
$up = $false
while ((Get-Date) -lt $deadline) {
    try {
        $resp = Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 5
        if ($resp.StatusCode -eq 200) { $up = $true; break }
    } catch { }
    Start-Sleep -Seconds 10
    Write-Host '.' -NoNewline
}
Write-Host ''

if ($up) {
    Say (Txt 'S0_1_ready' 'Ready! Open {URL}' @{ URL = $url })
    foreach ($u in $lanUrls) { Say (Txt 'S0_1_lan' 'From another device on this network: {LAN_URL}' @{ LAN_URL = $u }) }
    Start-Process $url
    Say (Txt 'S0_1_wizard' 'The setup wizard in your browser takes it from here.')
    Say (Txt 'S0_1_docker_guide_app' 'How Docker runs this box, in the app: {BOX_URL}/learn?guide=docker' @{ BOX_URL = $boxUrl })
} else {
    Say (Txt 'S0_1_slow' 'It''s still building - that can be normal on a slower connection. Leave it running')
    Say (Txt 'S0_1_slow_open' 'and open {URL} in your browser in a little while.' @{ URL = $url })
    foreach ($u in $lanUrls) { Say (Txt 'S0_1_lan' 'From another device on this network: {LAN_URL}' @{ LAN_URL = $u }) }
    Say (Txt 'S0_1_logs' '(To watch progress: docker compose logs -f --tail 20)')
}
