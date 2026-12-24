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
    # Switch on WSL (Windows asks for the administrator) and install Docker Desktop and Git with
    # winget when they are missing. Without this switch the script names the command and stops.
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
# writes one line to the steps file: step, name, result, seconds, note, run, started. The steps file
# keeps the lines of every earlier run; "run" is the number of the run, and the last line of a run
# that ended well (step "all") is its whole time. The result of a step is ok, stopped, running, or
# cut off (the PC or the window was closed in that step). -CheckOnly writes no steps file.
#
# A run that stopped (a restart of the PC, no network, a full disk) goes on when the same command
# runs again, with or without -Prefix and -Port: the script reads them from the settings file of the
# folder. The code is first put in <folder>.download and moved when it is complete.
#
#   1 windows    Windows 10 (build 19041 or later) or Windows 11, 64 bit
#   2 memory     the memory and the free disk space of this PC (figures only; the installer of the
#                app sizes every part from them)
#   3 wsl        the Windows part that runs Linux programs (WSL 2). Docker Desktop needs it, and it
#                needs the virtualization of the processor switched on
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
# two tries, default 10), CGA_WIN_SCREEN_URL (the address step 10 asks), CGA_WIN_TEST (1: only the
# programs of the given PATH are used, Docker Desktop is not opened, and Windows is asked for no
# administrator).

$ErrorActionPreference = 'Stop'

# The words of this script: Txt KEY 'English' [@{ NAME = value }]. This script runs before the code is on
# the PC, so each call holds the English text. When the text files of the installers are there (this
# script is in a copy of the code, or step 7 is done), the line KEY of setup_text.<language>.env is
# printed. The language is CGA_SETUP_LANG, else the language of Windows.
$script:Words = $null
function Get-Words {
    $code = [string]$env:CGA_SETUP_LANG
    if ($code -eq '') {
        $c = Get-UICulture
        $code = $c.TwoLetterISOLanguageName
        if ($code -eq 'zh') { $code = if ($c.Name -match 'TW|HK|MO|Hant') { 'zh-Hant' } else { 'zh-Hans' } }
    }
    $found = @{}
    if ($code -notmatch '^[A-Za-z-]{2,12}$') { return $found }
    foreach ($dir in @((Join-Path $PSScriptRoot '..'), (Join-Path ([string]$Folder) 'scripts/install'))) {
        $file = Join-Path $dir "setup_text.$code.env"
        if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { continue }
        foreach ($line in [System.IO.File]::ReadAllLines((Resolve-Path -LiteralPath $file).ProviderPath)) {
            if ($line -match '^(S0_\w+)=(.+)$') { $found[$Matches[1]] = $Matches[2] }
        }
        $env:CGA_SETUP_LANG = $code
        break
    }
    return $found
}
function Txt([string]$key, [string]$fallback, [hashtable]$fill) {
    if ($null -eq $script:Words) { $script:Words = Get-Words }
    $text = if ($script:Words.ContainsKey($key)) { $script:Words[$key] } else { $fallback }
    if ($fill) { foreach ($k in $fill.Keys) { $text = $text.Replace('{' + $k + '}', [string]$fill[$k]) } }
    return $text
}
$ProgressPreference = 'SilentlyContinue'
$Repo = 'https://github.com/CosmopolitanCoalition/fair-constitution-app.git'
$Total = 10
$script:Rows = @()
$script:T0 = Get-Date

if ($Folder -eq '') { $Folder = Join-Path $HOME 'statecraft' }
if ($Source -eq '') { $Source = $Repo }
if ($Prefix -notmatch '^[a-z](?:[a-z0-9-]{0,14}[a-z0-9])?$') { Write-Host (Txt 'S0_1_windows_prefix_1_16_small' 'The prefix is 1 to 16 small letters, digits and hyphens. It starts with a letter and ends with a letter or a digit.'); exit 2 }
if ($Port -lt 1024 -or $Port -gt 65535) { Write-Host (Txt 'S0_1_windows_port_number_1024_65535' 'The port is a number from 1024 to 65535.'); exit 2 }
if ($Branch -notmatch '^[A-Za-z0-9._/-]{1,100}$') { Write-Host (Txt 'S0_1_windows_branch_name_not_plain' 'The branch name is not plain.'); exit 2 }
$Folder = [System.IO.Path]::GetFullPath($Folder).TrimEnd('\', '/')
$Coming = "$Folder.download"      # the code while it is downloaded and moved
$Mark = '.statecraft-install'     # the file that says: this script made this folder
if ($InterfaceFrom -ne '') {
    $InterfaceFrom = [System.IO.Path]::GetFullPath($InterfaceFrom)
    if (-not (Test-Path -LiteralPath (Join-Path $InterfaceFrom 'manifest.json'))) { Write-Host (Txt 'S0_1_windows_no_built_interface_no' 'No built interface in {FOLDER} (no manifest.json).' @{ FOLDER = $InterfaceFrom }); exit 2 }
}
if ($StepsFile -eq '') { $StepsFile = Join-Path (Split-Path -Parent $Folder) ((Split-Path -Leaf $Folder) + '-install-steps.tsv') }
$StepsFile = [System.IO.Path]::GetFullPath($StepsFile)

function Say([string]$m) { Write-Host $m }
# The lines of the earlier runs stay. A line of the older form (5 columns) belongs to run 1.
$script:Earlier = @(); $script:RunNo = 1
if (Test-Path -LiteralPath $StepsFile -PathType Leaf) {
    foreach ($l in @([System.IO.File]::ReadAllLines($StepsFile) | Select-Object -Skip 1)) {
        if ($l.Trim() -eq '') { continue }
        $f = @($l -split "`t")
        if ($f.Count -eq 5) { $l += "`t1`t"; $f += '1' }
        $script:Earlier += ($l -replace "^(\d+`t\w+`t)running`t", ('${1}cut off' + "`t"))
        $n = 0; if ($f.Count -gt 5 -and [int]::TryParse($f[5], [ref]$n) -and $n -ge $script:RunNo) { $script:RunNo = $n + 1 }
    }
}
function Write-Steps {
    if ($CheckOnly) { return }
    $lines = @("step`tname`tresult`tseconds`tnote`trun`tstarted") + $script:Earlier
    foreach ($r in $script:Rows) { $lines += ("{0}`t{1}`t{2}`t{3}`t{4}`t{5}`t{6}" -f $r.Step, $r.Name, $r.Result, $r.Seconds, $r.Note, $script:RunNo, $r.Started) }
    $dir = Split-Path -Parent $StepsFile
    if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    [System.IO.File]::WriteAllLines($StepsFile, $lines)
}
# Step N NAME TEXT { work }: the work returns a note (text). Stop-Run ends the run from inside.
function Step([int]$n, [string]$name, [string]$text, [scriptblock]$work) {
    Say ("[{0}/{1}] {2}" -f $n, $Total, $text)
    $t = Get-Date
    $note = ''
    # The line stands while the step works. A run that is cut off leaves it, and the next run calls it "cut off".
    $before = $script:Rows
    $script:Rows = $before + [pscustomobject]@{ Step = $n; Name = $name; Result = 'running'; Seconds = 0; Started = $t.ToString('s'); Note = '' }
    Write-Steps
    try { $note = [string](& $work) }
    catch {
        $sec = [int]((Get-Date) - $t).TotalSeconds
        $code = 5; $msg = $_.Exception.Message
        if ($msg -match '^STOP (\d+) (.*)$') { $code = [int]$Matches[1]; $msg = $Matches[2] }
        $script:Rows = $before + [pscustomobject]@{ Step = $n; Name = $name; Result = 'stopped'; Seconds = $sec; Started = $t.ToString('s'); Note = ($msg -replace '\s+', ' ') }
        Write-Steps
        Say ('      ' + (Txt 'S0_1_stopped' 'STOPPED: {REASON}' @{ REASON = $msg }))
        if (-not $CheckOnly) { Say ('      ' + (Txt 'S0_1_windows_step_times_are' 'The step times are in {FILE}' @{ FILE = $StepsFile })) }
        exit $code
    }
    $sec = [int]((Get-Date) - $t).TotalSeconds
    $script:Rows = $before + [pscustomobject]@{ Step = $n; Name = $name; Result = 'ok'; Seconds = $sec; Started = $t.ToString('s'); Note = ($note -replace '\s+', ' ').Trim() }
    Write-Steps
    Say ('      ' + (Txt 'S0_1_windows_done_s' 'done in {SECONDS} s.' @{ SECONDS = $sec }) + ' ' + $note)
}
function Stop-Run([int]$code, [string]$msg) { throw "STOP $code $msg" }
# Read-Path: a program that was installed a moment ago is found with no new window.
function Read-Path {
    if ($env:CGA_WIN_TEST -eq '1') { return }
    foreach ($scope in 'Machine', 'User') {
        foreach ($p in @(([string][Environment]::GetEnvironmentVariable('Path', $scope)) -split ';')) {
            if ($p.Trim() -ne '' -and (";$env:Path;" -notlike ('*;' + [System.Management.Automation.WildcardPattern]::Escape($p) + ';*'))) { $env:Path += ";$p" }
        }
    }
}
# The engine is asked with "docker version": "docker info" counts every image and took minutes on a busy PC.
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
    # Virtualization: a running hypervisor proves it. Without one, the processor says it.
    $virtual = $true
    try {
        if (-not (Get-CimInstance Win32_ComputerSystem).HypervisorPresent) {
            $virtual = [bool](@(Get-CimInstance Win32_Processor | Where-Object { $_.VirtualizationFirmwareEnabled }).Count)
        }
    } catch { }
    try { $free = [long](New-Object System.IO.DriveInfo($root)).AvailableFreeSpace } catch { }
    return [pscustomobject]@{
        build = [int]$os.BuildNumber; caption = [string]$os.Caption; bits64 = [Environment]::Is64BitOperatingSystem
        memory_mb = [int]([long]$os.TotalVisibleMemorySize / 1024); free_gb = [int]($free / 1GB); virtual = $virtual
    }
}
function Test-PortFree([int]$p) {
    # Docker listens on every address of the PC, and Windows then still allows a second listener on
    # 127.0.0.1: the list of the listeners is read first (2026-12-24).
    if (@([System.Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners() | Where-Object { $_.Port -eq $p }).Count) { return $false }
    try { $l = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, $p); $l.Start(); $l.Stop(); return $true } catch { return $false }
}
# Get-Distance: the database port and the interface port are 5432 and 5173 plus this number. With a low
# web port the distance to 8080 would give a port below zero, so the port itself is the number.
function Get-Distance { if ($Port -lt 4000) { return $Port }; return ($Port - 8080) }
# Write-Mark: the file that says "this script made this folder". It holds the names of the run, so a run
# that was cut off before the settings file was there goes on with them.
function Write-Mark([string]$dir) { [System.IO.File]::WriteAllText((Join-Path $dir $Mark), ("started {0}`r`nprefix={1}`r`nport={2}`r`n" -f (Get-Date -Format s), $Prefix, $Port)) }

# Get-Setting KEY: a value of the settings file of the folder, or nothing.
function Get-Setting([string]$key) {
    $file = Join-Path $Folder '.env'
    if (-not (Test-Path -LiteralPath $file)) { return '' }
    foreach ($l in [System.IO.File]::ReadAllLines($file)) { if ($l -match ('^\s*' + [regex]::Escape($key) + '\s*=\s*"?([^"#\s]*)')) { return $Matches[1] } }
    return ''
}

$facts = Get-Facts
$resume = Test-Path -LiteralPath (Join-Path $Folder $Mark)
$hasSettings = $resume -and (Test-Path -LiteralPath (Join-Path $Folder '.env'))
$keptPrefix = ''; $keptPort = ''
if ($hasSettings) {
    # The names and the web port of the first run stay, also when the command names none.
    $keptPrefix = Get-Setting 'CONTAINER_PREFIX'; if ($keptPrefix -eq '') { $keptPrefix = 'fc' }
    $keptPort = if ((Get-Setting 'NGINX_HOST_PORT') -match '(\d+)$') { $Matches[1] } else { '8080' }
} else {
    # Cut off before the settings file was written: the names stand in the mark file.
    foreach ($dir in $Folder, $Coming) {
        $file = Join-Path $dir $Mark
        if (-not (Test-Path -LiteralPath $file)) { continue }
        foreach ($l in [System.IO.File]::ReadAllLines($file)) {
            if ($l -match '^prefix=([a-z][a-z0-9-]{0,15})$') { $keptPrefix = $Matches[1] }
            if ($l -match '^port=(\d{4,5})$') { $keptPort = $Matches[1] }
        }
        break
    }
}
if ($keptPrefix -ne '' -and -not $PSBoundParameters.ContainsKey('Prefix')) { $Prefix = $keptPrefix }
if ($keptPort -ne '' -and -not $PSBoundParameters.ContainsKey('Port')) { $Port = [int]$keptPort }

Step 1 'windows' (Txt 'S0_1_windows_checking_windows_pc' 'Checking the Windows of this PC') {
    if (-not $facts.bits64) { Stop-Run 2 (Txt 'S0_1_windows_windows_32_bit_docker' 'This Windows is 32 bit. Docker Desktop needs a 64 bit Windows.') }
    if ([int]$facts.build -lt 19041) { Stop-Run 2 (Txt 'S0_1_windows_windows_build_docker_desktop' 'This Windows is build {BUILD}. Docker Desktop needs Windows 10 build 19041 or later, or Windows 11. Update Windows first.' @{ BUILD = $facts.build }) }
    return (Txt 'S0_1_windows_build' '{WINDOWS}, build {BUILD}' @{ WINDOWS = $facts.caption; BUILD = $facts.build })
}
Step 2 'memory' (Txt 'S0_1_windows_reading_memory_free_disk' 'Reading the memory and the free disk space') {
    if ([int]$facts.free_gb -lt 20) { Stop-Run 2 (Txt 'S0_1_windows_disk_install_folder_has' 'The disk of the install folder has {FREE_GB} GB free. The app and its parts need 20 GB or more.' @{ FREE_GB = $facts.free_gb }) }
    return (Txt 'S0_1_windows_mb_memory_gb_free' '{MEMORY_MB} MB memory, {FREE_GB} GB free on the disk of the folder' @{ MEMORY_MB = $facts.memory_mb; FREE_GB = $facts.free_gb })
}
Step 3 'wsl' (Txt 'S0_1_windows_checking_windows_part_runs' 'Checking the Windows part that runs Linux programs (WSL 2)') {
    if ($facts.virtual -eq $false) { Stop-Run 2 (Txt 'S0_1_windows_virtualization_off' 'The virtualization of the processor is switched off. Docker Desktop needs it. Restart the PC, open its firmware settings (BIOS or UEFI), switch on virtualization (Intel VT-x, AMD-V or SVM), then run this script again.') }
    if ($InstallMissing -and -not $CheckOnly -and (-not (Have 'wsl') -or (Run-Quiet wsl --status) -ne 0)) {
        Say ('      ' + (Txt 'S0_1_windows_wsl_switching_on' 'Switching on WSL. Windows asks for the permission of the administrator.'))
        $wsl = 1
        try {
            if ($env:CGA_WIN_TEST -eq '1') { $wsl = Run-Quiet wsl --install --no-distribution }
            else { $wsl = (Start-Process -FilePath 'wsl.exe' -ArgumentList '--install', '--no-distribution' -Verb RunAs -Wait -PassThru).ExitCode }
        } catch { $wsl = 1 }
        if ($wsl -eq 0) { Stop-Run 2 (Txt 'S0_1_windows_wsl_switched_on' 'WSL is switched on. Restart the PC, then run this script again.') }
    }
    if (-not (Have 'wsl')) { Stop-Run 2 (Txt 'S0_1_windows_wsl_not_pc_open' 'WSL is not on this PC. Open PowerShell as administrator and run:  wsl --install   Restart the PC, then run this script again.') }
    if ((Run-Quiet wsl --status) -ne 0) { Stop-Run 2 (Txt 'S0_1_windows_wsl_not_switched_open' 'WSL is not switched on. Open PowerShell as administrator and run:  wsl --install   Restart the PC, then run this script again.') }
    return (Txt 'S0_1_windows_wsl_answers' 'WSL answers')
}
Step 4 'docker' (Txt 'S0_1_windows_checking_docker_desktop' 'Checking Docker Desktop') {
    if (-not (Have 'docker')) { Read-Path }
    if (-not (Have 'docker')) {
        if (-not $InstallMissing) { Stop-Run 2 (Txt 'S0_1_windows_docker_desktop_not_installed' 'Docker Desktop is not installed. Run:  winget install -e --id Docker.DockerDesktop   Or run this script again with -InstallMissing. After the install, sign out of Windows and sign in again.') }
        if (-not (Have 'winget')) { Stop-Run 2 (Txt 'S0_1_windows_docker_desktop_not_installed_pc' 'Docker Desktop is not installed and this PC has no winget. Download Docker Desktop from https://www.docker.com/products/docker-desktop/ and install it, then run this script again.') }
        if ((Run-Quiet winget install -e --id Docker.DockerDesktop --accept-package-agreements --accept-source-agreements) -ne 0) { Stop-Run 2 (Txt 'S0_1_windows_docker_desktop_could_not' 'Docker Desktop could not be installed with winget.') }
        Stop-Run 2 (Txt 'S0_1_windows_docker_desktop_installed_sign' 'Docker Desktop is installed. Sign out of Windows and sign in again (or restart the PC), then run this script again.')
    }
    if ($CheckOnly) { if ((Run-Quiet docker version) -eq 0) { return (Txt 'S0_1_windows_engine_answers' 'the engine answers') } else { return (Txt 'S0_1_windows_installed_engine_off' 'installed; the engine is off') } }
    if ((Run-Quiet docker version) -ne 0) {
        # Docker Desktop is installed for all users or for one user.
        foreach ($exe in @("$env:ProgramFiles\Docker\Docker\Docker Desktop.exe", "$env:LOCALAPPDATA\Programs\DockerDesktop\Docker Desktop.exe")) {
            if ($env:CGA_WIN_TEST -ne '1' -and (Test-Path -LiteralPath $exe)) { Start-Process -FilePath $exe | Out-Null; break }
        }
        $wait = 300; if ($env:CGA_WIN_DOCKER_SECONDS -match '^\d+$') { $wait = [int]$env:CGA_WIN_DOCKER_SECONDS }
        $waited = 0
        while ((Run-Quiet docker version) -ne 0) {
            if ($waited -ge $wait) { Stop-Run 2 (Txt 'S0_1_windows_docker_desktop_installed_but' 'Docker Desktop is installed but its engine does not answer. Open Docker Desktop, wait until it says "Engine running", then run this script again.') }
            Start-Sleep -Seconds ([Math]::Min(5, [Math]::Max(1, $wait))); $waited += 5
        }
        return (Txt 'S0_1_windows_engine_answers_started_s' 'the engine answers (started, {SECONDS} s)' @{ SECONDS = $waited })
    }
    return (Txt 'S0_1_windows_engine_answers' 'the engine answers')
}
Step 5 'git' (Txt 'S0_1_windows_checking_git_windows' 'Checking Git for Windows') {
    if (-not (Have 'git')) { Read-Path }
    if (-not (Have 'git')) {
        if (-not $InstallMissing) { Stop-Run 2 (Txt 'S0_1_windows_git_not_installed_run' 'Git is not installed. Run:  winget install -e --id Git.Git   Or run this script again with -InstallMissing. Then open a new PowerShell window.') }
        if (-not (Have 'winget')) { Stop-Run 2 (Txt 'S0_1_windows_git_not_installed_pc' 'Git is not installed and this PC has no winget. Download Git from https://git-scm.com/download/win and install it, then run this script again.') }
        if ((Run-Quiet winget install -e --id Git.Git --accept-package-agreements --accept-source-agreements) -ne 0) { Stop-Run 2 (Txt 'S0_1_windows_git_could_not_be' 'Git could not be installed with winget.') }
        Read-Path
        if (Have 'git') { return (Txt 'S0_1_windows_git_answers' 'git answers') }
        Stop-Run 2 (Txt 'S0_1_windows_git_installed_open_new' 'Git is installed. Open a new PowerShell window and run this script again.')
    }
    return (Txt 'S0_1_windows_git_answers' 'git answers')
}
Step 6 'folder' (Txt 'S0_1_windows_checking_install_folder' 'Checking the install folder {FOLDER}' @{ FOLDER = $Folder }) {
    if (Test-Path -LiteralPath $Folder) {
        $items = @(Get-ChildItem -LiteralPath $Folder -Force)
        if ($items.Count -gt 0 -and -not $resume) { Stop-Run 3 (Txt 'S0_1_windows_folder_holds_files_not' 'The folder holds files and is not an install this script started. Give an empty folder with -Folder.') }
    }
    # An install that has its names keeps them: other names would start a second, empty database.
    if ($hasSettings -and $keptPrefix -ne $Prefix) { Stop-Run 3 (Txt 'S0_1_windows_other_prefix' 'The install in this folder has the prefix {OLD}. Run the script again with no -Prefix, or give an empty folder with -Folder.' @{ OLD = $keptPrefix }) }
    # A new install never takes the containers of another one, also when that one is stopped.
    if (-not $hasSettings -and -not $CheckOnly -and (Run-Quiet docker container inspect "${Prefix}_app") -eq 0) {
        Stop-Run 3 (Txt 'S0_1_windows_name_in_use' 'This PC has another Statecraft with the prefix {PREFIX}. Give another name with -Prefix and a free port with -Port.' @{ PREFIX = $Prefix })
    }
    # The web port and the database port (it moves by the same distance).
    if (-not $CheckOnly -and (-not $hasSettings -or $keptPort -ne "$Port")) {
        foreach ($p in $Port, (5432 + (Get-Distance))) {
            if (-not (Test-PortFree $p)) { Stop-Run 3 (Txt 'S0_1_windows_port_use_pc_another' 'The port {PORT} is in use on this PC (another Statecraft, or another program). Give a free port with -Port and another name with -Prefix.' @{ PORT = $p }) }
        }
    }
    if ($resume) { return (Txt 'S0_1_windows_install_script_started_run' 'an install this script started: the run goes on') }
    return 'clean'
}
if ($CheckOnly) {
    Say (Txt 'S0_1_windows_pc_has_every_part' 'This PC has every part the install needs. Nothing was installed, downloaded or started.')
    exit 0
}
Step 7 'code' (Txt 'S0_1_windows_putting_code_folder' 'Putting the code in the folder') {
    # The code comes in <folder>.download/code. "complete" is written there when git ended well, and the
    # folder .download goes away when every file is moved. So a run that was cut off at any
    # moment downloads again, or moves the rest.
    if ((Test-Path -LiteralPath (Join-Path $Folder 'docker-compose.yml')) -and -not (Test-Path -LiteralPath $Coming)) { return (Txt 'S0_1_windows_code_folder_already' 'the code is in the folder already') }
    $code = Join-Path $Coming 'code'; $complete = Join-Path $Coming 'complete'
    $from = $Source
    if (Test-Path -LiteralPath $Source) { $from = [System.IO.Path]::GetFullPath($Source) }
    if (-not (Test-Path -LiteralPath $complete)) {
        if (Test-Path -LiteralPath $Coming) {
            if (-not (Test-Path -LiteralPath (Join-Path $Coming $Mark))) { Stop-Run 3 (Txt 'S0_1_windows_download_folder_not_ours' 'The folder {FOLDER} holds files this script did not make. Move it away, then run this script again.' @{ FOLDER = $Coming }) }
            Remove-Item -LiteralPath $Coming -Recurse -Force
        }
        New-Item -ItemType Directory -Force -Path $Coming | Out-Null
        Write-Mark $Coming
        if ((Run-Quiet git clone --config core.longpaths=true --depth 1 -b $Branch -- $from $code) -ne 0) { Stop-Run 4 (Txt 'S0_1_windows_code_could_not_be' 'The code could not be put in the folder with git. Check the network of this PC (a proxy or a VPN can block the download), then run this script again.') }
        if (-not (Test-Path -LiteralPath (Join-Path $code 'get-started.ps1'))) { Stop-Run 4 (Txt 'S0_1_windows_folder_holds_no_get' 'The folder holds no get-started.ps1 after the download.') }
        [System.IO.File]::WriteAllText($complete, '')
    }
    New-Item -ItemType Directory -Force -Path $Folder | Out-Null
    Copy-Item -LiteralPath (Join-Path $Coming $Mark) -Destination (Join-Path $Folder $Mark) -Force
    foreach ($item in @(Get-ChildItem -LiteralPath $code -Force)) { Move-Item -LiteralPath $item.FullName -Destination $Folder -Force }
    Remove-Item -LiteralPath $Coming -Recurse -Force
    return (Txt 'S0_1_windows_branch' 'from {SOURCE}, branch {BRANCH}' @{ SOURCE = $from; BRANCH = $Branch })
}
Step 8 'settings' (Txt 'S0_1_windows_writing_container_prefix_ports' 'Writing the container prefix and the ports') {
    $envFile = Join-Path $Folder '.env'
    if (-not $hasSettings) { Write-Mark $Folder }
    if (-not $hasSettings -and $Prefix -eq 'fc' -and $Port -eq 8080) { return (Txt 'S0_1_windows_default_names_ports_nothing' 'the default names and ports: nothing to write') }
    if (-not $hasSettings -or $keptPort -ne "$Port") {
        # The other ports keep the same distance from the web port as the default set (8080, 5432, 5173).
        $off = Get-Distance
        $set = [ordered]@{ NGINX_HOST_PORT = "$Port"; POSTGRES_HOST_PORT = ("127.0.0.1:{0}" -f (5432 + $off)); VITE_HOST_PORT = "$(5173 + $off)" }
        # The project name is written one time only: another name on an install that has its database
        # would start a second, empty one.
        if (-not $hasSettings) { $set['CONTAINER_PREFIX'] = $Prefix; $set['COMPOSE_PROJECT_NAME'] = $Prefix }
        $lines = New-Object System.Collections.Generic.List[string]
        foreach ($l in [System.IO.File]::ReadAllLines($(if ($hasSettings) { $envFile } else { Join-Path $Folder '.env.example' }))) {
            $keep = $true
            foreach ($k in $set.Keys) { if ($l -match ("^\s*" + [regex]::Escape($k) + "\s*=")) { $keep = $false } }
            if ($keep) { $lines.Add($l) }
        }
        foreach ($k in $set.Keys) { $lines.Add(("{0}={1}" -f $k, $set[$k])) }
        # Written beside and moved: a cut-off leaves the old file whole. It holds the only database password.
        [System.IO.File]::WriteAllLines("$envFile.new", $lines)
        Move-Item -LiteralPath "$envFile.new" -Destination $envFile -Force
    }
    return (Txt 'S0_1_windows_prefix_web_port' 'prefix {PREFIX}, web port {PORT}' @{ PREFIX = $Prefix; PORT = $Port })
}
Step 9 'start' (Txt 'S0_1_windows_starting_app_get_started' 'Starting the app with get-started.ps1 (the first run downloads and builds every part)') {
    $built = $false
    if ($InterfaceFrom -ne '') {
        $to = Join-Path $Folder 'public\build'
        if (-not (Test-Path -LiteralPath (Join-Path $to 'manifest.json'))) {
            New-Item -ItemType Directory -Force -Path $to | Out-Null
            Copy-Item -Path (Join-Path $InterfaceFrom '*') -Destination $to -Recurse -Force
            # box_five.ps1 compares this date with the dates of the source files, which are from today.
            (Get-Item -LiteralPath (Join-Path $to 'manifest.json')).LastWriteTimeUtc = [DateTime]::UtcNow
        }
        $env:CGA_INTERFACE_PREBUILT = '1'
        $built = $true
    }
    $shell = (Get-Process -Id $PID).Path
    Push-Location $Folder
    try {
        $prev = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
        & $shell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Folder 'get-started.ps1') -NoPull | ForEach-Object { Write-Host ("      | {0}" -f $_) }
        $rc = $LASTEXITCODE
        $ErrorActionPreference = $prev
    } finally { Pop-Location }
    if ($rc -ne 0) { Stop-Run 5 (Txt 'S0_1_windows_get_started_ps1_ended' 'get-started.ps1 ended with code {CODE}. Its lines are above.' @{ CODE = $rc }) }
    if ($built) { return (Txt 'S0_1_windows_ended_well_built' 'get-started.ps1 ended well, with the interface that was built before') }
    return (Txt 'S0_1_windows_get_started_ps1_ended_well' 'get-started.ps1 ended well')
}
Step 10 'screen' (Txt 'S0_1_windows_waiting_first_start_screen' 'Waiting for the first start screen') {
    $url = "http://localhost:$Port/first-start"
    if ($env:CGA_WIN_SCREEN_URL) { $url = $env:CGA_WIN_SCREEN_URL }
    $limit = 2400; if ($env:CGA_WIN_SCREEN_SECONDS -match '^\d+$') { $limit = [int]$env:CGA_WIN_SCREEN_SECONDS }
    $step = 10; if ($env:CGA_WIN_SCREEN_STEP -match '^\d+$') { $step = [int]$env:CGA_WIN_SCREEN_STEP }
    $since = Get-Date
    while ($true) {
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 90
            if ([int]$r.StatusCode -eq 200) { return ("{0} answers" -f $url) }
        } catch { }
        if (((Get-Date) - $since).TotalSeconds -ge $limit) { Stop-Run 6 (Txt 'S0_1_windows_did_not_answer_seconds' '{ADDRESS} did not answer in {SECONDS} seconds. To see what the parts do:  docker compose logs --tail 40   in {FOLDER}' @{ ADDRESS = $url; SECONDS = $limit; FOLDER = $Folder }) }
        Start-Sleep -Seconds ([Math]::Max(1, $step))
    }
}
$all = [int]((Get-Date) - $script:T0).TotalSeconds
$script:Rows += [pscustomobject]@{ Step = 'all'; Name = 'whole'; Result = 'ok'; Seconds = $all; Started = $script:T0.ToString('s'); Note = '' }
Write-Steps
Say (Txt 'S0_1_windows_statecraft_installed_first_start' 'Statecraft is installed in {FOLDER}. The first start screen is at http://localhost:{PORT}/first-start' @{ FOLDER = $Folder; PORT = $Port })
Say (Txt 'S0_1_windows_whole_install_took_s' 'The whole install took {SECONDS} s. The time of each step is in {FILE}' @{ SECONDS = $all; FILE = $StepsFile })
exit 0
