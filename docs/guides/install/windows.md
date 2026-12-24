# Install Statecraft on a Windows PC

Last changed: 2026-12-24.

This is the one path from a Windows PC with nothing on it to the first start screen of Statecraft.
One script does the steps and writes the time of each step: `scripts/install/windows/install-windows.ps1`
(W-1026). The script was made from the laptop that runs as the fifth box.

## What the PC needs

| Part | Needed | How the script checks it |
|---|---|---|
| Windows | Windows 10 build 19041 or later, or Windows 11, 64 bit | Step 1 |
| Disk | 20 GB free or more on the disk of the install folder | Step 2 |
| Virtualization | Switched on in the firmware settings of the PC (BIOS or UEFI): Intel VT-x, AMD-V or SVM. | Step 3 |
| WSL 2 | The Windows part that runs Linux programs. Docker Desktop uses it. | Step 3 |
| Docker Desktop | Installed, with its engine running | Step 4 |
| Git for Windows | Installed. The app gets its updates with it. | Step 5 |

A missing part stops the script with one line that names the part and the command that installs it.
With the switch `-InstallMissing` the script switches on WSL (Windows asks for the administrator) and
installs Docker Desktop and Git with `winget`. A restart or a new sign-in is a step of the person: the
script says so and stops, and the same command goes on after it.

## The steps

1. Open **Windows PowerShell** (the Start menu, type `powershell`).
2. Get the script. Read it before the run (nothing from the network is piped into a shell):

   ```powershell
   irm https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/scripts/install/windows/install-windows.ps1 -OutFile install-windows.ps1
   notepad install-windows.ps1
   ```

3. Check the PC. This changes nothing:

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 -CheckOnly
   ```

4. If a line says that WSL is missing: open PowerShell as administrator, run `wsl --install`, and
   restart the PC. Or run the script with `-InstallMissing` and allow the question of Windows.
5. If a line says that Docker Desktop or Git is missing: run the command of that line, or run the
   script with `-InstallMissing`. After the install of Docker Desktop, sign out of Windows and sign
   in again. Open Docker Desktop one time and accept its terms.
6. Install:

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\install-windows.ps1
   ```

   The app goes to the folder `statecraft` in your user folder. Another folder: `-Folder D:\statecraft`.
   The first run downloads and builds every part. That is the long step (step 9).
7. The script ends with the address of the first start screen: `http://localhost:8080/first-start`.
   Open it in the browser. The first start asks for your language, your account and your choices.

At the end the browser opens with the first page. A run nobody watches opens no window when
`$env:CGA_NO_BROWSER = '1'` is set first.

The time of each step is in the file `<folder name>-install-steps.tsv` beside the install folder
(for the default folder: `statecraft-install-steps.tsv`; the script prints the path).

## Run it again

Run the same command again after a stop, a restart of the PC or a lost network. It is safe at every step:

- A download that was cut off starts again. The code comes in the folder `<folder name>.download`
  first and is moved when it is complete.
- The prefix and the ports of the first run stay, also when the command does not name them. Another
  prefix is refused: it would start a second, empty database. Another `-Port` moves the same install to
  that port, and its database stays.
- The settings file, the passwords and the database stay. Only what is missing is done.
- The steps file keeps the lines of every run. The columns are `step`, `name`, `result`, `seconds`,
  `note`, `run` and `started`. The result is `ok`, `stopped`, `running` or `cut off` (the PC or
  the window was closed in that step). The last line of a run that ended well is `all`, its whole time.

## A second Statecraft on the same PC

A PC that already runs Statecraft uses the container names `fc_...` and the port 8080. A second
install in a clean folder takes other names and ports:

```powershell
powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 -Folder D:\statecraft-test -Prefix fct -Port 8180
```

The database port and the interface port move by the same distance as the web port. This is the
run the desk does on the laptop to record the step times. The prefix holds small letters, digits and
hyphens. The script stops when the web port or the database port is in use, and when the PC already has a
Statecraft with the same prefix, also a stopped one.

To take a second install away, with its database, run these two lines. The first line works on the
folder you are in, so check the folder first:

```powershell
cd D:\statecraft-test; docker compose down -v --rmi local
cd D:\; Remove-Item -Recurse -Force D:\statecraft-test
```

## Keep it up to date

`get-started.ps1` in the app folder gets the newest code and applies it: run it again at any time. It
measures the memory and the cores of Docker on each run and sizes every part from them. A desk that
keeps several boxes updates this PC with the others: see the fifth box in `scripts/ops/fleet/README.md`.

## A PC with little memory

Step 9 builds the interface. The build takes 75% of the memory that is free in Docker at that
moment, between 1.5 GB and 6 GB, and it was measured at 2.3 GB. When the build does not finish, the
workers stop and the build runs one more time. A PC with less memory can take
the interface from another copy of the same code. Copy the folder `public/build` of that copy to
the PC and name it:

```powershell
powershell -ExecutionPolicy Bypass -File .\install-windows.ps1 -InterfaceFrom D:\ready\build
```

## The measured run on the laptop

2026-12-22, Windows 11 Pro build 26300, 16 GB memory, a clean folder beside a Statecraft that was
already there, `-Prefix fct -Port 8190 -InterfaceFrom <a built interface>`. Exit code 0.

| Step | Seconds |
|---|---|
| 1 to 6, the checks of the PC | 1 |
| 7, the code (from a folder on the same disk) | 15 |
| 8, the settings | 0 |
| 9, the start: images, parts, database, health | 875 |
| 10, the first start screen | 1 |
| All | 893 |

This run took the interface from another copy. It did not build it.

### The run that builds the interface on the PC

2026-12-23, the same laptop, a clean folder beside a Statecraft that was already there,
`-Prefix fco -Port 8191`, no `-InterfaceFrom`. Windows had 1 GB of memory free at the start.

| Run | Result | Step 9, seconds | All, seconds |
|---|---|---|---|
| 1 | Exit code 5. The interface build ended with "JavaScript heap out of memory". Its cap was a quarter of the memory of Docker (1954 MB, heap 1368 MB). | 482 | 526 |
| 2, after the repair of the cap | Exit code 0. The cap was 4868 MB, the heap 3651 MB. The first start screen answered with the interface that was built on the PC. | 739 | 759 |

The container images of run 2 came from the build cache of run 1. A PC with no cache takes longer
(point 4 below).

### The run on a busy laptop

2026-12-24, the same laptop, `-Prefix lane-windows -Port 8195 -InterfaceFrom <a built interface>`. Many
other programs used all processor cores during the run, and Windows had less than 1 GB of memory
free. The container images came from the build cache.

| Run | Result | Step 7 | Step 9 | Step 10 | All, seconds |
|---|---|---|---|---|---|
| A clean folder | Exit code 0 | 22 | 1115 | 29 | 1169 |
| The same command again in a folder where two runs were cut off in step 9 | Exit code 0. The code, the names and the settings stayed. | 0 | 497 | 30 | 533 |

These runs found three defects, and they are repaired: a first run with another prefix read the list
of database changes six times before it loaded the database; a warning of a program was read as "the
database did not answer"; the wait for the first page ended each try after 5 seconds, and the page took 45.

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Done. The first start screen answers. |
| 2 | The PC lacks a part. The line names it and the command that installs it. Also: the folder of `-InterfaceFrom` holds no built interface. |
| 3 | The folder holds other files, a port is in use, the PC has another Statecraft with this prefix, or the install in the folder has another prefix. |
| 4 | The code could not be put in the folder. |
| 5 | The app did not start. The lines of `get-started.ps1` are above the stop line. |
| 6 | The first start screen did not answer in time. |

## What a blank Windows machine still has to prove

The contract test (`tests/deploy/test_install_windows.ps1`) runs the script with every outside
program replaced by a stub. The runs on the laptop in a clean folder prove steps 6 to 10 with the
real programs, the interface build included. These points need a Windows machine with nothing installed:

1. Step 3 on a PC where WSL was never switched on: `-InstallMissing`, the question of Windows, the
   restart, and the second run.
2. Step 4 with `-InstallMissing`: the install of Docker Desktop with `winget`, the sign-out, the
   first start of Docker Desktop and its terms page.
3. Step 5 with `-InstallMissing`: the install of Git with `winget`. The run goes on with no new window.
4. The time of step 9 with no container image and no build cache on the PC.
5. A PC with virtualization switched off in its firmware: step 3 must name it.
