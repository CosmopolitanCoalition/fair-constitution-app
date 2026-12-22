# Fleet control (W-0795)

One command on the desk reads or updates every box in a list. The progress lines of each box print
as they come, in the form `[name 12.3s] line`. At the end it prints one line per box with the state,
the version or commit, the health and the elapsed time.

## Files

| File | Runs on | What it does |
|---|---|---|
| `fleet.py` | the desk | Reads the box list, runs each box over ssh in parallel, prints one line per box. |
| `box_update.sh` | a box | Updates the node in its app folder with no question. Rolls back by itself on a failed step. |
| `boxes.example.tsv` | | The shape of the box list. The names are made up. |
| `test_fleet.py` | the desk | Tests of `fleet.py` with a fake ssh runner. |
| `tests/test_box_update_steps.sh` | the desk | Tests of `box_update.sh` with git, docker and curl stubbed: every proof-switch step, the lock, the state folder, the interface from the desk. |
| `../../../tests/deploy/test_box_update.sh` | the desk | Tests of `box_update.sh` with git, docker and curl stubbed. |

## The fifth box: the Windows machine that holds the code (W-1025)

`box_five.ps1` is for the machine where the code is written. That machine never fetches code: it
is always the newest. The script makes the app that runs there match the code that is there.

    powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1
    powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1 -Action update -Proof

- The first command reads the state and changes nothing: Docker, the pending database changes, the
  built interface (current, old or missing), the web page `/up`, and the commit of the folder.
- `-Action update` starts Docker Desktop and the parts when they are off, runs `migrate --force`
  when a change is pending, builds the interface on the machine when it is older than its source
  files, restarts the app parts, and checks the health. `-Proof` then runs the practice proof
  (`flows:prove-practice`).
- The last line is one line of JSON with the names of `box_update.sh` and three more: `pending`,
  `interface` and `proof`. `commit` is the code version for the Status tab.
- It never fetches, switches or resets the code.

At a wave close the desk runs `fleet.py update` for the four other boxes and
`box_five.ps1 -Action update -Proof` on this machine. Test: `tests/deploy/test_box_five.ps1`.

## The box list

Copy `boxes.example.tsv` to `scripts/ops/control/boxes.tsv`. That folder is not tracked, so the
list never reaches the repository. One box per line, four columns separated by tabs:

    name    ssh alias    app folder    branch

The ssh alias is a `Host` entry of the desk's own ssh config. The address, the user and the key stay
there. `fleet.py` holds no address, no key path and no password. ssh runs with `BatchMode=yes`, so a
box that would ask for a password fails at once instead of waiting.

Two lines may use the same ssh alias with two app folders. Each app folder has its own lock and its
own saved interface build on the box.

## Time bounds

ssh runs with keep-alive (`ServerAliveInterval=15`, `ServerAliveCountMax=8`). A box that stops
answering ends its call in about two minutes, and its line shows `unreachable` or `error`.

Each ssh call also has a time bound. Its line then shows `timeout`.

When the ssh link ends during an update (the time bound, the keep-alive, or a desk that stops), the
box goes on. `box_update.sh` does not stop on a closed link or a hang-up. It runs its update or its
rollback to the end and writes its lines and its final JSON line to `update.log` in the state folder
of the app folder (`~/.local/state/statecraft-fleet/<folder>-<checksum>/`). `fleet.py state` prints
the final line of the last update of each box, or says that the update has no final line yet. The default comes from `box_update.sh` itself: the base
limit of each step times the largest slow factor (4, for a box with fewer than 4 cores and less than
4 GB of memory), for a full update and a full rollback. That is 65,550 seconds (about 18 hours) for
`update` and 720 seconds for `state` and for each call of the release mode. A bound below the box
script's own limits could stop a box in the middle of a step, so the default stays above them.
`--box-timeout N` or `FLEET_BOX_TIMEOUT=N` sets another bound. 0 means no bound.

## Commands

    python scripts/ops/fleet/fleet.py state
    python scripts/ops/fleet/fleet.py update
    python scripts/ops/fleet/fleet.py update --only name1,name2
    python scripts/ops/fleet/fleet.py update --fail-box name1 --fail-step migrate
    python scripts/ops/fleet/fleet.py update --only name2 --interface-from-desk
    python scripts/ops/fleet/fleet.py update --mode release --tag v2027.1.0

- `state` reads the commit, the version (`node:version --json`) and the health (`/up`) of each box.
  It changes nothing.
- `update` sends the desk's copy of `box_update.sh` to each box on standard input and runs it in the
  app folder with `--to <branch>`. A box does not need the script in its own code first.
- `--mode release --tag vX` calls the start verb of `device-control/node_update.py` on each box and
  polls its state until the run ends. It is for boxes that take released versions (a tag with
  `RELEASE.json`).
- `--fail-box NAME --fail-step STEP` is the proof switch. Only that box gets
  `BOX_UPDATE_FAIL_STEP=STEP`. The step fails on purpose. With every step below, the box ends on its
  former commit and its former migration batch:

  | Step | What happens |
  |---|---|
  | `lock`, `check_tree`, `fetch`, `batch` | Fails before its work. Refused: nothing was changed. |
  | `switch` | The code moved. Rolled back: the code goes back. |
  | `packages` | The packages were installed (when a lock file changed). Rolled back: code and packages go back. It also fails when no package file changed. |
  | `interface` | The interface was built. Rolled back: the saved build and locale files go back. |
  | `migrate` | `migrate --force` ran. Rolled back: `migrate:rollback --batch=N` takes back the batch it added (when the new code has migrations), then the code goes back. |
  | `restart` | The services restarted on the new code. Rolled back like `migrate`. |
  | `health` | The new code did not answer. Rolled back like `migrate`. |
  | `back_migrate` and the other rollback steps | Fails during the rollback. The box stops as `needs_person`. This shows that stop. |
- `--interface-from-desk` is for a box with too little memory to build the interface. Build the
  interface on the desk first (`npm run build`) at the commit the box moves to. The desk refuses to
  send a build when its interface files have local changes or are newer than the build (a checkout
  after the build). The desk packs its
  `public/build` and `public/i18n` with its commit and sends the archive to the box. An archive with
  no `public/i18n` keeps the locale files of the box. The box puts it
  in place with the owner of its `public` folder (with `sudo -n` when the box account cannot write
  there) and builds nothing. An archive of another commit fails the interface step and the box rolls
  back. When a box build fails twice, the box says to use this mode.
- `--json` prints the JSON line of each box under its table line.
- `--width N` or `FLEET_WIDTH` sets how many boxes run at one time. The default is one per desk core,
  never more than the number of boxes.

Exit code: 0 when every box is healthy and updated, unchanged or read. 1 when any box is not healthy,
rolled back, refused, unreachable or needs a person. 2 for a usage error. The progress lines of each
box are kept in `scripts/ops/control/fleet-logs/<name>.log`.

## What a box does

`box_update.sh` steps: take the lock of the app folder (a second update in the same folder is
refused), check the tree is clean, record the commit, fetch the branch or commit (it must be a
fast-forward), read the newest migration batch, switch the code, install packages when
`composer.lock` or `package-lock.json` changed, build the interface when its files changed (a copy
of the old build and the old locale files in `public/i18n` is kept), `migrate --force`, restart app,
caches, horizon and scheduler, then check that `/up` answers and `node:version --json` reports the
new commit.

The interface files are `resources/js`, `resources/css`, `resources/views` (Tailwind reads the Blade
views), `package.json`, `package-lock.json`, `vite.config.js` and `scripts/i18n`.

The lock and the saved build live in `~/.local/state/statecraft-fleet/<folder>-<checksum>/`, one
place per app folder. The box uses `flock` when it has it. Without `flock` it uses a lock folder that
holds the process number, and a lock of a process that no longer runs is taken over.

A failed lock, tree check, fetch or batch read is refused: nothing changed. A failed step from the
switch on rolls back: `migrate:rollback --batch=N` for the one batch this run added,
`git reset --hard` to the recorded commit, the old packages, the saved interface build, a restart
and a health check of the old commit. When the migration rollback fails, the script stops and
prints that the box needs a person. It never drops data on its own judgement.

When artisan does not start on the new code, the batch cannot be read with it. The code and the
packages then go back first and the batch is read with the old code. No new batch: a plain code
rollback. A new batch: the box needs a person, because the old code does not hold its migrations.

A command in the app container carries its own time limit there, so a stopped step also ends in
the container. When `migrate` runs out of time, the rollback first waits until no migration runs
in the app container. When one still runs, the box needs a person.

The last line is one line of JSON:

    {"box","from","to","state","version","commit","healthy","seconds","step"}

`state` is `updated`, `unchanged`, `rolled_back`, `needs_person`, `refused` (nothing was changed,
for example a dirty tree or a fetch that failed) or `state` (the read-only mode).

Time limits scale with the host: a box with fewer than 8 cores, fewer than 4 cores, or less than
4 GB of memory gets more time for each step. The build memory cap is 75 percent of the free memory,
between 1536 MB and 6144 MB, the same as `get-started.sh`. A failed build stops horizon, scheduler
and etl, runs once more, and starts them again.
Every value has an env override, listed at the top of `box_update.sh`.

## The screen of a box

- `kiosk_drive.mjs` steers and measures the page of a display through its desk driver port. A display with
  `LOCK_BROWSER=yes` refuses that port. The browser rules stay on.
- `box_input.py` runs on the box. It is a touch panel and a keyboard made of software, so it works on a
  display with the browser rules on. It also takes a picture of the screen.
- `tour_screen.mjs` plays the grand tour on the screen of a box with voice and text, through the desk driver
  port, and writes one result line for each guide and branch.

## Tests

    python -m unittest scripts/ops/fleet/test_fleet.py
    python -m unittest scripts/ops/fleet/test_box_input.py
    node --test tests/js/tourScreen.test.mjs
    bash scripts/ops/fleet/tests/test_box_update_steps.sh
    bash tests/deploy/test_box_update.sh

## The proof on real boxes

Not run by the build lane. The desk runs, with the list filled in:

    python scripts/ops/fleet/fleet.py state
    python scripts/ops/fleet/fleet.py update --fail-box <one box> --fail-step migrate
    python scripts/ops/fleet/fleet.py state

The second command updates every other box and rolls the named box back. Its line shows
`rolled_back` and its former commit. The third command shows each box's version and health.
