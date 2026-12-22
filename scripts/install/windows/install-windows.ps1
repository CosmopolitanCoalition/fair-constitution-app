param(
    # The folder the app is installed in. It must be absent or empty, or hold an install that
    # this script started (then the run goes on).
    [string]$Folder = '',
    # Where the code comes from: a folder that holds the code (it is copied with git), or the
    # address of a git repository. Default: the public repository.
    [string]$Source = '',
    [string]$Branch = 'main',
    # The name before each container name and the web port. Give other values when this PC
    # already runs a Statecraft (the default names and port 8080 are then in use).
    [string]$Prefix = 'fc',
    [int]$Port = 8080,
    # Only check what this PC needs. Nothing is installed, downloaded or started.
    [switch]$CheckOnly,
    # Install Docker Desktop and Git with winget when they are missing. Without this switch the
    # script names the command and stops.
    [switch]$InstallMissing,
    # A folder that holds a built interface (the public/build of another copy of the same code). For a
    # PC with little memory: step 9 then builds no interface.
    [string]$InterfaceFrom = '',
    # The file of the step times (default: install-steps.tsv beside the folder).
    [string]$StepsFile = ''
)

# Statecraft on Windows: from nothing to the first start screen (W-1026).
#
# One path, in steps. Each step prints one line with its number, what it does and its time, and
# writes one line to the steps file: step, name, result, seconds, note.
#
#   1 windows    Windows 10 (build 19041 or later) or Windows 11, 64 bit
#   2 memory     the memory and the free disk space of this PC (figures only; the installer of the
#                app sizes every part from them)
#   3 wsl        the Windows part that runs Linux programs (WSL 2). Docker Desktop needs it
#   4 docker     Docker Desktop is installed and its engine answers (it is started when it is off)
#   5 git        Git for Windows (the app updates itself with it)
#   6 folder     the install folder is absent, empty, or an install this script started
#   7 code       the code is put in the folder
#   8 settings   the settings file gets the container prefix and the ports when they are not the
#                default ones
#   9 start      get-started.ps1 measures the PC, starts every part and applies the database changes
#  10 screen     the first start screen answers on this PC
#
# Run it in Windows PowerShell (the one that comes with Windows) or PowerShell 7:
#   powershell -ExecutionPolicy Bypass -File .\install-windows.ps1
#   powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 -CheckOnly
#   powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 -Folder D:\statecraft-test -Prefix fct -Port 8180
#
# The script holds no password and no key. get-started.ps1 makes the database password and the
# app key of the box on the box. Exit codes: 0 done, 2 this PC lacks a part (the line names it and
# the command that installs it), 3 the folder is not clean, 4 the code could not be put in the
# folder, 5 the app did not start, 6 the first start screen did not answer in time.
#
# Settings for the tests (environment): CGA_WIN_FACTS (a JSON file with the facts of step 1 and 2),
# CGA_WIN_SCREEN_SECONDS (the wait of step 10, default 2400), CGA_WIN_SCREEN_STEP (seconds between
# two tries, default 10), CGA_WIN_SCREEN_URL (the address step 10 asks).

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$Repo = 'https://github.com/CosmopolitanCoalition/fair-constitution-app.git'
$Total = 10
$script:Rows = @()
$script:T0 = Get-Date

if ($Folder -eq '') { $Folder = Join-Path $HOME 'statecraft' }
if ($Source -eq '') { $Source = $Repo }
if ($Prefix -notmatch '^[a-z][a-z0-9]{0,15}$') { Write-Host 'The prefix is 1 to 16 small letters and digits, and starts with a letter.'; exit 2 }
if ($Port -lt 1024 -or $Port -gt 65535) { Write-Host 'The port is a number from 1024 to 65535.'; exit 2 }
if ($Branch -notmatch '^[A-Za-z0-9._/-]{1,100}$') { Write-Host 'The branch name is not plain.'; exit 2 }
$Folder = [System.IO.Path]::GetFullPath($Folder)
if ($InterfaceFrom -ne '') {
    $InterfaceFrom = [System.IO.Path]::GetFullPath($InterfaceFrom)
    if (-not (Test-Path -LiteralPath (Join-Path $InterfaceFrom 'manifest.json'))) { Write-Host "No built interface in $InterfaceFrom (no manifest.json)."; exit 2 }
}
if ($StepsFile -eq '') { $StepsFile = Join-Path (Split-Path -Parent $Folder) ((Split-Path -Leaf $Folder) + '-install-steps.tsv') }
$StepsFile = [System.IO.Path]::GetFullPath($StepsFile)

function Say([string]$m) { Write-Host $m }
function Write-Steps {
    $lines = @("step`tname`tresult`tseconds`tnote")
    foreach ($r in $script:Rows) { $lines += ("{0}`t{1}`t{2}`t{3}`t{4}" -f $r.Step, $r.Name, $r.Result, $r.Seconds, $r.Note) }
    $dir = Split-Path -Parent $StepsFile
    if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    [System.IO.File]::WriteAllLines($StepsFile, $lines)
}
# Step N NAME TEXT { work }: the work returns a note (text). Stop-Run ends the run from inside.
function Step([int]$n, [string]$name, [string]$text, [scriptblock]$work) {
    Say ("[{0}/{1}] {2}" -f $n, $Total, $text)
    $t = Get-Date
    $note = ''
    try { $note = [string](& $work) }
    catch {
        $sec = [int]((Get-Date) - $t).TotalSeconds
        $code = 5; $msg = $_.Exception.Message
        if ($msg -match '^STOP (\d+) (.*)$') { $code = [int]$Matches[1]; $msg = $Matches[2] }
        $script:Rows += [pscustomobject]@{ Step = $n; Name = $name; Result = 'stopped'; Seconds = $sec; Note = ($msg -replace '\s+', ' ') }
        Write-Steps
        Say ("      STOPPED: {0}" -f $msg)
        Say ("      The step times are in {0}" -f $StepsFile)
        exit $code
    }
    $sec = [int]((Get-Date) - $t).TotalSeconds
    $script:Rows += [pscustomobject]@{ Step = $n; Name = $name; Result = 'ok'; Seconds = $sec; Note = ($note -replace '\s+', ' ').Trim() }
    Write-Steps
    Say ("      done in {0} s. {1}" -f $sec, $note)
}
function Stop-Run([int]$code, [string]$msg) { throw "STOP $code $msg" }
function Have([string]$program) { return [bool](Get-Command $program -ErrorAction SilentlyContinue) }
# Run-Quiet PROGRAM ARGS...: runs it, returns the exit code, never throws on error text.
function Run-Quiet {
    $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try { $program = $args[0]; $rest = @($args | Select-Object -Skip 1); & $program @rest 2>&1 | Out-Null; return $LASTEXITCODE }
    catch { return 1 } finally { $ErrorActionPreference = $prev }
}
function Get-Facts {
    if ($env:CGA_WIN_FACTS -and (Test-Path -LiteralPath $env:CGA_WIN_FACTS)) {
        return (Get-Content -Raw -LiteralPath $env:CGA_WIN_FACTS | ConvertFrom-Json)
    }
    $os = Get-CimInstance Win32_OperatingSystem
    $root = [System.IO.Path]::GetPathRoot($Folder)
    $free = 0
    try { $free = [long](New-Object System.IO.DriveInfo($root)).AvailableFreeSpace } catch { }
    return [pscustomobject]@{
        build = [int]$os.BuildNumber; caption = [string]$os.Caption; bits64 = [Environment]::Is64BitOperatingSystem
        memory_mb = [int]([long]$os.TotalVisibleMemorySize / 1024); free_gb = [int]($free / 1GB)
    }
}
function Test-PortFree([int]$p) {
    try { $l = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, $p); $l.Start(); $l.Stop(); return $true } catch { return $false }
}

$facts = Get-Facts
$resume = Test-Path -LiteralPath (Join-Path $Folder '.statecraft-install')

Step 1 'windows' 'Checking the Windows of this PC' {
    if (-not $facts.bits64) { Stop-Run 2 'This Windows is 32 bit. Docker Desktop needs a 64 bit Windows.' }
    if ([int]$facts.build -lt 19041) { Stop-Run 2 ("This Windows is build {0}. Docker Desktop needs Windows 10 build 19041 or later, or Windows 11. Update Windows first." -f $facts.build) }
    return ("{0}, build {1}" -f $facts.caption, $facts.build)
}
Step 2 'memory' 'Reading the memory and the free disk space' {
    if ([int]$facts.free_gb -lt 20) { Stop-Run 2 ("The disk of the install folder has {0} GB free. The app and its parts need 20 GB or more." -f $facts.free_gb) }
    return ("{0} MB memory, {1} GB free on the disk of the folder" -f $facts.memory_mb, $facts.free_gb)
}
Step 3 'wsl' 'Checking the Windows part that runs Linux programs (WSL 2)' {
    if (-not (Have 'wsl')) { Stop-Run 2 'WSL is not on this PC. Open PowerShell as administrator and run:  wsl --install   Restart the PC, then run this script again.' }
    if ((Run-Quiet wsl --status) -ne 0) { Stop-Run 2 'WSL is not switched on. Open PowerShell as administrator and run:  wsl --install   Restart the PC, then run this script again.' }
    return 'WSL answers'
}
Step 4 'docker' 'Checking Docker Desktop' {
    if (-not (Have 'docker')) {
        if (-not $InstallMissing) { Stop-Run 2 'Docker Desktop is not installed. Run:  winget install -e --id Docker.DockerDesktop   Or run this script again with -InstallMissing. After the install, sign out of Windows and sign in again.' }
        if (-not (Have 'winget')) { Stop-Run 2 'Docker Desktop is not installed and this PC has no winget. Download Docker Desktop from https://www.docker.com/products/docker-desktop/ and install it, then run this script again.' }
        if ((Run-Quiet winget install -e --id Docker.DockerDesktop --accept-package-agreements --accept-source-agreements) -ne 0) { Stop-Run 2 'Docker Desktop could not be installed with winget.' }
        Stop-Run 2 'Docker Desktop is installed. Sign out of Windows and sign in again (or restart the PC), then run this script again.'
    }
    if ($CheckOnly) { if ((Run-Quiet docker info) -eq 0) { return 'the engine answers' } else { return 'installed; the engine is off' } }
    if ((Run-Quiet docker info) -ne 0) {
        $exe = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
        if (Test-Path -LiteralPath $exe) { Start-Process -FilePath $exe | Out-Null }
        $wait = 300; if ($env:CGA_WIN_DOCKER_SECONDS -match '^\d+$') { $wait = [int]$env:CGA_WIN_DOCKER_SECONDS }
        $waited = 0
        while ((Run-Quiet docker info) -ne 0) {
            if ($waited -ge $wait) { Stop-Run 2 'Docker Desktop is installed but its engine does not answer. Open Docker Desktop, wait until it says "Engine running", then run this script again.' }
            Start-Sleep -Seconds ([Math]::Min(5, [Math]::Max(1, $wait))); $waited += 5
        }
        return ("the engine answers (started, {0} s)" -f $waited)
    }
    return 'the engine answers'
}
Step 5 'git' 'Checking Git for Windows' {
    if (-not (Have 'git')) {
        if (-not $InstallMissing) { Stop-Run 2 'Git is not installed. Run:  winget install -e --id Git.Git   Or run this script again with -InstallMissing. Then open a new PowerShell window.' }
        if (-not (Have 'winget')) { Stop-Run 2 'Git is not installed and this PC has no winget. Download Git from https://git-scm.com/download/win and install it, then run this script again.' }
        if ((Run-Quiet winget install -e --id Git.Git --accept-package-agreements --accept-source-agreements) -ne 0) { Stop-Run 2 'Git could not be installed with winget.' }
        Stop-Run 2 'Git is installed. Open a new PowerShell window and run this script again.'
    }
    return 'git answers'
}
Step 6 'folder' ("Checking the install folder {0}" -f $Folder) {
    if (Test-Path -LiteralPath $Folder) {
        $items = @(Get-ChildItem -LiteralPath $Folder -Force)
        if ($items.Count -gt 0 -and -not $resume) { Stop-Run 3 'The folder holds files and is not an install this script started. Give an empty folder with -Folder.' }
    }
    if (-not $resume -and -not $CheckOnly -and -not (Test-PortFree $Port)) { Stop-Run 3 ("The port {0} is in use on this PC (another Statecraft, or another program). Give a free port with -Port and another name with -Prefix." -f $Port) }
    if ($resume) { return 'an install this script started: the run goes on' }
    return 'clean'
}
if ($CheckOnly) {
    Say 'This PC has every part the install needs. Nothing was installed, downloaded or started.'
    exit 0
}
Step 7 'code' 'Putting the code in the folder' {
    if (Test-Path -LiteralPath (Join-Path $Folder 'docker-compose.yml')) { return 'the code is in the folder already' }
    if (-not (Test-Path -LiteralPath $Folder)) { New-Item -ItemType Directory -Force -Path $Folder | Out-Null }
    $from = $Source
    if (Test-Path -LiteralPath $Source) { $from = [System.IO.Path]::GetFullPath($Source) }
    if ((Run-Quiet git clone --depth 1 -b $Branch -- $from $Folder) -ne 0) { Stop-Run 4 'The code could not be put in the folder with git. Check the network of this PC (a proxy or a VPN can block the download), then run this script again.' }
    if (-not (Test-Path -LiteralPath (Join-Path $Folder 'get-started.ps1'))) { Stop-Run 4 'The folder holds no get-started.ps1 after the download.' }
    [System.IO.File]::WriteAllText((Join-Path $Folder '.statecraft-install'), ("started {0}`r`n" -f (Get-Date -Format s)))
    return ("from {0}, branch {1}" -f $from, $Branch)
}
Step 8 'settings' 'Writing the container prefix and the ports' {
    $envFile = Join-Path $Folder '.env'
    if ($Prefix -eq 'fc' -and $Port -eq 8080) { return 'the default names and ports: nothing to write' }
    if (-not (Test-Path -LiteralPath $envFile)) { Copy-Item -LiteralPath (Join-Path $Folder '.env.example') -Destination $envFile }
    # The other ports keep the same distance from the web port as the default set (8080, 5432, 5173).
    $off = $Port - 8080
    $set = [ordered]@{ CONTAINER_PREFIX = $Prefix; COMPOSE_PROJECT_NAME = $Prefix; NGINX_HOST_PORT = "$Port"
        POSTGRES_HOST_PORT = ("127.0.0.1:{0}" -f (5432 + $off)); VITE_HOST_PORT = "$(5173 + $off)" }
    $lines = New-Object System.Collections.Generic.List[string]
    foreach ($l in [System.IO.File]::ReadAllLines($envFile)) {
        $keep = $true
        foreach ($k in $set.Keys) { if ($l -match ("^\s*" + [regex]::Escape($k) + "\s*=")) { $keep = $false } }
        if ($keep) { $lines.Add($l) }
    }
    foreach ($k in $set.Keys) { $lines.Add(("{0}={1}" -f $k, $set[$k])) }
    [System.IO.File]::WriteAllLines($envFile, $lines)
    return ("prefix {0}, web port {1}" -f $Prefix, $Port)
}
Step 9 'start' 'Starting the app with get-started.ps1 (the first run downloads and builds every part)' {
    $built = ''
    if ($InterfaceFrom -ne '') {
        $to = Join-Path $Folder 'public\build'
        if (-not (Test-Path -LiteralPath (Join-Path $to 'manifest.json'))) {
            New-Item -ItemType Directory -Force -Path $to | Out-Null
            Copy-Item -Path (Join-Path $InterfaceFrom '*') -Destination $to -Recurse -Force
            # box_five.ps1 compares this date with the dates of the source files, which are from today.
            (Get-Item -LiteralPath (Join-Path $to 'manifest.json')).LastWriteTimeUtc = [DateTime]::UtcNow
        }
        $env:CGA_INTERFACE_PREBUILT = '1'
        $built = ', with the interface that was built before'
    }
    $shell = (Get-Process -Id $PID).Path
    Push-Location $Folder
    try {
        $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & $shell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Folder 'get-started.ps1') -NoPull | ForEach-Object { Write-Host ("      | {0}" -f $_) }
        $rc = $LASTEXITCODE
        $ErrorActionPreference = $prev
    } finally { Pop-Location }
    if ($rc -ne 0) { Stop-Run 5 ("get-started.ps1 ended with code {0}. Its lines are above." -f $rc) }
    return ('get-started.ps1 ended well' + $built)
}
Step 10 'screen' 'Waiting for the first start screen' {
    $url = "http://localhost:$Port/first-start"
    if ($env:CGA_WIN_SCREEN_URL) { $url = $env:CGA_WIN_SCREEN_URL }
    $limit = 2400; if ($env:CGA_WIN_SCREEN_SECONDS -match '^\d+$') { $limit = [int]$env:CGA_WIN_SCREEN_SECONDS }
    $step = 10; if ($env:CGA_WIN_SCREEN_STEP -match '^\d+$') { $step = [int]$env:CGA_WIN_SCREEN_STEP }
    $waited = 0
    while ($true) {
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 15
            if ([int]$r.StatusCode -eq 200) { return ("{0} answers" -f $url) }
        } catch { }
        if ($waited -ge $limit) { Stop-Run 6 ("{0} did not answer in {1} seconds. To see what the parts do:  docker compose logs --tail 40   in {2}" -f $url, $limit, $Folder) }
        Start-Sleep -Seconds $step; $waited += [Math]::Max(1, $step)
    }
}
$all = [int]((Get-Date) - $script:T0).TotalSeconds
Say ("Statecraft is installed in {0}. The first start screen is at http://localhost:{1}/first-start" -f $Folder, $Port)
Say ("The whole install took {0} s. The time of each step is in {1}" -f $all, $StepsFile)
exit 0
