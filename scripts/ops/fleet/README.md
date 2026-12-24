# Fleet control (W-0795)

One command on the desk reads or updates every box in a list. The progress lines of each box print
as they come, in the form `[name 12.3s] line`. At the end it prints one line per box with the state,
the version or commit, the health and the elapsed time.

## Files

| File | Runs on | What it does |
|---|---|---|
| `fleet.py` | the desk | Reads the box list, runs each box over ssh in parallel, prints one line per box. |
| `box_update.sh` | a box | Updates the node in its app folder with no question. Rolls back by itself on a failed step. |
| `box_five.ps1` | the desk | Reads or updates the app on this Windows machine. `fleet.py` runs it for the line with the alias `local`. |
| `boxes.example.tsv` | | The shape of the box list. The names are made up. |
| `kiosk_drive.mjs` | the desk | One act on the display browser of a box: a key, a click, typed text, where the focus is, sizes, a picture. |
| `desk_walk.mjs` | the desk | The test harness: a whole walk as a person, with a kind of screen, a test user, and one JSON result. See "The test harness" below. |
| `box_test_users.sh` | a box | Makes and lists the test users of a box in a mode 600 file. |
| `test_fleet.py` | the desk | Tests of `fleet.py` with a fake ssh runner. |
| `tests/test_box_update_steps.sh` | the desk | Tests of `box_update.sh` with git, docker and curl stubbed: every proof-switch step, the lock, the state folder, the interface from the desk. |
| `../../../tests/deploy/test_box_update.sh` | the desk | Tests of `box_update.sh` with git, docker and curl stubbed. |

## The test harness: act as a person on a box display (W-0795)

`desk_walk.mjs` is for the desk and for every lane. It drives the display browser of a box over
the desk driver port, the same port as `kiosk_drive.mjs`. One run is one walk. One walk writes one
JSON file.

### Set up, once per run

1. Take the display lock of the box (`mkdir ~/.desk-lock-display` on the box).
2. On the box, put `KIOSK_DRIVE_PORT=9222` in the settings file of the display and start the
   display again. The port listens on 127.0.0.1 of the box only.
3. On the desk, open the tunnel with a local port of your own:
   `ssh -N -L 9231:127.0.0.1:9222 <box>`.
4. Run the walk with `--port 9231`.
5. At the end take the port line out, start the display again, close the tunnel, remove the lock.

### The commands

    node scripts/ops/fleet/desk_walk.mjs screens
    MSYS_NO_PATHCONV=1 node scripts/ops/fleet/desk_walk.mjs routes /login,/workspace --screen tv --port 9231
    node scripts/ops/fleet/desk_walk.mjs routes my_routes.txt --screen phone --as resident --ssh <box> --port 9231
    node scripts/ops/fleet/desk_walk.mjs run my_plan.json --port 9231 --out result.json

- `routes` opens each page of a list (a file with one path per line, or paths with commas). For
  each page it records the HTTP code, the times, the console errors, the sizes of text and
  controls, and a picture. On a TV screen, or with `--probe`, it also runs the arrow-key check.
- `run` runs a plan file. A plan is `{ "screen", "size", "as", "fresh", "steps": [...] }`. The
  steps are listed at the top of `desk_walk.mjs`: `open`, `key`, `walk`, `probe`, `type`, `click`,
  `touch`, `move`, `osk`, `say`, `sizes`, `wait`, `wait_for`, `shot`, `expect`.
- A plan stops at the first step that fails, so no key goes to a page the plan does not expect.
  `"keep_going": true` in the plan or in one step goes on. `routes` always goes on to the next page.
- `seek` presses arrow keys until the focus is on a text field or on a control with a given name.
- `say <phrase> --ssh <box>` sends one phrase to the voice loop of the box as text. It needs no browser.
- Plans that are kept: `scripts/ops/fleet/plans/`. `tv_text_field.json` and
  `tv_text_field_signed_in.json` are the done-when of W-0582 (arrows only, a text field, the
  on-screen keyboard) on a TV browser that is not a paired display. `tv_room_call_focus.json`
  checks that the focus stays after OK on a call control.
- In Git Bash put `MSYS_NO_PATHCONV=1` before a command that carries a path that starts with `/`.

### The kind and the size of the screen

`--screen tv | tablet | phone | desktop | vehicle | native`, and `--size 1280x720` for another size.

| Kind | Size | Pointer | How the app knows it |
|---|---|---|---|
| `tv` | 1920x1080 | none | the browser name says a television |
| `tablet` | 1024x768 | finger | width below 1100 and a finger only |
| `phone` | 390x844 | finger | width below 600 |
| `desktop` | 1440x900 | mouse | the default |
| `vehicle` | 1280x720 | finger | the browser name says a car |
| `native` | the display as it is | as it is | nothing is set |

The setting lasts for the walk only. The result holds `screen.asked` and `screen.got` (what the
page itself reads). When they differ the walk has the fault `screen_kind`. `--force` then sets the
choice "by hand" of the app for the walk and puts the former choice back at the end.

`--fresh` walks in a new private window of the same browser. It has no sign-in and no kept choice,
so it is "a browser that is not a paired display". The window is closed at the end and the display
keeps its own page and its own sign-in.

### The matrix: boxes, screens, kinds of user, pages (PLAN-harness)

`desk_matrix.mjs` runs one walk for each box, kind of screen and kind of user, and keeps one JSON
file for each page as soon as the page is done. A run that stops goes on where it stopped. The
head of the file holds the form of the config and the options.

    node scripts/ops/fleet/desk_matrix.mjs scripts/ops/control/matrix-example-one.json
    node scripts/ops/fleet/desk_matrix.mjs <config> --only /settings --again
    node scripts/ops/fleet/desk_matrix.mjs <config> --compare        (against the kept pictures)

- `summary.md` in the folder of the matrix is the one table: a row for each box, screen and user,
  then each fault with the number of cells it is in. `summary.json` holds the same for a program.
- What a cell must do is in `matrix/access.json`. Every page is open to every signed-in person. A
  guest meets the sign-in page where the route asks for a session.
- An act cell files a form as the person. The body can never be completed (an id of zeros), so
  nothing changes. The box must refuse it to a person without the role (`refused`) and must stop
  it at a later rule for a person with the role (`role_ok`). Each one is a rejected line in the
  audit chain of the box. A box of the class scale_demo waives the role gate: give
  `"gates": "waived"` and the acts are left out.
- The address (`origin`) is the one the browser uses. For the display of a box that is often
  `http://localhost:8080`, because the web server listens on the box only.
- The pages come from the route table of the box. A route that answers with data is left out.
- Keep a locked run on a box display under 20 minutes. Stop it, give the display back, and start
  the same command later.

### A test user

`--as <kind> --ssh <box>` signs in as a kind of test user. The sign-in name and the password are
in `~/.statecraft-test-users` on the box (mode 600, one line per kind, three fields separated by
tabs). The harness reads the file over SSH and types the two values into the sign-in page. It
refuses a file that is not mode 600. The values are never printed and never written to the result.

Make the file on the box with `box_test_users.sh` (run it in the app folder of the node):

    ssh <box> 'cd <app folder> && bash -s -- make resident' < scripts/ops/fleet/box_test_users.sh
    ssh <box> 'cd <app folder> && bash -s -- adopt owner <sign-in name> ~/.statecraft-test-owner' < scripts/ops/fleet/box_test_users.sh
    ssh <box> 'bash -s -- list' < scripts/ops/fleet/box_test_users.sh

`make` creates a plain account with a generated name at example.org and a generated password. It
refuses a live box. `DESK_WALK_SSH` holds a whole ssh command when the box has no alias on the desk.

### One test user per role (PLAN-user-types)

On a demo class box (`scale_demo` or `sandbox`) `box_test_users.sh roles` takes one made-up person
for each role, gives the person a new password and puts the line in the users file. The roles
stand in column 4. A box with real people refuses it, and a real account is never taken.

    bash scripts/ops/fleet/box_test_users.sh roles --place <slug of a small place>
    bash scripts/ops/fleet/box_test_users.sh roles --fill --place <slug>

`--fill` makes the offices that nobody holds, through the real forms and the training of the role.
The records stay on the box. A second run makes nothing new.

| kind | role | the record that gives it | --fill |
|---|---|---|---|
| resident | R-04 | an active row in residency_confirmations | |
| candidate, endorsed-candidate | R-06, R-07 | a standing candidacy; an active endorsement of an organization on it | endorsed (F-ORG-002) |
| election-board | R-08 | a seated row in election_board_members on an active board | F-LEG-012, votes |
| member | R-09 | an elected or seated row in legislature_members | |
| speaker | R-10 | legislatures.speaker_id | F-LEG-008 |
| committee-member, committee-chair, alternate-chair | R-11, R-12, R-13 | a seated row in committee_seats; committees.chair_member_id; committees.alternate_member_id | F-LEG-009, 010, 011, F-SPK-005 |
| executive | R-14 | a seated principal in executive_members, delegated by the legislature | |
| elected-committee-executive, elected-executive | R-15, R-16 | the same on an elected executive (committee, individual) | |
| executive-advisor | R-17 | a seated advisor in executive_members | |
| governor | R-18 | a seated row in board_seats of a department | |
| judge, elected-judge | R-19, R-20 | a seated row in judicial_seats of an appointed or an elected court | |
| advocate | R-21 | a registered row in advocates | F-IND-015 |
| juror | R-22 | an open row in jury_members | |
| org-agent, org-delegate | R-23, R-31 | organizations.agent_user_id; an active row in org_staff_grants | F-IND-012, F-ORG-011 |
| org-member | R-24 | an active row in org_memberships or org_ownership_stakes | F-IND-013, F-ORG-001 |
| worker | R-25 | an active row in org_workers | |
| owner-board, worker-board, board-chair | R-26, R-27, R-28 | a seated row in board_seats, by its class; is_chair | |
| admin-staff | R-29 | a seated appointment to an administrative office | F-LEG-013, votes |
| civil-officer | R-30 | a seated appointment to a department. No form opens one today, so nobody holds it | |
| household-guest | none | an active guest row in household_members | the invitation link |

### A spoken phrase as text

The step `{ "say": "what time is it" }` sends the phrase to the voice loop of the box as text
(`voice-assistant/statecraft_voice/heard.py`). The phrase takes the way of heard words from the
point after speech to text: the node answers as the owner of the box key, an app opens when the
answer says so, and the screen shows the words. No microphone is used. The result keeps the number
of words of the answer, never the words. `DESK_WALK_VOICE` holds another command for a box whose
voice loop is in another folder.

### The on-screen keyboard

The step `{ "osk": "hello" }` types with the on-screen keyboard of the app the way a remote does:
it moves the cursor of the keyboard with the arrows to each sign and presses OK.

### The result

    { "ok", "walk", "started", "node", "fresh",
      "screen": { "asked", "got", "screen_class", "forced", "viewport", "pointer" },
      "user": { "as", "signed_in", "landed", "ms" },
      "steps": [ { "n", "do", "ms", "where": { "path", "focus", "keyboard_open", "screen" }, "console_errors", "shot", "error", ... } ],
      "console_errors": [ { "step", "route", "kind", "text" } ],
      "faults": [ { "fault", "step", "route", "note" } ],
      "totals": { "ms", "steps", "pages", "slowest_page_ms", "console_errors", "faults" } }

The result and the pictures go to `scripts/ops/control/walks/<time>-<name>-<screen>/` (not
tracked), or to `--out` and `--shots`. A picture is taken at each `shot` step and at each failed step.

The faults:

| Fault | Meaning |
|---|---|
| `screen_kind` | The page does not read the kind of screen that was asked. |
| `sign_in` | The test user was not signed in. |
| `step_failed` | A step failed: a page with an HTTP code from 400, a control that was not found, an `expect` that was not met. |
| `console_errors` | The page console held errors, uncaught errors, failed loads or HTTP codes from 400. |
| `no_first_focus` | The page has controls and no arrow gave one the focus. |
| `focus_lost` | After a key no control had the focus. |
| `off_screen` | The focus went to a control that cannot be seen. |
| `keyboard_opened_by_arrow` | An arrow alone opened the on-screen keyboard. |
| `text_field_trap` | No arrow leaves a text field. |
| `trapped` | The page has more controls and the arrows reached one only. |

Exit code: 0 no fault, 1 a fault, 2 a usage error.

### What the harness never does

It talks to 127.0.0.1 only. It never reads a cookie, the storage of the browser (except the one
key of the device mode with `--force`) or what stands in a form field. An address is printed
without the values of its question-mark part.

### Tests

    node --test tests/js/deskWalk.test.mjs tests/js/kioskDrive.test.mjs
    python -m unittest voice-assistant/tests/test_heard_text.py

## The state of every box

`python scripts/ops/fleet/fleet.py state` prints one line per box: the version or commit, the
health, and for the read-only mode also `pending` (database changes that did not run), `tree`
(clean, or the number of changed files) and `display` (the path of the page the display shows
when the desk driver port is on, `on` when a display runs with the port off, `none` when no
display runs).

A box with the code, a room service and no `.env` is a helper box (a satellite: the voice loop, the device control,
a display, no node). `state` shows `helper box (voice:active,device:active)`. Its health is that
every room service it has runs. Its `update` is the code and a restart of those services, with the
same rollback. A node whose `.env` is missing or cannot be read by this ssh account ends at once with the step
`env_not_readable`.

## The fifth box: the Windows machine that holds the code (W-1025)

`box_five.ps1` is for the machine where the code is written. That machine never fetches code: it
is always the newest. The script makes the app that runs there match the code that is there.

    powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1
    powershell -ExecutionPolicy Bypass -File scripts\ops\fleet\box_five.ps1 -Action update -Proof

- The first command reads the state and changes nothing: Docker, the pending database changes, the
  built interface (current, old or missing), the web page `/up`, and the commit of the folder.
- `sizes` in the last line is `current`, `old`, `missing` or `unknown`. Old: the memory or the cores that
  Docker has now are not the ones the memory limits in `.env` were measured with. Old and missing are not healthy.
- `parts` is the number of parts that run and the number there are, as `8/8`. `off` names the parts that
  are off. A part that is off is not healthy. A part the memory plan switched off (`CGA_SCALE_<PART>=0`) does not count.
- `interface` is also `old` when the file `public/hot` stands and the profile `dev` is off: the pages
  then point at a developer server that does not run. The update removes the file.
- `image` in the last line is `current`, `old` or `unknown`. Old: the image of the app was made before
  the last change of `docker/php/Dockerfile` or `docker/etl/Dockerfile`, so a program can be missing
  in it. An old image is not healthy.
- `-Action update` starts Docker Desktop, starts the database, measures the memory limits again with
  `get-started.ps1 -Rederive` (a value set by hand stays), builds an old image, starts the parts that are off, runs `migrate --force`
  when a change is pending, builds the interface on the machine when it is older than its source
  files, restarts the app parts, and checks the health. `-Proof` then runs the practice proof
  (`flows:prove-practice`). It needs one account on the box, and took 25 minutes on the laptop.
- The last line is one line of JSON with the names of `box_update.sh` and seven more: `pending`,
  `interface`, `image`, `proof`, `sizes`, `parts` and `off`. `commit` is the code version for the Status tab.
- It never fetches, switches or resets the code.
- One update runs at a time in one app folder. A second one stops at the step `lock` and changes nothing.
- A folder with no `.env` stops at the step `settings`: run `get-started.ps1` one time first.

At a wave close one command updates this machine with the other boxes. Put one line in
`scripts/ops/control/boxes.tsv`, with the word `local` as the ssh alias and a dot (this repository) or
a Windows path as the app folder. The four columns are separated by tabs:

    this-pc	local	.	main

Then:

    python scripts/ops/fleet/fleet.py state
    python scripts/ops/fleet/fleet.py update --proof

The line of this machine runs `box_five.ps1` beside the ssh boxes. The code of this machine is not
moved, so bring the folder to the commit of the wave first. The branch column is not used.
`--proof` runs the practice proof on this machine only. `--fail-box` and `--mode release` work with ssh
boxes only. When this machine also builds the interface for the others (`--interface-from-desk`),
build it first: the update of this machine then finds it current.

Tests: `tests/deploy/test_box_five.ps1` and `scripts/ops/fleet/test_fleet.py`.

## The box list

Copy `boxes.example.tsv` to `scripts/ops/control/boxes.tsv`. That folder is not tracked, so the
list never reaches the repository. One box per line, four columns separated by tabs:

    name    ssh alias    app folder    branch

The alias `local` is this Windows machine itself (see the fifth box above). Any other ssh alias is a
`Host` entry of the desk's own ssh config. The address, the user and the key stay
there. `fleet.py` holds no address, no key path and no password. ssh runs with `BatchMode=yes`, so a
box that would ask for a password fails at once instead of waiting.

When the names of the boxes do not resolve on the desk, put an ssh settings file at
`scripts/ops/control/ssh_config` (not tracked), or name one in `FLEET_SSH_CONFIG`. `fleet.py` gives
it to ssh with `-F`. It holds one `Host` block per alias with `HostName <address>`, and it may end
with `Include <the person's own ssh config>` so the user and the key still come from there.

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

- `kiosk_drive.mjs` steers and measures the page of a display through its desk driver port. On a display with
  `LOCK_BROWSER=yes` the rule "no developer tools" is off only while the port is set (operator ruling
  2026-12-23). Set `KIOSK_DRIVE_PORT` in `/etc/statecraft-kiosk/kiosk.conf` and restart the screen
  (`sudo systemctl restart statecraft-kiosk`): the display service writes the rule as root before each start
  (`kiosk/browser-policy.sh`). At the end empty the setting and restart the screen: the rule is on again.
  Every other browser rule stays on. `sudo sh scripts/security/check_box.sh` reports the state.
- `box_input.py` runs on the box. It is a touch panel and a keyboard made of software, so it works on a
  display with the browser rules on. It also takes a picture of the screen.
- `tour_screen.mjs` plays the grand tour on the screen of a box with voice and text, through the desk driver
  port, and writes one result line for each guide and branch.
- `tour_run.sh` stands around it: the lock of the display, the driver port, the tunnel and the way back. It plays
  the whole tour in parts of 20 guides and gives the display back for 15 minutes between them.

### Guide videos: the record mode of the tour runner

`tour_screen.mjs --record <folder>` makes one video for each branch of each guide while the tour plays:
`<guide>.mp4` or `<guide>--<branch>.mp4`, with the text of the screen as captions beside it (`.vtt`).
The result line of each guide in `--out` names its video, its length, its pictures and its captions.

- The pictures come from the display browser over the driver port, only when the screen changed, and at
  most `--fps` a second (4). The next picture is asked for after that wait, so a slow box makes fewer pictures.
- ffmpeg on the desk makes each video at the end of its guide. With no ffmpeg the pictures stay in
  `<name>.frames` beside their list `<name>.ffconcat`.
- The voice: start the display with its sound on a silent sink, then on the desk
  `node scripts/ops/fleet/tour_sound.mjs --out run.s16le --sink <sink> -- ssh -o BatchMode=yes <box>`.
  It reads what the box plays into that sink (never a microphone) and prints the start moment. Give the
  runner `--sound run.s16le --sound-start <start_ms> --sound-rate 16000`: each video takes its part.
- Record a long tour in parts with `--minutes`, the way a tour without record mode is played.
- Measured on 2026-12-23 with one short guide (`add-task:tomorrow`, 6 steps) in a desk browser on the
  node of a real box: 87 seconds of video, 223 pictures, 1.3 MB, 8 captions, sound track present. The guide
  stayed `ok`. The run took 101 seconds with record mode and 95 seconds without.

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
