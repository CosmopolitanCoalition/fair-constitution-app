# Fleet control (W-0795)

One command on the desk reads or updates every box in a list. It prints one line per box with the
state, the version or commit, the health and the elapsed time.

## Files

| File | Runs on | What it does |
|---|---|---|
| `fleet.py` | the desk | Reads the box list, runs each box over ssh in parallel, prints one line per box. |
| `box_update.sh` | a box | Updates the node in its app folder with no question. Rolls back by itself on a failed step. |
| `boxes.example.tsv` | | The shape of the box list. The names are made up. |
| `test_fleet.py` | the desk | Tests of `fleet.py` with a fake ssh runner. |
| `../../../tests/deploy/test_box_update.sh` | the desk | Tests of `box_update.sh` with git, docker and curl stubbed. |

## The box list

Copy `boxes.example.tsv` to `scripts/ops/control/boxes.tsv`. That folder is not tracked, so the
list never reaches the repository. One box per line, four columns separated by tabs:

    name    ssh alias    app folder    branch

The ssh alias is a `Host` entry of the desk's own ssh config. The address, the user and the key stay
there. `fleet.py` holds no address, no key path and no password. ssh runs with `BatchMode=yes`, so a
box that would ask for a password fails at once instead of waiting.

## Commands

    python scripts/ops/fleet/fleet.py state
    python scripts/ops/fleet/fleet.py update
    python scripts/ops/fleet/fleet.py update --only name1,name2
    python scripts/ops/fleet/fleet.py update --fail-box name1 --fail-step migrate
    python scripts/ops/fleet/fleet.py update --mode release --tag v2027.1.0

- `state` reads the commit, the version (`node:version --json`) and the health (`/up`) of each box.
  It changes nothing.
- `update` sends the desk's copy of `box_update.sh` to each box on standard input and runs it in the
  app folder with `--to <branch>`. A box does not need the script in its own code first.
- `--mode release --tag vX` calls the start verb of `device-control/node_update.py` on each box and
  polls its state until the run ends. It is for boxes that take released versions (a tag with
  `RELEASE.json`).
- `--fail-box NAME --fail-step STEP` is the proof switch. Only that box gets
  `BOX_UPDATE_FAIL_STEP=STEP`. The step fails on purpose and the box rolls back to its former commit.
  Steps: `fetch`, `batch`, `switch`, `packages`, `interface`, `migrate`, `restart`, `health`, and
  the rollback steps such as `back_migrate` (shows the needs_person stop).
- `--json` prints the JSON line of each box under its table line.
- `--width N` or `FLEET_WIDTH` sets how many boxes run at one time. The default is one per desk core,
  never more than the number of boxes.

Exit code: 0 when every box is healthy and updated, unchanged or read. 1 when any box is not healthy,
rolled back, refused, unreachable or needs a person. 2 for a usage error. The progress lines of each
box are kept in `scripts/ops/control/fleet-logs/<name>.log`.

## What a box does

`box_update.sh` steps: check the tree is clean, record the commit, fetch the branch or commit (it must
be a fast-forward), read the newest migration batch, switch the code, install packages when
`composer.lock` or `package-lock.json` changed, build the interface when its files changed (a copy of
the old build and the old locale files in `public/i18n` is kept), `migrate --force`, restart app, caches, horizon and scheduler, then check
that `/up` answers and `node:version --json` reports the new commit.

A failed step after the switch rolls back: `migrate:rollback --batch=N` for the one batch this run
added, `git reset --hard` to the recorded commit, the old packages, the saved interface build, a
restart and a health check of the old commit. When the migration rollback fails, the script stops
and prints that the box needs a person. It never drops data on its own judgement.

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

## Tests

    python -m unittest scripts/ops/fleet/test_fleet.py
    bash tests/deploy/test_box_update.sh

## The proof on real boxes

Not run by the build lane. The desk runs, with the list filled in:

    python scripts/ops/fleet/fleet.py state
    python scripts/ops/fleet/fleet.py update --fail-box <one box> --fail-step migrate
    python scripts/ops/fleet/fleet.py state

The second command updates every other box and rolls the named box back. Its line shows
`rolled_back` and its former commit. The third command shows each box's version and health.
