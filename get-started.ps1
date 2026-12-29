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
    [switch]$Full,
    # The language of these lines, such as -Lang es. The first run also asks for it.
    [string]$Lang = ''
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

# The language of the lines: -Lang, CGA_SETUP_LANG (the shell or .env), or the answer of the first run
# (Choose-Language below). A line with no translation is printed in English.
$script:SetupLang = if ($Lang -ne '') { $Lang } else { [string]$env:CGA_SETUP_LANG }
if ($script:SetupLang -notmatch '^[A-Za-z-]{2,12}$') { $script:SetupLang = '' }

# The terminal text of the setup flow (setup flow W-0770, wave V2): the same file as get-started.sh,
# scripts/install/setup_text.env. Txt KEY FALLBACK [@{ NAME = value }] returns the line KEY of that
# file when the file is in the current folder, and the fallback otherwise (the Docker check runs
# before the code is downloaded). Each fallback is the same text as its line in the file
# (tests/Feature/SetupInstallerTextTest.php checks that). Every {NAME} of the table is filled in.
function Txt([string]$key, [string]$fallback, [hashtable]$fill) {
    $text = $fallback
    $found = $false
    foreach ($name in @("scripts/install/setup_text.$script:SetupLang.env", 'scripts/install/setup_text.env')) {
        $file = Join-Path (Get-Location).Path $name
        if ($found -or -not (Test-Path -LiteralPath $file -PathType Leaf)) { continue }
        foreach ($line in [System.IO.File]::ReadAllLines($file)) {
            if ($line.StartsWith("$key=")) { $text = $line.Substring($key.Length + 1); $found = $true; break }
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

# Choose-Language: the first question of a first install, asked when the code folder holds the lines in
# more than one language. The language of Windows is offered first; Enter takes it.
function Choose-Language {
    if ($script:SetupLang -eq '') { $script:SetupLang = Get-EnvValue 'CGA_SETUP_LANG' }
    if ($script:SetupLang -ne '' -or (Test-Path '.env') -or $Rederive) { return }
    $names = [ordered]@{ 'en' = 'English' }
    foreach ($f in @(Get-ChildItem -Path 'scripts/install' -Filter 'setup_text.*.env' -ErrorAction SilentlyContinue | Sort-Object Name)) {
        if ($f.Name -notmatch '^setup_text\.([A-Za-z-]+)\.env$') { continue }
        $code = $Matches[1]
        $first = @([System.IO.File]::ReadAllLines($f.FullName) | Where-Object { $_ -like '# name=*' } | Select-Object -First 1)
        $names[$code] = if ($first.Count -gt 0) { $first[0].Substring(7) } else { $code }
    }
    if ($names.Count -lt 2) { return }
    $c = Get-UICulture
    $offer = $c.TwoLetterISOLanguageName
    if ($offer -eq 'zh') { $offer = if ($c.Name -match 'TW|HK|MO|Hant') { 'zh-Hant' } else { 'zh-Hans' } }
    if (-not $names.Contains($offer)) { $offer = 'en' }
    $script:SetupLang = $offer
    $list = @($names.Keys | ForEach-Object { "$_ $($names[$_])" }) -join ', '
    Say (Txt 'S0_1_language_list' 'Languages: {LIST}' @{ LIST = $list })
    $ans = Ask (Txt 'S0_1_language_ask' 'Type the code of your language, or press Enter for {CODE}:' @{ CODE = $offer }) $offer
    if ($names.Contains($ans)) { $script:SetupLang = $ans }
    else { Say (Txt 'S0_1_language_unknown' 'There are no lines in {CODE}. The language stays {OFFER}.' @{ CODE = $ans; OFFER = $offer }) }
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
Choose-Language
if ($script:SetupLang -ne '') { $env:CGA_SETUP_LANG = $script:SetupLang }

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
    Say ("      " + (Txt 'S0_1_win_skip_nopull' 'Update check skipped (-NoPull / CGA_NO_PULL=1). This box gets new code only when you update it by hand.'))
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
    # W-0793: every full install holds the map data and the communities of Earth.
    Set-EnvValue 'CGA_MAP_DATA' 'hold'
    Say (Txt 'S0_1_step3' '[3/5] Created your settings file (.env) from the defaults.')
} else {
    Say (Txt 'S0_1_step3_keep' '[3/5] Keeping your existing settings file (.env).')
}
# The language of these lines is kept for the next runs and the screen of this box.
if ($script:SetupLang -ne '' -and (Get-EnvValue 'CGA_SETUP_LANG') -ne $script:SetupLang) { Set-EnvValue 'CGA_SETUP_LANG' $script:SetupLang }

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

# The peak of the schedule: the largest number of ->ownProcess() entries (the engine pumps) that
# start in the same minute of a day. Only these start a PHP process of their own; every other
# entry runs in a branch of the one tick process. The same method as cga_sched_peak in
# scripts/install/light_lib.sh (read that comment); tests/deploy/test_sizing_family.sh checks
# the bash one on a sample file.
function Get-SchedulePeak([string]$path) {
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { return 0 }
    $buf = (@(Get-Content -LiteralPath $path) | Where-Object { $_ -notmatch '^\s*(//|/\*|\*)' }) -join ' '
    $cnt = New-Object int[] 1440
    $words = @{ Two = 2; Three = 3; Four = 4; Five = 5; Ten = 10; Fifteen = 15; Thirty = 30 }
    foreach ($st in $buf.Split(';')) {
        if (-not $st.Contains('->ownProcess()')) { continue }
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
# -- THE WEB APP NEED (php-fpm). The same rule as scripts/install/light_lib.sh (THE WEB APP
# NEED: read the rule and the measurement there). docker/php/entrypoint.sh sizes the php-fpm
# pool from the memory limit of the container: the code cache is a quarter of the limit (96 to
# 256 MB), the budget is CGA_FPM_MEM_PCT percent of the limit (80) less the code cache, and the
# workers are the budget over CGA_FPM_WORKER_MB (64). These functions turn the rule around.
function Get-FpmSet([string]$key, [int]$default) {
    $v = [Environment]::GetEnvironmentVariable($key)
    if (-not $v) { $v = ((Get-EnvValue $key) -replace '#.*$', '').Trim() }
    $n = 0
    if ([int]::TryParse("$v", [ref]$n) -and $n -gt 0) { return $n }
    return $default
}
function Get-FpmWorkersAt([int]$limitMb, [int]$workerMb = 0) {
    $worker = if ($workerMb -gt 0) { $workerMb } else { Get-FpmSet 'CGA_FPM_WORKER_MB' 64 }
    $pct = Get-FpmSet 'CGA_FPM_MEM_PCT' 80; if ($pct -gt 95) { $pct = 95 }
    $cache = [int][math]::Max(96, [math]::Min(256, [math]::Floor($limitMb / 4)))
    $cache = Get-FpmSet 'CGA_FPM_OPCACHE_MB' $cache
    $b = [int][math]::Floor($limitMb * $pct / 100) - $cache
    if ($b -lt 0) { return 0 }
    return [int][math]::Floor($b / $worker)
}
# The smallest limit at which the entrypoint rule funds that many workers.
function Get-FpmLimitMb([int]$workers, [int]$workerMb = 0) {
    $worker = if ($workerMb -gt 0) { $workerMb } else { Get-FpmSet 'CGA_FPM_WORKER_MB' 64 }
    $pct = Get-FpmSet 'CGA_FPM_MEM_PCT' 80; if ($pct -gt 95) { $pct = 95 }
    $l = $workers * $worker + 96
    while ($true) {
        $have = Get-FpmWorkersAt $l $worker
        if ($have -ge $workers) { break }
        $step = [int][math]::Floor(($workers - $have) * $worker * 100 / $pct); if ($step -lt 1) { $step = 1 }
        $l += $step
    }
    while ($l -gt 1 -and (Get-FpmWorkersAt ($l - 1) $worker) -ge $workers) { $l-- }
    return $l
}
# The full pool of this box: pm.max_children of docker/php/zz-pool.conf (16), at most 4 for
# each core. CGA_FPM_MAX_CHILDREN sets the count.
function Get-AppWorkers([int]$cores) {
    if ($cores -lt 1) { $cores = 4 }
    $n = 16
    $m = Select-String -Path 'docker/php/zz-pool.conf' -Pattern '^\s*pm\.max_children\s*=\s*(\d+)' -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($m) { $n = [int]$m.Matches[0].Groups[1].Value; if ($n -lt 1) { $n = 16 } }
    $top = [math]::Max(4, $cores * 4)
    if ($n -gt $top) { $n = $top }
    $n = Get-FpmSet 'CGA_FPM_MAX_CHILDREN' $n
    if ($n -lt 2) { $n = 2 }
    return [int]$n
}
# The need: the limit at which the entrypoint runs the full pool, with the worker size the
# entrypoint reads (CGA_FPM_WORKER_MB, 64), never below the start need. 1600 MB with the
# defaults on 4 cores.
function Get-AppNeedMb([int]$cores) {
    $set = Get-FpmSet 'CGA_MEM_APP_NEED_MB' 0
    if ($set -gt 0) { return $set }
    $need = Get-FpmLimitMb (Get-AppWorkers $cores)
    $floor = Get-AppFloorMb $cores
    if ($need -lt $floor) { $need = $floor }
    return $need
}
# The start need: the limit that holds the workers the pool starts with (pm.start_servers of
# docker/php/zz-pool.conf, 4), never above the full pool. 465 MB with the defaults.
function Get-AppFloorMb([int]$cores) {
    $set = Get-FpmSet 'CGA_MEM_APP_FLOOR_MB' 0
    if ($set -gt 0) { return $set }
    $n = 4
    $m = Select-String -Path 'docker/php/zz-pool.conf' -Pattern '^\s*pm\.start_servers\s*=\s*(\d+)' -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($m) { $n = [int]$m.Matches[0].Groups[1].Value; if ($n -lt 1) { $n = 4 } }
    $all = Get-AppWorkers $cores
    if ($n -gt $all) { $n = $all }
    if ($n -lt 2) { $n = 2 }
    return (Get-FpmLimitMb $n)
}
# The speech services (docker-compose.voice-assistant.yml): service, .env key, start need, full
# need. The same numbers as cga_voice_sizes in scripts/install/light_lib.sh; the measurements
# are named there.
function Get-VoiceSizes([string]$model) {
    $wf = 2048; $wn = 2048
    if ($model -eq '' -or $model -eq 'small-int8') { $wf = 980; $wn = 1024 }
    $rows = @(
        @{ svc = 'whisper';      key = 'VOICE_WHISPER_MEM'; floor = (Get-FpmSet 'CGA_MEM_WHISPER_FLOOR_MB' $wf);      need = (Get-FpmSet 'CGA_MEM_WHISPER_NEED_MB' $wn) },
        @{ svc = 'whisper_live'; key = 'VOICE_LIVE_MEM';    floor = (Get-FpmSet 'CGA_MEM_WHISPER_LIVE_FLOOR_MB' 256); need = (Get-FpmSet 'CGA_MEM_WHISPER_LIVE_NEED_MB' 512) },
        @{ svc = 'piper';        key = 'VOICE_PIPER_MEM';   floor = (Get-FpmSet 'CGA_MEM_PIPER_FLOOR_MB' 512);        need = (Get-FpmSet 'CGA_MEM_PIPER_NEED_MB' 512) }
    )
    foreach ($r in $rows) { if ($r.need -lt $r.floor) { $r.need = $r.floor } }
    return $rows
}

function Configure-HostMemory {
    # Docker's OWN memory ceiling is the truthful host: on native Linux (a
    # Pi, a server) it equals machine RAM; on Docker Desktop it is the VM's
    # allocation — sizing against raw machine RAM there would over-commit
    # the VM and resurrect the mutual postgres/etl OOM.
    $totalMb = 0
    try {
        $memBytes = [long](& { $ErrorActionPreference = 'Continue'; & docker info --format '{{.MemTotal}}' 2>$null })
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
        function Get-SchedulePeak([string]$path) { return (Select-String -Path $path -Pattern '->ownProcess\(\)' -ErrorAction SilentlyContinue | Measure-Object).Count }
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
    # -- THE PROFILE, DETECTED BY FACTS (setup flow wave V2, W-0793; the same rule as
    # get-started.sh, read the comment there). The order:
    #   public address (COMPOSE_FILE holds docker-compose.public.yml) -> serving
    #   geodata work running -> geodata;  mapping work queued or running -> mapping
    #   satellite or joined box -> serving;  map data present -> serving
    #   raw map files on this box -> geodata;  anything else -> serving
    # The database cannot be asked: a profile of an earlier check is kept; with none, the profile
    # comes from the stored map fact and the map files and is marked PROVISIONAL. An operator pin
    # is never overwritten: CGA_MEM_PROFILE in the environment, CGA_MEM_PROFILE_PIN=1, or a
    # CGA_MEM_PROFILE that differs from the value this script last wrote (CGA_MEM_PROFILE_AUTO).
    function ConvertTo-WholeMb($v) { $n = 0; if ([int]::TryParse(("$v").Trim(), [ref]$n)) { return $n }; return 0 }
    # Get-Tun KEY DEFAULT: a sizing value. The environment wins, then .env, then the default. A
    # value that .env does not hold is written there, so the operator sees it and can change it.
    function Get-Tun([string]$key, [int]$default) {
        $v = [Environment]::GetEnvironmentVariable($key)
        $file = ((Get-EnvValue $key) -replace '#.*$', '').Trim()
        if (-not $v) { $v = $file }
        if (-not $v) { $v = "$default" }
        if ($file -eq '') { Set-EnvValue $key $v }
        return (ConvertTo-WholeMb $v)
    }
    # Get-MemFacts: one bounded psql call (each query small, under a statement timeout). A table
    # or column a box does not have yet gives no line. No answer gives an empty table.
    function Get-MemFacts {
        $u = Get-EnvValue 'DB_USERNAME'; if ($u -eq '') { $u = 'fc_user' }
        $d = Get-EnvValue 'DB_DATABASE'; if ($d -eq '') { $d = 'fair_constitution' }
        $facts = @{}
        # Windows PowerShell 5.1 under 'Stop' ends a call at the first line a program writes to its error
        # output, also with 2>$null: a missing table or a warning of docker then read as "no answer".
        # Only this function and the calls it makes go on (2026-12-24, W-1025).
        $ErrorActionPreference = 'Continue'
        try {
            $out = & docker compose exec -T postgres psql -X -q -t -A -U $u -d $d `
                -c "SET statement_timeout = '15s'" `
                -c "SELECT 'db=ok'" `
                -c "SELECT 'db_mb=' || (pg_database_size(current_database()) / 1048576)" `
                -c "SELECT 'map_rows=' || (EXISTS (SELECT 1 FROM jurisdictions))::int" `
                -c "SELECT 'map_accepted=' || (count(*) > 0)::int FROM instance_settings WHERE map_accepted_at IS NOT NULL" `
                -c "SELECT 'geodata_work=' || count(*) FROM geodata_runs WHERE status = 'running'" `
                -c "SELECT 'mapping_work=' || count(*) FROM autoscale_runs WHERE status IN ('queued', 'sizing', 'mapping')" `
                -c "SELECT 'node_kind=' || coalesce(max(node_kind), '') FROM instance_settings" `
                -c "SELECT 'joined=' || (count(*) > 0)::int FROM instance_settings WHERE mirror_of_server_id IS NOT NULL" 2>$null
            foreach ($line in @($out)) { if ("$line" -match '^([a-z_]+)=(.*)$') { $facts[$Matches[1]] = $Matches[2].Trim() } }
        } catch { }
        return $facts
    }
    function Test-RawMapFiles {
        $p = ((Get-EnvValue 'ARCHIVE_PATH') -replace '"', '').Trim()
        if ($p -eq '') { return $false }
        return ((Test-Path -LiteralPath (Join-Path $p 'geoBoundaries_repo') -PathType Container) -or (Test-Path -LiteralPath (Join-Path $p 'worldpop_100m_latest') -PathType Container))
    }
    $profile   = Get-EnvValue 'CGA_MEM_PROFILE'
    $profAuto  = Get-EnvValue 'CGA_MEM_PROFILE_AUTO'
    $profProv  = Get-EnvValue 'CGA_MEM_PROFILE_PROVISIONAL'
    $mapWas    = Get-EnvValue 'CGA_MAP_LOADED'
    # The facts of the first start (CGA_FIRST_DB_MB, CGA_FIRST_MAP_LOADED): used while the settings file
    # holds no fact of its own and the database does not answer. Mirrors get-started.sh.
    $storedDbMb = Get-EnvValue 'DERIVED_DB_MB'; $firstFacts = $false
    if ("$storedDbMb" -eq '' -and "$mapWas" -eq '') {
        if ($env:CGA_FIRST_DB_MB -match '^[0-9]+$') { $storedDbMb = $env:CGA_FIRST_DB_MB; $firstFacts = $true }
        if ($env:CGA_FIRST_MAP_LOADED -match '^[01]$') { $mapWas = $env:CGA_FIRST_MAP_LOADED; $firstFacts = $true }
    }
    $mapLoaded = ($mapWas -eq '1')
    $dbMb = 0; $why = ''; $provisional = $false; $pinned = $false
    $publicBox = ((Get-EnvValue 'COMPOSE_FILE') -like '*docker-compose.public.yml*')
    if ($env:CGA_MEM_PROFILE) { $profile = $env:CGA_MEM_PROFILE; $pinned = $true }
    elseif ($profile -ne '' -and (Get-EnvValue 'CGA_MEM_PROFILE_PIN') -eq '1') { $pinned = $true }
    elseif ($profile -ne '' -and $profAuto -ne '' -and $profile -ne $profAuto) { $pinned = $true }
    elseif ($profile -ne '' -and $profAuto -eq '' -and $profile -notin @('geodata', 'mapping', 'light')) { $pinned = $true }
    if ($pinned) {
        $why = 'pin'; $dbMb = ConvertTo-WholeMb $storedDbMb
    } else {
        $facts = Get-MemFacts
        if ($firstFacts -and $facts['db'] -ne 'ok') {
            if ("$storedDbMb" -ne '') { Set-EnvValue 'DERIVED_DB_MB' "$storedDbMb" }
            Set-EnvValue 'CGA_MAP_LOADED' $(if ($mapLoaded) { '1' } else { '0' })
        }
        if ($facts['db'] -eq 'ok') {
            $dbMb = ConvertTo-WholeMb $facts['db_mb']
            $mapLoaded = ($facts['map_rows'] -eq '1' -or $facts['map_accepted'] -eq '1')
            if ($publicBox) { $new = 'serving'; $why = 'public' }
            elseif ((ConvertTo-WholeMb $facts['geodata_work']) -gt 0) { $new = 'geodata'; $why = 'geodata_work' }
            elseif ((ConvertTo-WholeMb $facts['mapping_work']) -gt 0) { $new = 'mapping'; $why = 'mapping_work' }
            elseif ($facts['node_kind'] -eq 'satellite') { $new = 'serving'; $why = 'satellite' }
            elseif ($facts['joined'] -eq '1') { $new = 'serving'; $why = 'joined' }
            elseif ($mapLoaded) { $new = 'serving'; $why = 'map_loaded' }
            elseif (Test-RawMapFiles) { $new = 'geodata'; $why = 'raw_files' }
            else { $new = 'serving'; $why = 'empty' }
            Set-EnvValue 'DERIVED_DB_MB' "$dbMb"
            Set-EnvValue 'CGA_MAP_LOADED' $(if ($mapLoaded) { '1' } else { '0' })
        } elseif ($publicBox) {
            $new = 'serving'; $why = 'public'; $dbMb = ConvertTo-WholeMb $storedDbMb
        } elseif ($profile -ne '' -and $profProv -ne '1') {
            $new = $profile; $why = 'kept'; $dbMb = ConvertTo-WholeMb $storedDbMb
        } else {
            $provisional = $true; $dbMb = ConvertTo-WholeMb $storedDbMb
            if ($mapLoaded) { $new = 'serving'; $why = 'map_loaded' }
            elseif (Test-RawMapFiles) { $new = 'geodata'; $why = 'raw_files' }
            else { $new = 'serving'; $why = 'empty' }
        }
        if ($profile -ne '' -and $new -ne $profile -and -not $Rederive) {
            $Rederive = $true
            Say ("  " + (Txt 'S0_1_mem_changed' 'The work of this box changed ({FROM} -> {TO}). Every memory value is measured again.' @{ FROM = $profile; TO = $new }))
        } elseif (-not $provisional -and $why -ne 'kept' -and -not $Rederive -and ($profProv -eq '1' -or ($(if ($mapWas -eq '1') { '1' } else { '0' })) -ne $(if ($mapLoaded) { '1' } else { '0' }))) {
            $Rederive = $true
            Say ("  " + (Txt 'S0_1_mem_facts_new' 'The database answered with new facts about this box. Every memory value is measured again.'))
        }
        $profile = $new
    }
    switch ($why) {
        'public'       { Say ("      " + (Txt 'S0_1_mem_why_public' 'This box has a public address, so it serves people. The database comes first, also while map work runs.')) }
        'pin'          { Say ("      " + (Txt 'S0_1_mem_why_pin' 'The profile is set by hand (CGA_MEM_PROFILE). It is kept.')) }
        'geodata_work' { Say ("      " + (Txt 'S0_1_mem_why_geodata_work' 'Map data is being built from the public sources, so the map builder comes first.')) }
        'mapping_work' { Say ("      " + (Txt 'S0_1_mem_why_mapping_work' 'District maps are being drawn, so the background jobs come first.')) }
        'satellite'    { Say ("      " + (Txt 'S0_1_mem_why_satellite' 'This box is a satellite of another node. It serves people, so the database comes first.')) }
        'joined'       { Say ("      " + (Txt 'S0_1_mem_why_joined' 'This box keeps a copy of another node. It serves people, so the database comes first.')) }
        'map_loaded'   { Say ("      " + (Txt 'S0_1_mem_why_map_loaded' 'The map data is loaded and no map work is waiting, so the database comes first.')) }
        'raw_files'    { Say ("      " + (Txt 'S0_1_mem_why_raw_files' 'The map source files are on this box and the map is not loaded yet, so the map builder comes first.')) }
        'empty'        { Say ("      " + (Txt 'S0_1_mem_why_empty' 'The map is not loaded yet and no map work is waiting. The box serves people first.')) }
        'kept'         { Say ("      " + (Txt 'S0_1_mem_why_kept' 'The database did not answer. The profile of the last check is kept.')) }
    }
    if ($provisional) { Say ("      " + (Txt 'S0_1_mem_provisional' 'The database did not answer, so this profile is provisional. The next run of ./get-started.sh checks again.')) }
    # 'open' (operator pin only): the legacy overcommit posture - postgres
    # 60% of host, everything else uncapped. The E-box speed gate
    # (2026-09-01) proved closed shares must come from REAL peaks (cgroup
    # memory.peak over a run), not snapshots. Mirrors get-started.sh.
    if ($profile -eq 'open') {
        $sh = @{ pg=0; etl=0; horizon=0; app=0; vite=0; rcache=0; rqueue=0; aux=0 }
        $pgMb = Clamp ($totalMb * 0.60) 1024 262144
        $orderDefault = ''
    } elseif ($profile -eq 'mapping') {
        $sh = @{ pg=260; etl=15;  horizon=430; app=25; vite=70; rcache=75; rqueue=60; aux=65 }
        $orderDefault = 'horizon postgres app nginx redis_queue redis_cache scheduler etl mas matrix livekit edge whisper whisper_live piper vite'
    } elseif ($profile -eq 'serving') {
        # A box after setup: reads, rooms, login. Postgres and the app carry the load; Horizon
        # runs background jobs only; no ingest. Mirrors get-started.sh.
        $sh = @{ pg=380; etl=10;  horizon=200; app=140; vite=20; rcache=80; rqueue=40; aux=130 }
        $orderDefault = 'postgres app nginx redis_queue redis_cache mas matrix whisper whisper_live piper scheduler horizon livekit edge vite etl'
    } else {
        $sh = @{ pg=340; etl=340; horizon=100; app=30; vite=50; rcache=60; rqueue=40; aux=40 }
        $orderDefault = 'etl postgres app nginx redis_queue redis_cache horizon scheduler mas matrix livekit edge whisper whisper_live piper vite'
    }
    $auxMb = Clamp ($budgetMb * $sh.aux / 1000.0) 640 4096
    $open  = ($profile -eq 'open')

    # -- THE ALLOCATOR (operator order 2026-09-19, revised in setup flow wave V2; mirrors
    # get-started.sh, read the contract there). Each service the box runs has a FLOOR (what it
    # holds to start), a NEED (what it holds at its busiest) and a WANT (the profile share, never
    # below the need). Wants fit: every service gets its want. Needs fit: need plus one shared
    # factor of the rest. Floors fit: every floor, then the needs in the order of the box's work
    # (CGA_MEM_ORDER) while they fit; the first service whose need does not fit gets all that is
    # left, and the services after it keep their floors. Floors do not
    # fit: no memory limit is written and the script stops in plain words.
    $hzSups = (Select-String -Path 'config/horizon.php' -Pattern "^        'supervisor-[a-z0-9-]+' => \[" -ErrorAction SilentlyContinue | Measure-Object).Count
    if ($hzSups -lt 1) { $hzSups = 6 }
    $hzMaster = [int](Clamp ($totalMb * 16 / 1024.0) 64 256)
    # THE TRUE FLOOR (Voyager 2026-12-16; mirrors get-started.sh, read the comment there).
    # Horizon at rest is the master, each supervisor and each pool at its idle width: with six
    # supervisors, 18 PHP processes that share no memory. Measured: one idle process holds
    # 56 MB with the command-line code cache off (66 MB with it on). 64 MB a process, and
    # 64 MB for the program pages the processes share and the kernel memory of the group.
    $hzPer  = Get-Tun 'CGA_MEM_HORIZON_MB_PER_PROCESS' 64
    $hzBase = Get-Tun 'CGA_MEM_HORIZON_BASE_MB' 64
    if ($hzPer -lt 1) { $hzPer = 64 }
    $hzProcs = 1 + $hzSups + 2 * $hzSups - 1
    $floorHorizon = $hzBase + $hzProcs * $hzPer
    $needHorizon  = $hzMaster + ($hzSups + 2 * $hzSups - 1) * $hzPer + 2 * (256 - $hzPer)
    if ($needHorizon -lt $floorHorizon) { $needHorizon = $floorHorizon }
    # The clock need, from its real process count (the same rule as get-started.sh; the count and
    # the measurement are in scripts/install/light_lib.sh, cga_sched_need_mb): the clock itself,
    # the tick, four branches of the tick (CGA_CLOCK_BRANCHES), and one process for each entry with a process of its
    # own in the busiest minute. One process is 64 MB (56 MB measured).
    # THE CLOCK FLOOR (Voyager 2026-12-17; mirrors get-started.sh, read the measurement there):
    # the tick, every entry with a process of its own that is switched on, and two branches (the
    # count the tick always allows). base + (own processes switched on + 2) x one process, never
    # below base + 4 x one process. Six pumps: 576 MB. Pumps off (CGA_ENGINE_PUMPS=false): 320 MB.
    # At 320 MB with six pumps on, Voyager's ticks took 25 to 54 seconds and entries did not start.
    $schedBase = Get-Tun 'CGA_MEM_CLOCK_BASE_MB' 64
    $schedPer  = Get-Tun 'CGA_MEM_CLOCK_MB_PER_PROCESS' 64
    if ($schedPer -lt 1) { $schedPer = 64 }
    $bg = [int](Get-SchedulePeak 'routes/console.php'); if ($bg -lt 1) { $bg = 6 }
    $schedBranches = 0
    $brText = [Environment]::GetEnvironmentVariable('CGA_CLOCK_BRANCHES')
    if (-not $brText) { $brText = ((Get-EnvValue 'CGA_CLOCK_BRANCHES') -replace '#.*$', '').Trim() }
    if (-not [int]::TryParse("$brText", [ref]$schedBranches) -or $schedBranches -lt 1) { $schedBranches = 4 }
    $needScheduler  = $schedBase + ($bg + 2 + $schedBranches) * $schedPer
    $schedOn = $bg
    $pumpsText = ((Get-EnvValue 'CGA_ENGINE_PUMPS') -replace '#.*$', '' -replace '["'' ]', '').Trim().ToLowerInvariant()
    if ($pumpsText -in @('false', '(false)', '0')) { $schedOn = 0 }
    $floorScheduler = $schedBase + ($schedOn + 2) * $schedPer
    if ($floorScheduler -lt ($schedBase + 4 * $schedPer)) { $floorScheduler = $schedBase + 4 * $schedPer }
    # The database need grows with what the database holds (the same rule as get-started.sh).
    $floorPg  = 1024
    $pgPerGb  = Get-Tun 'CGA_MEM_PG_NEED_MB_PER_GB' 64
    $pgMaxPct = Get-Tun 'CGA_MEM_PG_NEED_MAX_PCT' 50
    if ($dbMb -gt 0) { $needPg = $floorPg + [int][math]::Floor($dbMb * $pgPerGb / 1024) }
    elseif ($mapLoaded) { $needPg = [int][math]::Floor($budgetMb * $sh.pg / 1000) }
    else { $needPg = $floorPg }
    $pgTop = [int][math]::Floor($budgetMb * $pgMaxPct / 100)
    if ($needPg -gt $pgTop) { $needPg = $pgTop }
    if ($needPg -lt $floorPg) { $needPg = $floorPg }
    # Cores (Docker's own count is the truthful host, same as memory). The web app need and the
    # parallel posture of the database read it.
    $cores = 0
    try { $cores = [int](& { $ErrorActionPreference = 'Continue'; & docker info --format '{{.NCPU}}' 2>$null }) } catch { }
    if ($cores -le 0) { try { $cores = [int]$env:NUMBER_OF_PROCESSORS } catch { } }
    if ($cores -le 0) { $cores = 4 }
    # The web app need, from the real php-fpm pool (THE WEB APP NEED, above). The need is the
    # limit that holds the full pool; the floor is the limit that holds the workers the pool
    # starts with (4).
    $floorApp = Get-AppFloorMb $cores
    $needApp  = Get-AppNeedMb $cores
    if ($needApp -lt $floorApp) { $needApp = $floorApp }
    # The ledger of the values this function wrote. A speech limit that .env holds and the
    # ledger does not name was set by hand.
    $ledgerNow = @((Get-EnvValue 'DERIVED_KEYS') -split ',' | Where-Object { $_ -ne '' })
    $runVoice = $false; $voiceKept = @(); $voiceRows = @()

    $cprof = ',' + (Get-EnvValue 'COMPOSE_PROFILES') + ','
    $cfile = Get-EnvValue 'COMPOSE_FILE'
    $runVite    = if ($cprof -like '*,dev,*')   { 1 } else { 0 }
    $runLivekit = if ($cprof -like '*,voice,*') { 1 } else { 0 }
    $runEdge    = 0
    if ($cfile -like '*docker-compose.public.yml*') { $runEdge = 1; $runLivekit = 1 }

    $svc = [System.Collections.ArrayList]::new()
    function Claim($svcName, $name, $floor, $need, $want, $ceiling, $runs) {
        if (-not $runs) { return @{ svc=$svcName; name=$name; cap=[int]$need; claim=$false } }
        $w = [int][math]::Floor($want); if ($w -gt $ceiling) { $w = $ceiling }; if ($w -lt $need) { $w = [int]$need }
        return @{ svc=$svcName; name=$name; floor=[int]$floor; need=[int]$need; want=$w; claim=$true }
    }
    function Get-SvcLabel([string]$s) {
        switch ($s) {
            'postgres'    { return (Txt 'S0_1_mem_svc_postgres' 'database') }
            'horizon'     { return (Txt 'S0_1_mem_svc_horizon' 'background jobs') }
            'app'         { return (Txt 'S0_1_mem_svc_app' 'web app') }
            'vite'        { return (Txt 'S0_1_mem_svc_vite' 'interface dev server') }
            'etl'         { return (Txt 'S0_1_mem_svc_etl' 'map builder') }
            'redis_cache' { return (Txt 'S0_1_mem_svc_redis_cache' 'cache') }
            'redis_queue' { return (Txt 'S0_1_mem_svc_redis_queue' 'job queue') }
            'matrix'      { return (Txt 'S0_1_mem_svc_matrix' 'chat') }
            'scheduler'   { return (Txt 'S0_1_mem_svc_scheduler' 'clock') }
            'mas'         { return (Txt 'S0_1_mem_svc_mas' 'sign-in service') }
            'nginx'       { return (Txt 'S0_1_mem_svc_nginx' 'web server') }
            'livekit'     { return (Txt 'S0_1_mem_svc_livekit' 'calls') }
            'edge'        { return (Txt 'S0_1_mem_svc_edge' 'public address') }
            'whisper'      { return (Txt 'S0_1_mem_svc_whisper' 'speech to text') }
            'whisper_live' { return (Txt 'S0_1_mem_svc_whisper_live' 'live speech to text') }
            'piper'        { return (Txt 'S0_1_mem_svc_piper' 'text to speech') }
        }
        return $s
    }
    if ($open) {
        # 'open' keeps its legacy uncapped posture (host size everywhere).
        $rqDataMb = [int](Clamp ($totalMb / 20.0) 192 512)
    } else {
        [void]$svc.Add((Claim 'postgres'    'pg_mb'         $floorPg        $needPg         ($budgetMb * $sh.pg      / 1000) 262144 $true))
        [void]$svc.Add((Claim 'horizon'     'mem_horizon'   $floorHorizon   $needHorizon    ($budgetMb * $sh.horizon / 1000)  65536 $true))
        [void]$svc.Add((Claim 'app'         'mem_app'       $floorApp       $needApp        ($budgetMb * $sh.app     / 1000)   8192 $true))
        [void]$svc.Add((Claim 'vite'        'mem_vite'      256             256             ($budgetMb * $sh.vite    / 1000)   4096 $runVite))
        [void]$svc.Add((Claim 'etl'         'mem_etl'       96              96              ($budgetMb * $sh.etl     / 1000) 262144 $true))
        [void]$svc.Add((Claim 'redis_cache' 'rc_mb'         128             256             ($budgetMb * $sh.rcache  / 1000)  16384 $true))
        # Persistent queue: 40% data + 40% copy-on-write + 20% overhead. Its floor holds a 96 MB queue.
        [void]$svc.Add((Claim 'redis_queue' 'rq_mb'         240             480             ($budgetMb * $sh.rqueue  / 1000)   2048 $true))
        [void]$svc.Add((Claim 'matrix'      'mem_matrix'    128             160             ($auxMb * 30 / 100)                4096 $true))
        [void]$svc.Add((Claim 'scheduler'   'mem_scheduler' $floorScheduler $needScheduler  ($auxMb * 40 / 100)                2048 $true))
        [void]$svc.Add((Claim 'mas'         'mem_mas'       128             128             ($auxMb * 10 / 100)                1024 $true))
        [void]$svc.Add((Claim 'nginx'       'mem_nginx'     32              32              ($auxMb * 5  / 100)                 512 $true))
        [void]$svc.Add((Claim 'livekit'     'mem_livekit'   256             256             ($auxMb * 10 / 100)                2048 $runLivekit))
        [void]$svc.Add((Claim 'edge'        'mem_edge'      128             128             ($auxMb * 5  / 100)                1024 $runEdge))
        # THE SPEECH SERVICES IN THE PLAN (mirrors get-started.sh, read the comment there). Each
        # speech service is a part with a start need and a full need. A limit set by hand (in
        # .env, not in the ledger) is kept as its claim. When the start needs with speech do not
        # fit in the budget, speech leaves the plan and its limits stay as they are.
        $nBase = $svc.Count
        function ConvertTo-MemMb([string]$v, [int]$default) {
            $m = [regex]::Match(("$v" -replace '#.*$', '').Trim().ToLower(), '^(\d+)\s*([kmg]?)b?$')
            if (-not $m.Success) { return $default }
            $n = [long]$m.Groups[1].Value
            switch ($m.Groups[2].Value) { 'g' { $n = $n * 1024 } 'm' { } 'k' { $n = [long][math]::Floor($n / 1024) } default { $n = [long][math]::Floor($n / 1048576) } }
            if ($n -le 0) { return $default }
            return [int]$n
        }
        # docker-compose.speech.yml alone (the voice of the box) runs text to speech only.
        $speechOnly = ($cfile -like '*docker-compose.speech.yml*' -and $cfile -notlike '*docker-compose.voice-assistant.yml*')
        if ($speechOnly -or $cfile -like '*docker-compose.voice-assistant.yml*') {
            $runVoice = $true
            $voiceRows = @(Get-VoiceSizes (((Get-EnvValue 'VOICE_WHISPER_MODEL') -replace '#.*$', '').Trim()))
            if ($speechOnly) { $voiceRows = @($voiceRows | Where-Object { $_.svc -eq 'piper' }) }
            foreach ($v in $voiceRows) {
                $vCur = ConvertTo-MemMb (Get-EnvValue $v.key) 0
                if ($vCur -gt 0 -and $ledgerNow -notcontains $v.key) {
                    $voiceKept += $v.svc
                    [void]$svc.Add((Claim $v.svc ("mem_" + $v.svc) $vCur $vCur $vCur $vCur $true))
                } else {
                    [void]$svc.Add((Claim $v.svc ("mem_" + $v.svc) $v.floor $v.need $v.need $v.need $true))
                }
            }
        }
        $sumFloor = 0; $sumNeed = 0; $sumWant = 0
        foreach ($c in $svc) { if ($c.claim) { $sumFloor += $c.floor; $sumNeed += $c.need; $sumWant += $c.want } }
        if ($runVoice -and $sumFloor -gt $budgetMb) {
            $runVoice = $false; $voiceKept = @()
            while ($svc.Count -gt $nBase) { $svc.RemoveAt($svc.Count - 1) }
            $sumFloor = 0; $sumNeed = 0; $sumWant = 0
            foreach ($c in $svc) { if ($c.claim) { $sumFloor += $c.floor; $sumNeed += $c.need; $sumWant += $c.want } }
        }
        $caps = @{}
        foreach ($c in $svc) { if (-not $c.claim) { $caps[$c.name] = $c.cap } }
        $minHost = [int][math]::Floor($sumNeed * 100 / $budgetPct) + 1
        $memOff = @(); $memRegime = ''
        # The order of the box's work (CGA_MEM_ORDER, or the order of the profile). A service the
        # order does not name comes last, in claim order.
        $orderText = Get-EnvValue 'CGA_MEM_ORDER'
        if ($env:CGA_MEM_ORDER) { $orderText = $env:CGA_MEM_ORDER }
        if ($orderText -eq '') { $orderText = $orderDefault }
        $order = @($orderText -split '[,\s]+' | Where-Object { $_ -ne '' })
        foreach ($c in $svc) { if ($c.claim -and $order -notcontains $c.svc) { $order += $c.svc } }
        if ($sumWant -le $budgetMb) {
            foreach ($c in $svc) { if ($c.claim) { $caps[$c.name] = $c.want } }
            Say ("      " + (Txt 'S0_1_mem_fits' 'Every part gets its full share.'))
        } elseif ($sumNeed -le $budgetMb) {
            foreach ($c in $svc) { if ($c.claim) { $caps[$c.name] = $c.need + [int][math]::Floor(($c.want - $c.need) * ($budgetMb - $sumNeed) / [double]($sumWant - $sumNeed)) } }
            Say ("      " + (Txt 'S0_1_mem_needs' 'Every part gets its need. The rest is shared by the profile.'))
        } elseif ($sumFloor -le $budgetMb) {
            $left = $budgetMb - $sumFloor
            foreach ($c in $svc) { if ($c.claim) { $caps[$c.name] = $c.floor } }
            # Strictly in the order of the box's work (Voyager 2026-12-17; mirrors get-started.sh):
            # a part whose gap fits gets its full need. The FIRST part whose gap does not fit gets
            # all that is left, and the parts after it keep their floors.
            $served = @(); $restPart = $null
            foreach ($s in $order) {
                $c = $svc | Where-Object { $_.claim -and $_.svc -eq $s } | Select-Object -First 1
                if (-not $c) { continue }
                $gap = $c.need - $c.floor
                if ($gap -le $left) { $caps[$c.name] = $c.need; $left -= $gap; $served += $s }
                else {
                    if ($left -gt 0) { $caps[$c.name] = $c.floor + $left; $left = 0; $restPart = $c }
                    break
                }
            }
            $servedText = (@($served | ForEach-Object { Get-SvcLabel $_ }) -join ', ')
            if ($servedText -ne '') {
                Say ("      " + (Txt 'S0_1_mem_order' 'The needs ({NEED} MB) are larger than the budget. Each part gets what it needs to start. Then these parts get their full need, in this order: {ORDER}. A computer with {MIN} MB holds every need.' @{ NEED = $sumNeed; ORDER = $servedText; MIN = $minHost }))
            } else {
                Say ("      " + (Txt 'S0_1_mem_order_none' 'The needs ({NEED} MB) are larger than the budget. Each part gets what it needs to start. A computer with {MIN} MB holds every need.' @{ NEED = $sumNeed; MIN = $minHost }))
            }
            if ($restPart) {
                Say ("      " + (Txt 'S0_1_mem_order_rest' 'The part {PART} is next in the order. It gets all that is left: {CAP} MB of its need of {PNEED} MB. The parts after it get what they need to start.' @{ PART = (Get-SvcLabel $restPart.svc); CAP = $caps[$restPart.name]; PNEED = $restPart.need }))
            } else {
                Say ("      " + (Txt 'S0_1_mem_order_floors' 'The other parts get what they need to start.'))
            }
        } elseif ((Get-EnvValue 'DERIVED_HOST_MB') -ne '') {
            # An installed full box that an earlier run sized and started (the ledger names its host).
            # It keeps running. The budget cannot hold every floor, so the script chooses, in the
            # order of the box's work: each part gets its floor while the floors fit. A part that
            # does not fit and that no other part waits for (background jobs, clock) is NOT
            # STARTED: a cap below the floor makes a part stop and start again without end
            # (Voyager 2026-12-16). Its cap in .env is its floor and CGA_SCALE_<PART>=0 keeps it
            # off. Then the parts that run get their needs in the same order while the budget
            # lasts. Mirrors get-started.sh.
            $memRegime = 'kept'
            $left = $budgetMb; $coreShort = $false; $got = @{}
            # Two passes, so the result does not depend on where a part stands in the order.
            # First the parts the box cannot run without get their floors. Then the two parts
            # that can stay off (background jobs, clock) get their floors from what is left.
            foreach ($pass in @('core', 'optional')) {
                foreach ($s in $order) {
                    $optional = ($s -eq 'horizon' -or $s -eq 'scheduler')
                    if (($pass -eq 'core') -eq $optional) { continue }
                    $c = $svc | Where-Object { $_.claim -and $_.svc -eq $s } | Select-Object -First 1
                    if (-not $c) { continue }
                    if ($c.floor -le $left) { $got[$c.name] = $true; $caps[$c.name] = $c.floor; $left -= $c.floor }
                    elseif ($optional) { $memOff += $s }
                    else { $coreShort = $true }
                }
                if ($coreShort) { break }
            }
            if (-not $coreShort) {
                foreach ($s in $order) {
                    $c = $svc | Where-Object { $_.claim -and $_.svc -eq $s } | Select-Object -First 1
                    if (-not $c) { continue }
                    if (-not $got[$c.name]) { $caps[$c.name] = $c.floor; continue }   # not started: the floor, for a start by hand
                    if ($left -le 0) { continue }
                    $gap = [Math]::Min($c.need - $c.floor, $left)
                    $caps[$c.name] = $c.floor + $gap; $left -= $gap
                }
                $offText = (@($memOff | ForEach-Object { Get-SvcLabel $_ }) -join ', '); if ($offText -eq '') { $offText = '-' }
                Say ("      " + (Txt 'S0_1_mem_kept_order' 'This computer is small for the full install it runs. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. This box was sized and started before, so it keeps running. The parts get what they need to start in the order of the work of this box. These parts do not fit and are not started: {OFF}. A part with a limit below its start need stops and starts again without end, so it stays off. A computer with at least {MIN} MB holds every part.' @{ FLOORS = $sumFloor; BUDGET = $budgetMb; OFF = $offText; MIN = ([int][math]::Floor($sumFloor * 100 / $budgetPct) + 1) }))
            } else {
            # A part the box cannot run without does not fit. No choice keeps the box whole, so
            # every part gets a share in proportion to its floor.
            $memRegime = 'kept_all'; $memOff = @()
            foreach ($c in $svc) { if ($c.claim) { $caps[$c.name] = [int][math]::Floor($c.floor * $budgetMb / [double]$sumFloor) } }
            Say ("      " + (Txt 'S0_1_mem_floor_kept' 'This computer is small for the full install it runs. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. This box was sized and started before, so it keeps running. Each part gets a share of the budget in proportion to its start need. A part can stop under load and start again. A computer with at least {MIN} MB holds every part.' @{ FLOORS = $sumFloor; BUDGET = $budgetMb; MIN = ([int][math]::Floor($sumFloor * 100 / $budgetPct) + 1) }))
            }
        } else {
            throw (Txt 'S0_1_win_mem_floor' 'This computer is too small for the full install. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. No part of the app was started and no memory limit was written. The settings file (.env) keeps the other values this run wrote. Use the light install (.\get-started.ps1 -Light) when a prebuilt release is published, or a computer with at least {MIN} MB.' @{ FLOORS = $sumFloor; BUDGET = $budgetMb; MIN = ([int][math]::Floor($sumFloor * 100 / $budgetPct) + 1) })
        }
        $pgMb = $caps['pg_mb']; $rcMb = $caps['rc_mb']; $rqMb = $caps['rq_mb']
        # The speech services that are NOT in the plan (their start needs do not fit in the
        # budget): their limits stay as they are, and the line says what they can take. Mirrors
        # get-started.sh (print_voice_memory).
        if (($speechOnly -or $cfile -like '*docker-compose.voice-assistant.yml*') -and -not $runVoice) {
            $voiceMb = if ($speechOnly) { ConvertTo-MemMb (Get-EnvValue 'VOICE_PIPER_MEM') 512 } else { (ConvertTo-MemMb (Get-EnvValue 'VOICE_WHISPER_MEM') 2048) + (ConvertTo-MemMb (Get-EnvValue 'VOICE_LIVE_MEM') 512) + (ConvertTo-MemMb (Get-EnvValue 'VOICE_PIPER_MEM') 512) }
            $capSum = 0
            foreach ($c in $svc) { if ($c.claim -and $memOff -notcontains $c.svc) { $capSum += [int]$caps[$c.name] } }
            Say ("      " + (Txt 'S0_1_mem_voice' 'The speech services are not in this plan: what they need to start does not fit in the budget. Their limits stay as they are, {VOICE} MB together (VOICE_WHISPER_MEM, VOICE_LIVE_MEM, VOICE_PIPER_MEM in .env). The plan and the speech limits total {TOTAL} MB. This computer has {HOST} MB.' @{ VOICE = $voiceMb; TOTAL = ($capSum + $voiceMb); HOST = $totalMb }))
            if (-not $speechOnly -and ($capSum + $voiceMb) -gt $totalMb) {
                Say ("      " + (Txt 'S0_1_mem_voice_over' 'The total is larger than this computer. When speech to text works at its limit, the computer can run short of memory. To prevent this, set a lower VOICE_WHISPER_MEM, or a lower HOST_BUDGET_PCT, in .env.'))
            }
        }
        foreach ($v in $voiceRows) {
            if ($runVoice -and $voiceKept -contains $v.svc) {
                Say ("      " + (Get-SvcLabel $v.svc) + ": " + (Get-EnvValue $v.key) + "  " + (Txt 'S0_1_mem_kept_hand' 'set by hand, kept'))
            }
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
    # (The cores are read above, before THE ALLOCATOR.)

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

    # The speech limits of the plan. A limit set by hand is not written.
    if ($runVoice -and -not $open) {
        foreach ($v in $voiceRows) {
            if ($voiceKept -contains $v.svc) { continue }
            $derived[$v.key] = "$($caps['mem_' + $v.svc])m"
        }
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
        Say ("  " + (Txt 'S0_1_host_ram_changed' 'The memory of this computer changed ({FROM} MB to {TO} MB). Every memory value is measured again.' @{ FROM = $prevHost; TO = $totalMb }))
    }
    # THE CORES TRIGGER (operator order 2026-09-19, mirrors get-started.sh): a
    # resize that changes the cores and keeps the RAM re-derives too.
    $derived['DERIVED_HOST_CORES'] = "$cores"
    $prevCores = Get-EnvValue 'DERIVED_HOST_CORES'
    if ($prevCores -ne '' -and $prevCores -ne "$cores" -and -not $Rederive) {
        $Rederive = $true
        Say ("  " + (Txt 'S0_1_host_cores_changed' 'The number of processor cores changed ({FROM} to {TO}). Every memory value is measured again.' @{ FROM = $prevCores; TO = $cores }))
    }
    # A LIMIT BELOW THE START NEED IS MEASURED AGAIN (Voyager 2026-12-16; mirrors get-started.sh).
    # A stored limit of the background jobs or of the clock that is below the true floor makes
    # that part stop and start again without end, so a ledger value is replaced in this run. A
    # value set by hand is kept, and the script says so.
    if (-not $open -and $memRegime -ne 'kept_all') {
        foreach ($f in @(@('MEM_HORIZON', $floorHorizon, 'horizon'), @('MEM_SCHEDULER', $floorScheduler, 'scheduler'), @('MEM_APP', $floorApp, 'app'))) {
            if ($memOff -contains $f[2]) { continue }
            # The value can end in g, m, k or hold bytes, as in get-started.sh (mem_to_mb).
            $curMb = 0
            $mm = [regex]::Match(("$(Get-EnvValue $f[0])").Trim().ToLower(), '^(\d+)\s*([kmg]?)b?$')
            if ($mm.Success) {
                $nn = [long]$mm.Groups[1].Value
                switch ($mm.Groups[2].Value) { 'g' { $nn = $nn * 1024 } 'm' { } 'k' { $nn = [long][math]::Floor($nn / 1024) } default { $nn = [long][math]::Floor($nn / 1048576) } }
                $curMb = [int][math]::Min($nn, [int]::MaxValue)
            }
            if ($curMb -le 0 -or $curMb -ge $f[1]) { continue }
            if ($ledgerBoot -or $ledger -contains $f[0]) {
                if (-not $Rederive) {
                    $Rederive = $true
                    Say ("  " + (Txt 'S0_1_mem_cap_below_floor' 'The memory limit of the part {PART} ({CUR} MB) is below what it needs to start ({FLOOR} MB). Every memory value is measured again.' @{ PART = (Get-SvcLabel $f[2]); CUR = $curMb; FLOOR = $f[1] }))
                }
            } else {
                Say ("  " + (Txt 'S0_1_mem_pin_below_floor' 'The memory limit of the part {PART} is set by hand to {CUR} MB. That is below what it needs to start ({FLOOR} MB). The part can stop and start again without end. Set {KEY} to {FLOOR}m or more in .env.' @{ PART = (Get-SvcLabel $f[2]); CUR = $curMb; FLOOR = $f[1]; KEY = $f[0] }))
            }
        }
    }
    # The speech services joined the plan in this run (a speech key the plan sizes is not in
    # .env yet): the other limits must make room, so every ledger value is measured again.
    if ($runVoice -and -not $open -and -not $ledgerBoot -and -not $Rederive) {
        foreach ($v in $voiceRows) {
            if ($voiceKept -contains $v.svc) { continue }
            if ((Get-EnvValue $v.key) -eq '') {
                $Rederive = $true
                Say ("  " + (Txt 'S0_1_mem_voice_joined' 'The speech services are now parts of the memory plan. Every memory value is measured again.'))
                break
            }
        }
    }
    # THE PLAN OF THE CODE IS APPLIED ON EVERY RUN (Voyager 2026-12-17; mirrors get-started.sh).
    # A value in the ledger follows what the current code derives for this computer on every
    # run, not only after -Rederive. A value set by hand (not in the ledger) stays. A rewrite in
    # a run that no trigger above named is a change of the plan in the code: one line says so.
    $wrote = @()
    $planChanged = $false
    foreach ($k in $derived.Keys) {
        $cur = Get-EnvValue $k
        if ($cur -eq '') {
            Set-EnvValue $k $derived[$k]; $wrote += $k
            if ($ledger -notcontains $k) { $ledger += $k }
        } elseif ($ledgerBoot) {
            if ($cur -ne $derived[$k]) { Set-EnvValue $k $derived[$k]; $wrote += $k; Say ("      " + (Txt 'S0_1_derived_boot' 'Set {KEY} from {FROM} to {TO}. This is the first full measurement of this computer.' @{ KEY = $k; FROM = $cur; TO = $derived[$k] })) }
            if ($ledger -notcontains $k) { $ledger += $k }
        } elseif ($ledger -contains $k -and $cur -ne $derived[$k]) {
            if (-not $Rederive -and -not $planChanged) {
                $planChanged = $true
                Say ("  " + (Txt 'S0_1_mem_plan_changed' 'The memory plan in the code changed. Each value this script set before is set again. A value set by hand stays as it is.'))
            }
            Set-EnvValue $k $derived[$k]; $wrote += $k
            Say ("      " + (Txt 'S0_1_rederived' 'Changed {KEY} from {FROM} to {TO}.' @{ KEY = $k; FROM = $cur; TO = $derived[$k] }))
        }
    }
    if ((Get-EnvValue 'REDIS_QUEUE_HOST') -eq '') { Set-EnvValue 'REDIS_QUEUE_HOST' 'redis_queue' }
    # A part that the budget cannot hold is not started: docker-compose.yml reads
    # CGA_SCALE_<PART> as the number of containers of that part. The key is written only when
    # a part is off, or when an earlier run wrote it.
    if (-not $open) {
        foreach ($sp in @(@('horizon', 'CGA_SCALE_HORIZON'), @('scheduler', 'CGA_SCALE_SCHEDULER'))) {
            $sv = if ($memOff -contains $sp[0]) { '0' } else { '1' }
            $scur = Get-EnvValue $sp[1]
            if (($sv -eq '0' -or $scur -ne '') -and $scur -ne $sv) { Set-EnvValue $sp[1] $sv }
        }
    }
    Set-EnvValue 'DERIVED_KEYS' ($ledger -join ',')
    if ($wrote.Count -gt 0) {
        Say ("      " + (Txt 'S0_1_win_mem_sized' 'Memory sized from this computer ({HOST} MB, {CORES} processor cores). Budget {BUDGET} MB ({PCT} percent). Profile {PROFILE}. Database limit {PG}.' @{ HOST = $totalMb; CORES = $cores; BUDGET = $budgetMb; PCT = $budgetPct; PROFILE = $profile; PG = $derived.POSTGRES_MEM_LIMIT }))
    }
    Set-EnvValue 'CGA_MEM_PROFILE' $profile
    # The facts of the profile. An operator pin keeps its own keys as they are.
    if (-not $pinned) {
        Set-EnvValue 'CGA_MEM_PROFILE_AUTO' $profile
        Set-EnvValue 'CGA_MEM_PROFILE_PROVISIONAL' $(if ($provisional) { '1' } else { '0' })
    }
}

# -Rederive (operator order 2026-08-30): after a host resize — the cloud
# burst box throttling up or down — re-measure, overwrite every value still
# in the DERIVED_KEYS ledger, report, and stop. Nothing boots here.
if ($Rederive) {
    Say (Txt 'S0_1_rederive_start' 'Measuring this computer again. A value you set by hand stays as it is (a value you removed from the list DERIVED_KEYS in .env).')
    Configure-HostMemory
    Say (Txt 'S0_1_rederive_done' 'Done. The new values take effect when the parts of the app start again:')
    Say ('  ' + (Txt 'S0_1_rederive_caps' 'every part with a memory limit gets its new limit'))
    Say ('  ' + (Txt 'S0_1_rederive_pg' 'the database gets its new memory limit and its new settings'))
    Say ('  ' + (Txt 'S0_1_rederive_redis' 'the cache and the job queue get their new limits'))
    Say ('  ' + (Txt 'S0_1_rederive_up' 'docker compose up -d   (run it when the box is not busy. It starts the changed parts again.)'))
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
    $needScheduler = 64 + ($bg + 6) * 64
    # The web app counts with its start need: php-fpm sizes its pool from its limit, so a limit
    # under the full need gives fewer workers and not a kill (the same rule as light_lib.sh).
    return 1024 + $needHorizon + (Get-AppFloorMb 4) + 96 + 256 + 480 + 160 + $needScheduler + 128 + 32
}
function Get-InstallKind {
    if ($Light) { return 'light' }
    if ($Full) { return 'full' }
    if ((Get-EnvValue 'CGA_INSTALL_PROFILE') -eq 'light') { return 'light' }
    if (-not $firstRun) { return 'full' }
    if ($env:CGA_INSTALL_MODE -in @('light', 'full')) { return $env:CGA_INSTALL_MODE }
    $hostMb = 0
    try { $hostMb = [int]([math]::Floor([long](& { $ErrorActionPreference = 'Continue'; & docker info --format '{{.MemTotal}}' 2>$null }) / 1MB)) } catch { }
    if ($hostMb -le 0) { return 'full' }
    $pct = 80
    $p = Get-EnvValue 'HOST_BUDGET_PCT'
    if ($p -match '^\d+$') { $pct = [int]$p }
    $sups = (Select-String -Path 'config/horizon.php' -Pattern "^        'supervisor-[a-z0-9-]+' => \[" -ErrorAction SilentlyContinue | Measure-Object).Count
    if ($sups -lt 1) { $sups = 6 }
    $bg = [int](Get-SchedulePeak 'routes/console.php')
    if ($bg -lt 1) { $bg = 6 }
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

# Get-DockerFreeMb: the memory that is free in Docker at this moment, in MB. It is MemAvailable of
# the Linux that runs the containers, read inside the build container. 0: it could not be read.
function Get-DockerFreeMb {
    $mb = 0
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $lines = & docker compose run --rm --no-deps -T vite cat /proc/meminfo 2>$null
        foreach ($l in @($lines)) { if ("$l" -match '^MemAvailable:\s+(\d+)\s*kB') { $mb = [int][math]::Floor([long]$Matches[1] / 1024) } }
    } catch { $mb = 0 } finally { $ErrorActionPreference = $prev }
    return $mb
}

# Build-Interface (mirrors build_interface of get-started.sh): the interface is a built bundle by
# default (WoS 2026-09-02), and nginx serves it from /build. The dev profile skips the build.
# CGA_INTERFACE_PREBUILT=1 with a built interface in public/build skips it too (a computer with
# little memory gets the interface from another computer). The memory comes from Docker, not from
# Configure-HostMemory: the names inside that function do not exist outside it (W-1026).
function Build-Interface {
    $profiles = Get-EnvValue 'COMPOSE_PROFILES'
    if ((",$profiles,") -like '*,dev,*') {
        Say ('  ' + (Txt 'S0_1_dev_profile' 'Developer profile: the Vite dev server serves the interface (no build).'))
        return
    }
    if ($env:CGA_INTERFACE_PREBUILT -eq '1' -and (Test-Path 'public/build/manifest.json')) {
        Say ('  ' + (Txt 'S0_1_build_prebuilt' 'The interface on this box is already built. No build runs.'))
        return
    }
    $hostMb = 0
    try { $hostMb = [int][math]::Floor([long](& { $ErrorActionPreference = 'Continue'; & docker info --format '{{.MemTotal}}' 2>$null }) / 1MB) } catch { }
    if ($hostMb -le 0) { $hostMb = 4096 }
    # The cap is 75% of the memory that is free in Docker at this moment, between 1536 MB and 6144 MB,
    # and the V8 heap limit is 75% of the cap: the rule of get-started.sh (the build peaked at 2.3 GB
    # there, 2026-12-16). Measured 2026-12-23 on a first Windows install: with a cap of a quarter of
    # Docker's memory (1954 MB, heap 1368 MB) the build ended with "JavaScript heap out of memory".
    # When the build fails, the workers stop, the cap is measured again, the build runs once more,
    # and the workers start.
    # The old interface stays until the new one is complete (docker/vite/build-swap.sh: the
    # build writes into public/build-next, and only a build that ended with success takes the
    # place of public/build). A failed build changes nothing in public/build.
    $buildMb = 0; $heapMb = 0; $rc = 1
    foreach ($try in 1, 2) {
        $freeMb = Get-DockerFreeMb
        if ($freeMb -le 0) { $freeMb = [int][math]::Floor($hostMb / 2) }
        $buildMb = [int][math]::Max(1536, [math]::Min(6144, [math]::Floor($freeMb * 0.75)))
        $heapMb = [int][math]::Floor($buildMb * 0.75)
        Say ('  ' + (Txt 'S0_1_build' 'Building the interface (memory cap {CAP}m, node heap {HEAP}m)...' @{ CAP = $buildMb; HEAP = $heapMb }))
        $env:MEM_VITE = "${buildMb}m"
        Invoke-Docker compose run --rm --no-deps -e "NODE_OPTIONS=--max-old-space-size=$heapMb" vite sh docker/vite/build-swap.sh
        $rc = $LASTEXITCODE
        if ($try -eq 2) { Invoke-Docker compose start horizon scheduler etl }
        if ($rc -eq 0) { break }
        if ($try -eq 1) {
            Say ('  ' + (Txt 'S0_1_build_retry' 'The interface build did not finish. The workers stop for one more try with more memory.'))
            Invoke-Docker compose stop horizon scheduler etl
        }
    }
    if ($rc -ne 0) {
        if (Test-Path 'public/build/manifest.json') { Say ('  ' + (Txt 'S0_1_build_kept' 'The interface that was in use stays in place. The pages keep working with it.')) }
        throw (Txt 'S0_1_win_build_failed' 'The interface build failed under a {CAP}m cap. Run:  MEM_VITE={CAP}m docker compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size={HEAP} vite sh docker/vite/build-swap.sh' @{ CAP = $buildMb; HEAP = $heapMb })
    }
    Remove-Item -Force -ErrorAction SilentlyContinue public/hot
    Say ('  ' + (Txt 'S0_1_build_swapped' 'The new interface is in place. The pages kept the old interface until the build was complete.'))
}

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

# A box with no built interface answers every page with an error ("Vite manifest not found"). The
# first install, and a run that goes on after a stop, build it here. An update builds it below.
if (-not $updated -and -not (Test-Path 'public/build/manifest.json')) { Build-Interface }

# FRESH INSTALL: load the database schema (fresh-install walk, 2026-08-02 —
# a brand-new clone booted with an EMPTY database and /setup 500'd; the
# update branch below migrates, but a first install never did). The app
# container composer-installs on first boot (minutes); wait for its DONE
# stamp (vendor/.installed-hash — the deploy.ps1 pattern) before migrating.
#
# A first run that stopped before this point, and a settings file that was written before the first
# run (install-windows.ps1 with another prefix or port), leave a database with no schema and a run
# that is not the first. So the schema is loaded whenever the database has no migrations table, as
# in get-started.sh. Measured 2026-12-24: without this the run read a list of changes that does not
# exist six times, more than one minute each on a busy laptop.
function Test-SchemaMissing {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $out = @(& docker compose exec -T postgres psql -U (Get-EnvValue 'DB_USERNAME') -d (Get-EnvValue 'DB_DATABASE') -tAc "select to_regclass('public.migrations') is null" 2>$null)
        return ($LASTEXITCODE -eq 0 -and "$($out | Select-Object -Last 1)".Trim() -eq 't')
    } catch { return $false } finally { $ErrorActionPreference = $prev }
}
if (-not $justDownloaded -and -not $firstRun) { $firstRun = Test-SchemaMissing }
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

# -- Database changes: wait, read, apply, verify (mirrors get-started.sh) -----------------------
# Wait-AppReady: wait until the web app container answers a command and its PHP libraries are
# installed. Bounded by CGA_APP_WAIT_SECONDS (default 1200, the 20 minutes the schema load waits).
function Get-WholeEnv([string]$key, [int]$default) {
    $n = 0
    if ([int]::TryParse(("" + [Environment]::GetEnvironmentVariable($key)).Trim(), [ref]$n) -and $n -ge 0) { return $n }
    return $default
}
function Wait-AppReady {
    $limit = Get-WholeEnv 'CGA_APP_WAIT_SECONDS' 1200
    $step = Get-WholeEnv 'CGA_APP_WAIT_STEP_SECONDS' 5
    $waited = 0; $told = $false
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        while ($true) {
            & docker compose exec -T app test -f vendor/autoload.php 2>$null | Out-Null
            if ($LASTEXITCODE -eq 0) { return $true }
            if ($waited -ge $limit) { return $false }
            if (-not $told) { $told = $true; Say ('  ' + (Txt 'S0_1_db_wait_app' 'Waiting for the web app to start (at most {SECONDS} seconds)...' @{ SECONDS = $limit })) }
            Start-Sleep -Seconds $step; $waited += [Math]::Max(1, $step)
        }
    } finally { $ErrorActionPreference = $prev }
}
# Get-PendingDbChanges: the number of database changes that are not applied, or 'unknown'. A
# failed status call is UNKNOWN, never "none" (Voyager 2026-12-16: 11 changes were skipped).
function Get-PendingDbChanges {
    $tries = [Math]::Max(1, (Get-WholeEnv 'CGA_DB_STATUS_TRIES' 6))
    $step = Get-WholeEnv 'CGA_APP_WAIT_STEP_SECONDS' 5
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        for ($n = 0; $n -lt $tries; $n++) {
            $out = @(& docker compose exec -T app php artisan migrate:status 2>$null)
            if ($LASTEXITCODE -eq 0 -and @($out | Where-Object { $_ -cmatch '(Ran|Pending)\s*$' }).Count -gt 0) {
                # The state is the last word of a line. The name of a change can hold the word "pending".
                return "$(@($out | Where-Object { $_ -cmatch 'Pending\s*$' }).Count)"
            }
            if ($n -lt $tries - 1) { Start-Sleep -Seconds $step }
        }
    } finally { $ErrorActionPreference = $prev }
    return 'unknown'
}
function Confirm-DbChanges {
    $p = Get-PendingDbChanges
    if ($p -eq '0') { Say ('  ' + (Txt 'S0_1_db_all_applied' 'Every database change is applied.')); return }
    if ($p -eq 'unknown') { Say ('  ' + (Txt 'S0_1_db_status_unknown' 'The list of database changes could not be read. Check it by hand:  docker compose exec app php artisan migrate:status')); return }
    Say ('  ' + (Txt 'S0_1_db_still_pending' '{COUNT} database changes are still not applied. Run:  docker compose exec app php artisan migrate --force   and read what it says.' @{ COUNT = $p }))
}
# A copy of the code that was updated outside this script (git pull) can hold database changes
# too. A status that cannot be read is unknown, and then the apply runs too (it changes nothing
# when no change is pending).
if (-not ($justDownloaded -or $firstRun) -and -not $updated) {
    if (-not (Wait-AppReady)) { Say ('  ' + (Txt 'S0_1_db_app_not_ready' 'The web app did not start in time. The database changes are tried now. Look at:  docker compose logs app --tail 50')) }
    $pending = Get-PendingDbChanges
    if ($pending -ne '0') {
        if ($pending -eq 'unknown') { Say (Txt 'S0_1_db_apply_unknown' 'The list of database changes could not be read. Applying database changes now (this changes nothing when none is waiting)...') }
        else { Say (Txt 'S0_1_db_apply' 'Applying {COUNT} new database changes...' @{ COUNT = $pending }) }
        Invoke-Docker compose exec -T app php artisan migrate --force
        Confirm-DbChanges
        Invoke-Docker compose restart horizon scheduler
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
    Confirm-DbChanges
    Build-Interface
    Invoke-Docker compose restart app horizon scheduler
    Say (Txt 'S0_1_update_applied' 'Update applied.')
}

# -- NO PART IN A RESTART LOOP (mirrors get-started.sh, read the comment there) ---------------
# Get-LoopSnapshot: one line for each container of this box: name, restart count, the "stopped
# for memory" flag, the "starting again" flag, the last exit code and the memory limit.
function Get-LoopSnapshot {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $ids = @(& docker compose ps -a -q 2>$null | Where-Object { "$_".Trim() -ne '' })
        if ($ids.Count -eq 0) { return @() }
        return @(& docker inspect --format '{{.Name}} {{.RestartCount}} {{.State.OOMKilled}} {{.State.Restarting}} {{.State.ExitCode}} {{.HostConfig.Memory}}' @ids 2>$null | Where-Object { "$_".Trim() -ne '' })
    } catch { return @() } finally { $ErrorActionPreference = $prev }
}
# Test-RestartLoops BEFORE START: reads the containers again after the watch time
# (CGA_LOOP_WATCH_SECONDS, default 90: Docker waits at most 60 seconds between two starts of a
# part that keeps stopping) and names each part that started again, with the reason. Returns
# $true when a part is in a loop.
function Test-RestartLoops($before, [datetime]$t0) {
    if (@($before).Count -eq 0) { return $false }
    $watch = Get-WholeEnv 'CGA_LOOP_WATCH_SECONDS' 90
    $gone = [int]((Get-Date) - $t0).TotalSeconds
    if ($gone -lt $watch) {
        Say (Txt 'S0_1_loop_watch' 'Checking that every part stays up ({SECONDS} seconds)...' @{ SECONDS = ($watch - $gone) })
        Start-Sleep -Seconds ($watch - $gone)
    }
    $was = @{}
    foreach ($l in $before) { $f = "$l".Trim().TrimStart('/') -split '\s+'; if ($f.Count -ge 2) { $was[$f[0]] = $f[1] } }
    $bad = $false
    foreach ($l in (Get-LoopSnapshot)) {
        $f = "$l".Trim().TrimStart('/') -split '\s+'
        if ($f.Count -lt 6) { continue }
        $count = 0; if (-not [int]::TryParse($f[1], [ref]$count)) { continue }
        $old = $count; if ($was.ContainsKey($f[0])) { [void][int]::TryParse($was[$f[0]], [ref]$old) }
        $mem = [long]0; [void][long]::TryParse($f[5], [ref]$mem); $lim = [int][math]::Floor($mem / 1MB)
        if ($count -gt $old -or $f[3] -eq 'true') {
            $bad = $true
            if ($f[2] -eq 'true' -or $f[4] -eq '137') {
                Say ('  ' + (Txt 'S0_1_loop_memory' 'The part {NAME} stops and starts again without end ({COUNT} starts, {NEW} in this check). It was stopped for memory: its limit is {LIMIT} MB and it needs more. See the plan:  ./get-started.sh --show-memory   Measure again:  ./get-started.sh --rederive' @{ NAME = $f[0]; COUNT = $count; NEW = ($count - $old); LIMIT = $lim }))
            } else {
                Say ('  ' + (Txt 'S0_1_loop_other' 'The part {NAME} stops and starts again without end ({COUNT} starts, {NEW} in this check). Its last exit code is {CODE}. It was not stopped for memory. Read why:  docker logs --tail 50 {NAME}' @{ NAME = $f[0]; COUNT = $count; NEW = ($count - $old); CODE = $f[4] }))
            }
        } elseif ($f[2] -eq 'true') {
            Say ('  ' + (Txt 'S0_1_loop_oom_inside' 'A program inside the part {NAME} was stopped for memory (limit {LIMIT} MB). The part itself kept running. See the plan:  ./get-started.sh --show-memory' @{ NAME = $f[0]; LIMIT = $lim }))
        }
    }
    if (-not $bad) { Say (Txt 'S0_1_loop_none' 'No part is in a restart loop.') }
    return $bad
}
# Test-Clock: one read-only line about the clock (mirrors check_clock of get-started.sh, read the
# comment there). A clock whose runs stack never starts again, so the restart check does not see
# it. The normal count: the small init, the clock, the tick, three for each entry with a process
# of its own and one for each other entry of routes/console.php. Returns $true when it is healthy.
function Test-Clock {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $id = @(& docker compose ps -q scheduler 2>$null | Where-Object { "$_".Trim() -ne '' }) | Select-Object -First 1
        if (-not $id) { return $true }
        $list = @(& docker top "$id".Trim() 2>$null | Select-Object -Skip 1 | Where-Object { "$_".Trim() -ne '' })
        $n = $list.Count
        if ($n -lt 1) { return $true }
        $runs = @($list | Where-Object { $_ -notmatch 'sh -c' -and $_ -match 'artisan (schedule:run|clock:tick)' }).Count
        $max = 83
        if (Test-Path -LiteralPath 'routes/console.php' -PathType Leaf) {
            $code = @(Get-Content -LiteralPath 'routes/console.php')
            $all = @($code | Where-Object { $_ -match '^Schedule::' }).Count
            $own = @($code | Where-Object { $_ -notmatch '^\s*(//|/\*|\*)' -and $_.Contains('->ownProcess()') }).Count
            if ($all -gt 0) { $max = 3 + 3 * $own + ($all - $own) }
        }
        if ($n -gt $max -or $runs -gt 1) {
            Say (Txt 'S0_1_clock_stacked' 'The clock runs {N} programs. Its normal count is at most {MAX}. {RUNS} runs of the schedule are alive at one time: earlier runs did not end. Start the clock again:  docker compose up -d --force-recreate scheduler' @{ N = $n; MAX = $max; RUNS = $runs })
            return $false
        }
        Say (Txt 'S0_1_clock_ok' 'The clock runs {N} programs. Its normal count is at most {MAX}.' @{ N = $n; MAX = $max })
        return $true
    } catch { return $true } finally { $ErrorActionPreference = $prev }
}
# Test-Limits: read-only lines about the memory limits (mirrors check_limits of get-started.sh).
function Test-Limits {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        $caps = ("" + (& docker info --format '{{.MemoryLimit}} {{.SwapLimit}}' 2>$null)).Trim() -split '\s+'
        if ($caps.Count -ge 1 -and $caps[0] -eq 'false') {
            Say (Txt 'S0_1_limits_no_memory' 'This box does not hold the parts to their memory limits: the memory control of the kernel is off. A part that grows can take all the memory of the box. To switch it on, run ./get-started.sh on the box and read the lines about the memory control. It works after a restart of the box.')
            return $false
        }
        if ($caps.Count -ge 2 -and $caps[1] -eq 'false') {
            Say (Txt 'S0_1_limits_no_swap' 'This box does not bound the swap of the parts: the kernel does not count swap for each part. A part at its memory limit can fill the swap of the box. Check:  docker info | grep -i swap')
            return $false
        }
        if ((Get-EnvValue 'CGA_MEMSWAP')) { return $true }
        $ids = @(& docker compose ps -q 2>$null | Where-Object { "$_".Trim() -ne '' })
        if ($ids.Count -eq 0) { return $true }
        $loose = ''
        foreach ($l in @(& docker inspect --format '{{.Name}} {{.HostConfig.Memory}} {{.HostConfig.MemorySwap}}' @ids 2>$null)) {
            $f = "$l".Trim().TrimStart('/') -split '\s+'
            if ($f.Count -lt 3) { continue }
            $m = [long]0; if (-not [long]::TryParse($f[1], [ref]$m) -or $m -le 0) { continue }
            if ($f[2] -ne $f[1]) { $loose += ' ' + $f[0] }
        }
        if ($loose -ne '') {
            Say (Txt 'S0_1_limits_loose' 'These parts have a memory limit and no swap bound:{NAMES}. Make them again so the bound applies:  docker compose up -d --force-recreate' @{ NAMES = $loose })
            return $false
        }
        return $true
    } catch { return $true } finally { $ErrorActionPreference = $prev }
}
$loopT0 = Get-Date
$loopBefore = Get-LoopSnapshot

# Wait for the web page to answer, then open the browser. $url and $lanUrls were set in step 3.
Say (Txt 'S0_1_waiting' 'Waiting for {URL} to come up (this is the long part on a first run)...' @{ URL = $url })
$deadline = (Get-Date).AddMinutes(40)
$up = $false
while ((Get-Date) -lt $deadline) {
    try {
        # The first page of a slow or busy PC takes long (45 seconds, measured 2026-12-24). A short
        # limit cuts every try, and the wait then runs to its end.
        $resp = Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 90
        if ($resp.StatusCode -eq 200) { $up = $true; break }
    } catch { }
    Start-Sleep -Seconds 10
    Write-Host '.' -NoNewline
}
Write-Host ''
$loopBad = Test-RestartLoops $loopBefore $loopT0
[void](Test-Clock)
[void](Test-Limits)

if ($up) {
    Say (Txt 'S0_1_ready' 'Ready! Open {URL}' @{ URL = $url })
    foreach ($u in $lanUrls) { Say (Txt 'S0_1_lan' 'From another device on this network: {LAN_URL}' @{ LAN_URL = $u }) }
    if ($env:CGA_NO_BROWSER -ne '1') { Start-Process $url }   # CGA_NO_BROWSER=1: a run nobody watches opens no window
    Say (Txt 'S0_1_wizard' 'The setup wizard in your browser takes it from here.')
    Say (Txt 'S0_1_docker_guide_app' 'How Docker runs this box, in the app: {BOX_URL}/learn?guide=docker' @{ BOX_URL = $boxUrl })
} else {
    Say (Txt 'S0_1_slow' 'It''s still building - that can be normal on a slower connection. Leave it running')
    Say (Txt 'S0_1_slow_open' 'and open {URL} in your browser in a little while.' @{ URL = $url })
    foreach ($u in $lanUrls) { Say (Txt 'S0_1_lan' 'From another device on this network: {LAN_URL}' @{ LAN_URL = $u }) }
    Say (Txt 'S0_1_logs' '(To watch progress: docker compose logs -f --tail 20)')
}
if ($loopBad) {
    Say (Txt 'S0_1_loop_summary' 'One or more parts do not stay up. The lines above name each part and the reason.')
    exit 3
}
