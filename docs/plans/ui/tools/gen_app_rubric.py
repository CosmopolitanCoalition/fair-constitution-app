# -*- coding: utf-8 -*-
"""Rubric v4 — one work list, one question list, one archive, one file.

The operator's order: one list of work, one list of open questions, default to
showing only open questions, consolidate the fleets and waves, carry the
sortable order of operations, one file to pay attention to.

Four tabs render from work.json plus the QUESTIONS/_ANS decision channel kept
in this file unchanged. work.json began as the 2026-09-14 fold made by
migrate_to_work.py; since then rows are added to it directly, statuses change
through apply_work_changes.py (work_overrides.json), and the grand plan
(stages, fleets, blockers, merges) is applied by apply_work_plan.py
(work_plan.json):
  FOR YOU   rows of wave Z only, sorted by op_rank, grouped by op_group, with
            op_step, a link from op_link and the address of the box, and op_ready.
  QA        rows of wave QA: quality checks. They are not open work.
  WORK      the sortable order of operations. Default. Done and moot hidden.
  PLAN      the grand plan: stages, fleets, the lanes of each fleet and the
            rows that cover each lane.
  QUESTIONS the operator's decision channel. Copy and Export unchanged.
  ARCHIVE   done and moot items grouped by original list and wave.

Run:       python3 docs/plans/ui/tools/gen_app_rubric.py
Validate:  python3 docs/plans/ui/tools/gen_app_rubric.py --check
Self-test: python3 docs/plans/ui/tools/gen_app_rubric.py --selftest

--check validates work.json (unique ids, unique order among open items, known
phases, resolvable depends_on, a done_when on every open item, a known blocker
on every open item, no dependency on a moot row, a row for every plan lane)
and the question list (every question is either answered or shown as open on
the page; see check_questions). The generator refuses to write when --check
fails.
"""
import json
import re, io, sys, os, subprocess
_HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, _HERE)
QUESTIONS = [
  {"id":"serving-boot-prewarm","q":"The beta (serving profile, MEM_HORIZON 2,516 MB) OOM-killed a Horizon worker at boot: the entrypoint dispatches the raster prewarm to zoom 8 (zoom = 6 + whole GiB of MEM_HORIZON) while the autoscale pool runs in the same cap. How should a serving box prewarm?","status":"open","lane":"ops",
   "detail":"The zoom dial was set on 2026-09-08 from MEM_HORIZON alone; the pool that shares the cap is not counted. A 1 GB raster worker plus the pool does not fit 2.5 GB. Tiles above the prewarmed zoom are generated on demand, so a lower boot zoom costs first-view latency, not correctness.",
   "options":[{"k":"A","t":"On the serving profile cap the boot prewarm at zoom 6 and skip it while any run is active; keep the 6 + GiB rule on the other profiles. [desk rec]"},
    {"k":"B","t":"Count the pool: zoom = 6 + whole GiB of (MEM_HORIZON minus the pool reserve) on every profile."},
    {"k":"C","t":"No boot prewarm on the serving profile; run rasters:prewarm by hand after a deploy."}]},
  {"id":"serving-scheduler-cap","q":"The beta scheduler (MEM_SCHEDULER 489 MB) was OOM-restarted at the top of the minute: seven background artisan children start at once (the four pumps, the chain-download, the two snapshots) plus the clock job. Raise the scheduler share, or serialize the pumps?","status":"open","lane":"ops",
   "detail":"The floor comment in get-started.sh measured four pumps at 40 to 60 MB each (peak about 375 MB); the schedule now forks seven at :00, each a full Laravel boot, so the peak is 500 to 700 MB. A cap below the peak is a kill loop, not a budget (the 2026-09-08 audit rule).",
   "options":[{"k":"A","t":"Raise the scheduler floor to 768 MB and its aux share to 40 percent; the reconciliation still fits the host. [desk rec]"},
    {"k":"B","t":"Stagger the pumps across the minute (offset seconds) so at most two boot at once; keep the cap."},
    {"k":"C","t":"Both: raise the floor to 640 MB and stagger."}]},
  {"id":"beta-instance-class","q":"The beta was founded as instance_class production (2026-07-05). Demo mode, its session capture and demo:void-expired are inert on a production instance, while the capture trigger now sits on 231 tables. You want a hybrid demo on the beta. Which path?","status":"open","lane":"demo",
   "detail":"Demo mode (rulings C and A, 2026-09-10) was built for a scale_demo instance: guests go through the motions, writes are session-scoped and purged, nothing enters the permanent audit chain. On a production instance those guards stay off. A class flip is an identity change on a founded box: it needs an operator act on the record and a one-time purge policy for anything captured before the flip.",
   "options":[{"k":"A","t":"Add an operator console act that flips a founded box to scale_demo with an audit entry; the beta flips before Krakow. [desk rec: the beta is the demo box by his order and this keeps one world]"},
    {"k":"B","t":"Keep the beta production; found a separate scale_demo world for the conference."},
    {"k":"C","t":"Keep production and let demo actions write for real (no session scoping)."}]},
  {"id":"horizon-idle-throttle","q":"Horizon holds every engine lane in memory while no Setup run is active. On a 16 GB host under the geodata profile the cap derived to 1066 MB, below the idle footprint, and a worker was killed every 10 to 20 seconds at rest. How do the engine lanes give memory back?","status":"open","lane":"scale",
   "detail":"Read in code 2026-09-18. Five of the six Horizon supervisors use balance=simple: each holds its full derived lane count at idle (HostCapacity::idleFleetMb states it). The Horizon floor in get-started is a fixed 1024 MB from a nine-worker count of 2026-09-02; it does not count the supervisor processes or the provision pool, and the budget scaler can trim below it. Your direction 2026-09-18: the formula derives on every box; the Setup engines (geodata, districting, institutions, simulation) keep their max lanes at Setup time; lanes that are not needed throttle back so the game runs; the prewarm has room to widen. Not verified yet (Docker was down): the lowest minProcesses this Horizon version accepts, and the lane ramp time under balance=auto. Both need one live engine start on box E before the change ships.",
   "options":[{"k":"A","t":"Idle throttle. The engine supervisors move to balance=auto: the floor is the lowest lane count Horizon accepts, the max is the derived lane count, so idle lanes exit and a run ramps back to max from its queued lane jobs. The Horizon floor derives from the supervisor tree (master, supervisors, floor lanes, one heavy job) and survives the scaler. The prewarm takes the idle engine share while no run is in flight. This is your stated direction in full; it changes the lane behaviour of every engine and needs one live lane-count check on box E first."},
    {"k":"B","t":"Floor only. Keep the fixed pools. Derive the Horizon floor from the supervisor tree and restore it after the scaler (the demo box proposal). Idle lanes keep their memory. Smallest change; safe before Krakow."},
    {"k":"C","t":"B now, A after Krakow. The floor fix ships for the demo; the idle throttle and the wider prewarm follow with a live check. [desk rec: the demo is three days out and A changes every engine pool]"}]},
  {"id":"sim-roster-vs-real-population","q":"The simulation mints at least 12 people in every place (or the people its elections need, if larger), and it never compares that number with the place's real population. What is the ceiling?","status":"open","lane":"sim",
   "detail":"Read in code 2026-09-19. IdentityStage::run sizes a place at max(rosterSize, the dial sample, the election top-up); rosterSize is max(12, the sum of seats + 1 over the place's own races). The dial sample DOES read the real population (ceil(population x dial / 100), at most 5,000 a leaf). The minimum does not: the result is the LARGER of the two, and nothing caps it at the real population. This base minimum applies with the override checkbox on OR off (the checkbox governs only the election-time top-up for a parent whose bound-up roster is short). Measured on box E, the same planet dataset as the demo (903,500 leaves): 17,233 leaves have zero population and 14,924 have 1 to 11 people, and each of them gets at least 12 simulated residents. At the 0.1 % dial the sample alone is 8,727,621 people; with the 12-person minimum it is at least 16,911,285, because 831,749 leaves (92 %) have a sample under 12. Measured row sizes on box E (2.7M simulated people): about 2.6 to 2.8 KB a person across users, residency rows and the wallet, so the identities phase is about 46 GB at 0.1 %, against 85 GB free on the demo box, before the election, seating and governance rows and the WAL. The only ceiling in the code is the 5,000-a-place sanity cap (the largest lawful roster is Earth, about 3,423). Separate gap: a sim item that files to review has no requeue control (no button, no command), and the run's floor option is fixed when the run is created.",
   "options":[{"k":"A","t":"Keep it. Every place gets the people its elections need, whatever its real population. The demo shows a full set of governments; the count is about 17M people at 0.1 %. [desk rec for Krakow: no engine change three days out; the disk fits with about half the margin the 8.7M figure implied]"},
    {"k":"B","t":"Ceiling at the real population. A place never mints more simulated people than it has residents. A place with fewer residents than its election needs cannot be contested: it files to review (or closes as a lawful inactive place), and the page shows the count."},
    {"k":"C","t":"B, plus zero is zero. A place with zero population mints nobody and closes done with no election, as the districting law already treats a zero-population head. Places with 1 or more residents keep the minimum."},
    {"k":"D","t":"Lower the minimum. Drop the 12-person visible sample to the election need only (seats + 1 per race). Fewer people in small places; the real population is still not consulted."}]},
  {"id":"video-library-size","q":"The Coalition video library at website quality is 54.8 GB (61 films: 17.1 GB video, 37.7 GB audio, 72 MB captions). The Step 2 download supports a subject filter and resumes. What does the fresh cloud box pull for Krakow?","status":"open","lane":"video",
   "detail":"All 61 films give every surface its assigned film (7 authored assignments plus the default introduction film). A subset cuts disk and download time on the cloud box; the player shows an honest poster for a film that is not present. The demo box disk size and the bandwidth on the day decide the cost.",
   "options":[{"k":"A","t":"All 61 films (54.8 GB). [desk rec: the picker and resume make a full pull safe; a partial pull can follow later without rework]"},
    {"k":"B","t":"The 8 assigned films only (default introduction plus the 7 surface films)."},
    {"k":"C","t":"Captions and audio for all films, masters for the 8 assigned films."},
    {"k":"D","t":"A list you name."}]},
  {"id":"video-publication-form","q":"Publishing a video (master, audio, captions, surface assignment) is built as an operator or R-23 tool that writes the media catalog and an audit entry. Should it instead be a constitutional form (a new F-EDU-003) filed through the engine like F-EDU-002 training material?","status":"open","lane":"video",
   "detail":"A form adds a FormRegistry id (the count is pinned in AuditChainSmokeTest), an engine authorize path with the demo waiver, and a public-record entry per publication. The tool path ships now with the same R-23 gate and an audit entry, and can be wrapped in a form later without changing the storage.",
   "options":[{"k":"A","t":"Keep the tool with the audit entry; add a form later if publications need a public-record act. [desk rec]"},
    {"k":"B","t":"Mint F-EDU-003 now and file every publication through the engine."}]},
  {"id":"languages-to-enable","q":"The overnight cloud pass drafted all 75 target languages (glossary-constrained, machine drafts, QA-gated). The app shows 7 today (en es ar zh-Hans hi fr pt). Which languages go live in the switcher for Krakow?","status":"open","lane":"i18n",
   "detail":"Enabling is one registry switch per language (scripts/i18n/languages.py ENABLED, then the generated registries). Every draft is marked machine and the review queue on /system/translations is open to readers of that language. The 2026-09-16 spot check graded every language (docs/audits/2026-09-16/L10N_SPOTCHECK.md): A 35, B 25, C 14. Conference nine all A or B except Portuguese and Turkish (two misleading strings each in 100). C grade: Welsh, Irish, Basque, Maltese, Lithuanian, Slovenian, Mongolian, Estonian, Pashto, Catalan, Icelandic, Bengali. An enabled language with a misleading string is a visible demo risk; a disabled language with a good draft is a missed one.",
   "options":[{"k":"A","t":"Enable all 75 now; the switcher states machine draft and the queue settles them over time."},
    {"k":"B","t":"Enable the conference six plus Polish, Italian, Turkish (9); the rest after a sampled review each. [desk rec: the demo audience is covered and each enabled language has had or gets a 100-string review first]"},
    {"k":"C","t":"Keep the 7 enabled today; everything else waits for review."},
    {"k":"D","t":"Enable a list you name."}]},
  {"id":"boardroom-page-access","q":"Accessibility sweep (W-0447): /rooms/board/{board} returns 403 to a resident who is not a seated member of that election board. Keep the boardroom call private, or render the page read-only for every resident?","status":"open","lane":"a11y",
   "detail":"The access policy (2026-09-10) says every page READS for a resident and a role gates ACTIONS, never the page (commit 253847f0: a page never 403s on a role). InstitutionRoomController::board calls BoardRoomAccess::assertMayJoin, which aborts 403 for anyone not seated on that board; InstitutionRoomTest pins that 403 as the boardroom being a private call. It is the ONE route of 152 on the signed-in roster without a pass (docs/audits/2026-09-15/A11Y_ROSTER.md; ledger storage/logs/a11y_full/FINAL_TALLY.txt). The join and floor POST endpoints stay gated under either option.",
   "options":[{"k":"A","t":"Keep the boardroom private to its seated members; record the 403 as an accepted exception in the roster and the report. [desk rec: a deliberating election board is a closed meeting, unlike a chamber or a court]"},
    {"k":"B","t":"Render the room page read-only for any signed-in resident (call transcript or a no-access notice inside the page), join and floor actions still gated; then sweep it."}]},
  {"id":"translation-first-pass-provider","q":"Conference languages (LG-1, LG-2): which provider runs the machine first pass over the 14 absent namespace catalogs and the 10,597 untranslated keys for ar, es, fr, hi, pt and zh-Hans?","status":"open","lane":"edu",
   "detail":"The 14 September languages review measured the gap with tests/js/i18nCoverage.test.mjs. scripts/i18n/translate_run.py exists and is resumable per chunk; its providers are a local NLLB-200 model (free, needs the model and a GPU or a slow CPU run on box E), Claude Haiku (needs ANTHROPIC_API_KEY and an explicit --yes-spend), or the offline stub (marks strings, never a translation). A run is a run: nothing starts without the operator's GO. Human naturalness review stays a separate register concern.",
   "options":[{"k":"A","t":"Local NLLB-200 on box E, all six locales, desk starts it on GO. [desk rec if the model is present]"},{"k":"B","t":"Claude Haiku provider with --yes-spend (operator places the key), all six locales."},{"k":"C","t":"Defer: ship the conference with English fallback for the missing namespaces; translate after."}]},
  {"id":"windows-public-deploy-policy","q":"Deployment (DP-1): is a Windows host ever a PUBLIC deployment target, so that deploy.ps1 needs the public-Matrix configuration-generation gate that deploy.sh carries?","status":"open","lane":"mesh",
   "detail":"The installer review found deploy.ps1 has no matrix:setup / bundle-check branch (deploy.sh gates at lines 452 and 456), so a Windows public deploy would fall back to the committed development Matrix secrets. Box E is the development box; the conference host is Linux. Adding the gate mirrors about 15 lines of bash plus one harness case.",
   "options":[{"k":"A","t":"Windows is development-only: record it in deploy.ps1's header and the handoff, refuse --public on Windows, close DP-1. [desk rec]"},{"k":"B","t":"Add the public gate to deploy.ps1 and the Windows configuration-failure harness case."},{"k":"C","t":"Leave as is."}]},
  {"id":"learn-disclosure-auth-pages","q":"Learn guidance: should the pre-authentication pages (Login, OperatorLogin, Register) and the bare Operator console carry the Learn drawer?","status":"open","lane":"ui",
   "detail":"The education review found these four pages mount no shell and therefore expose no Learn disclosure; every other page carries it through the legacy or V2 shell. Adding it means mounting the Learn-only command bar on four pages that have no signed-in context.",
   "options":[{"k":"A","t":"No drawer before sign-in or on the bare console; record the boundary. [desk rec]"},{"k":"B","t":"Mount the Learn-only command bar on the four pages."}]},
  {"id":"disposable-pg-on-box-e","q":"Review campaign: may the review lanes create and drop nonce-guarded disposable PostgreSQL databases on box E's postgres for the journeys that need real PostgreSQL (enactment locks, order numbering, ballot crypto, virgin-schema load)?","status":"open","lane":"review",
   "detail":"The pattern already exists in the tree and has run on box E: tests/concurrency/judicial_nomination_migration.php and tests/Integration/IsolatedLessonWorkflowTest.php create a database named cga_* / codex_* with a nonce, refuse any other name, verify the fixture identity and that public.organizations does not exist, and drop it at the end. The world database is never touched. Lanes 1 (legislature, elections, executive), 2 (judiciary) and part of 4 (schema, achievements) need it. Proceeding under the desk rec from 2026-09-14; say stop and the PG journeys pause.","options":[
    {"k":"A","t":"Allow disposable cga_* / codex_* databases on box E's existing postgres, world untouched, dropped at the end of each run. [desk rec, in use]"},
    {"k":"B","t":"Require a separate postgres instance or port for every fixture database."},
    {"k":"C","t":"SQLite only: skip every PostgreSQL-dependent journey (no real enactment, order numbering or ballot crypto coverage)."}]},
  {"id":"second-compose-project-box-e","q":"Review campaign: may a second Compose project run on box E to unblock the two-node mesh join review (and the TLS review, which Docker Desktop is unlikely to carry)?","status":"open","lane":"review",
   "detail":"Mesh join needs two app and postgres instances with distinct keys and identities; TLS needs a public overlay with certificates. The standing rule is that no second stack starts on a box without the operator's word. Until answered, both rows stay BLOCKED and only their harness scripts and assertions are prepared.","options":[
    {"k":"A","t":"Authorize a second Compose project for the mesh join review only (two app + postgres, distinct keys, plain localhost HTTP); keep TLS for a Linux host. [desk rec]"},
    {"k":"B","t":"Defer both to a Linux host or the restored cloud box."},
    {"k":"C","t":"Authorize both on box E (TLS will most likely fail on Docker Desktop)."}]},
  {"id":"benchmark-go-scope","q":"Review campaign: what simulation scope, if any, is authorized for the Setup worlds and Scale reviews on an isolated disposable database?","status":"open","lane":"review",
   "detail":"Both rows are held by the benchmark GO gate: no simulation or setup run starts without an explicit GO. A scoped sim:start --limit 3 on a five-jurisdiction synthetic tree in a disposable database writes nothing to the world but is still a run. Until answered, the fixtures and harness are written and nothing runs.","options":[
    {"k":"A","t":"Authorize one scoped run (limit 3, fixed five-jurisdiction tree) on an isolated disposable database, to exercise the verify phase and the Step 5 force path. [desk rec]"},
    {"k":"B","t":"Hold every simulation run for a dedicated benchmark window."},
    {"k":"C","t":"Authorize the 1k-tree Scale fixture as well (wants a second host)."}]},
  {"id":"video-a11y-tooling","q":"Review campaign: install browser automation (Playwright) and axe-core as dev dependencies to unblock the video decoding review, accessibility pass 2 and a rehearsal runner for D1?","status":"open","lane":"review",
   "detail":"No headless browser or axe tooling exists in package.json; three register rows and the final rehearsal runner need one. Installing means an npm dependency add and a browser download inside the Vite container. Until answered, video stays at the passing synthetic component tests and accessibility at the static pass.","options":[
    {"k":"A","t":"Add Playwright and axe-core now; one dependency add unblocks the video review, accessibility pass 2 and the D1 runner. [desk rec]"},
    {"k":"B","t":"Add Playwright only; keep accessibility at the static pass."},
    {"k":"C","t":"Defer both; ship with synthetic component and static coverage only."}]},
  {"id":"step5-readiness-guard","q":"World readiness (G1): may Step 5 finish with unresolved scopes, what happens to runs completed before the verify phase existed, and where does the exclusion acknowledgement persist?","status":"open","lane":"scale",
   "detail":"completeStep5 (SetupController 3919-3932) advances the ladder on any operator POST with no read of the run, its phase, its review residue or any artifact; the sim's 'verifying' phase has no item kinds and runs nothing (SimRun 116); the world aggregate is eight planet-wide statements and omits executives, judiciaries, board chairs, ownership structures and scenario prerequisites. The fix mints one bounded verify_scope sim item per legislature-bearing jurisdiction (status is the progress store, index-only rollups, host-derived concurrency) and the completion endpoint reads that rollup. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Block completion by default while any verify scope is in review; allow force=true that records the outstanding list into setup_completion_notes (documented exclusions, never silent); a done run with zero verify items is 'verification pending' until the bounded verify phase is run; no new table or column. [desk rec, built]"},
    {"k":"B","t":"Hard block, no force; grandfather runs completed before the verify phase as passed; a new instance_settings.setup_verification_notes column."},
    {"k":"C","t":"Advisory only, never block; auto-mint verify items on the first refused POST; a verification_runs table."}]},
  {"id":"sim-resume-cursor","q":"Simulation resume (G2): chunk sizing, where the enumeration cursor lives, and which parameters a resume trusts?","status":"open","lane":"scale",
   "detail":"sim:start --resume re-pages from OFFSET 0 and stops after the first fully pre-inserted chunk because the loop tests rows INSERTED, not rows SCANNED (SimStartCommand 288); adm-max and limit come from the CLI on resume instead of the stored run options; positions restart at 0 across the resume boundary. The Step 4 sibling already does it right (ProvisionRunControl 100-141: keyset walk, scanned and inserted returned together, durable cursor). Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Keyset walk with scanned/inserted returned together; a durable enum_cursor jsonb column on sim_runs (additive migration); a resume always reads adm_max and limit from the stored run options; the chunk size is derived from the host through HostCapacity (env-overridable) and the two sibling constants (ProvisionRunControl LEDGER_CHUNK, AutoscaleEnumeration CHUNK) are retrofitted the same way in the same build (the derive-from-host law generalized to every sibling). [desk rec, built]"},
    {"k":"B","t":"As A but keep the fixed 25000 chunk in all three places (smallest diff)."},
    {"k":"C","t":"Cursor inside sim_runs.options (no migration); CLI overrides stored options on resume; 25000 default with an env override."}]},
  {"id":"progress-polling-bounds","q":"Progress polling and backstops (G3): how are the sim world figures produced, does the co-determination backstop follow demo time, and how far is the ordering-key derive chunked?","status":"open","lane":"scale",
   "detail":"Verified unbounded reads on every poll: step4ProgressPayload runs four uncached provision_ledger and legislatures aggregates (SetupController 3973-4047), buildStep4Summary four planet counts on Step 4/6 render, jurisdictionsCounts an uncached GROUP BY on the 2-second Step 2 poll, SimSnapshot world figures eight whole-table statements with a 10-second cache and a 75-second cold miss (incl. an email LIKE scan). The autoscale snapshot warm-path (scheduler keeps the key fresh) is the correct pattern but its cold start still scans inline in the request. The worker-board backstop uses wall-clock 48 h while elections use the compressed demo clock. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"World totals from a rollup written by the pump tick (poll reads the rollup), O(1) counters on the run row replace the email LIKE scan, every remaining poll aggregate behind the scheduler-warmed snapshot pattern with no inline cold scan (stale-with-timestamp instead); the co-determination backstop reads the same demo/dev clock elections use; the ordering-key derive chunks only its geometry scan by keyset under a resumable phase marker. [desk rec, built]"},
    {"k":"B","t":"Keep the 10-second cache and accept the cold miss; wall-clock 48 h backstop; no chunking, visible progress only."},
    {"k":"C","t":"Full re-architecture of the ordering-key derive into a chunked worklist table; a separate CGA_BOARD_BACKSTOP_HOURS dial."}]},
  {"id":"join-rerun-identity","q":"Join reruns (M3): how does a rerun of the same join command know it is a rerun, how is clone re-key exposed, and what happens when the membership is departed or the key exhausted?","status":"open","lane":"mesh",
   "detail":"Verified defects: deploy.ps1 157-158 runs key:generate --force on every run (rotating APP_KEY breaks the encrypted federation private key); both deploy.sh 496-500 and deploy.ps1 174-178 run federation:init --rotate on every join rerun (a fresh identity the host never pinned); both then re-post /adopt through cluster:join, which consumes a single-use join key again. The correct resume path already exists (federation:resume-join, the browser wizard branches on isMirror()). The packaged one-liner is identical for the first run and a rerun, so a flag cannot distinguish them. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Scripts self-detect a rerun (an existing non-example APP_KEY, then federation:resume-join first and fall through to cluster:join only when no membership exists); federation:init never rotates on --join; an explicit --clone-rekey / -CloneRekey flag is the only rotate; a departed membership or exhausted key fails loud with the instruction to mint a fresh key on the host. [desk rec, built]"},
    {"k":"B","t":"A new read-only federation:state command returns JSON the scripts branch on; otherwise as A."},
    {"k":"C","t":"Keep --rotate on --join but only when no membership exists; on an exhausted key fall back to a keyless join request awaiting host approval."}]},
  {"id":"bootstrap-project-and-failures","q":"Linux bootstrap (M4): which post-deploy failures become fatal, how is directory:publish's no-authority state told from an error, and is the Windows pair fixed in the same build?","status":"open","lane":"mesh",
   "detail":"bootstrap/bootstrap.sh 145 keys its compose calls to the container PREFIX (fc), not the project deploy.sh resolved (--project, COMPOSE_PROJECT_NAME in .env, or the directory basename), so federation:init, transport:register, directory:publish and mesh:doctor can address a different, possibly empty, stack; every one of them is followed by || echo or || true and the script prints success unconditionally (168). deploy.ps1 and bootstrap.ps1 carry the same class of defect. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"bootstrap.sh reads the project deploy.sh pinned into .env and uses it everywhere; federation:init and transport:register become fatal under set -e, directory:publish stays informational only for the genuine no-authority state (a real error is fatal), and a final fatal mesh:gates is the readiness contract; the Windows pair (deploy.ps1, bootstrap.ps1) gets the same fix in the same build. [desk rec, built]"},
    {"k":"B","t":"Accumulate a failure flag across every step, attempt them all, exit non-zero with a summary; Linux only, Windows filed as a sibling item."},
    {"k":"C","t":"Only federation:init fatal; transport warnings stay warnings."}]},
  {"id":"join-async-dispatch","q":"Async join (M5): where does deploy.sh dispatch the foundation transfer, how does cluster:join treat a rerun, and is async the default?","status":"open","lane":"mesh",
   "detail":"The browser wizard already admits with sync:false and dispatches ClusterJoinJob (resumable, WithoutOverlapping, long-running queue); the CLI path deploy.sh 516 runs cluster:join inline at step 5, BEFORE the asset build and nginx, blocking the terminal for the whole seed and drain (an SSH drop kills it before seeded_at). Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"cluster:join defaults to async (dispatches the job, --sync opt-in), detects an existing mirror membership and resumes it without re-admitting; deploy.sh dispatches after the app, horizon and scheduler restart and after nginx is up, so the UI serves while the transfer runs and the worker holds the final APP_KEY. [desk rec, built]"},
    {"k":"B","t":"Keep the join at step 5 but non-blocking; keep default sync and add --async that deploy.sh passes."},
    {"k":"C","t":"Leave cluster:join admit-only and sync; deploy.sh sequences federation:resume-join separately on reruns."}]},
  {"id":"import-finalization-bounds","q":"Foundation import finalization (M6): where does the authority stamp live, how is completion verified, and what feeds the progress denominator?","status":"open","lane":"mesh",
   "detail":"After the bounded keyset drain, MirrorService 511-513 (paginated, the live default) and 458-460 (tarball) stamp authoritative_server_id on every unowned jurisdiction row in ONE planet-wide UPDATE (951k rows, one transaction); completion is a whole-table count of NULLs (465, 515); the donor's totalRows does an exact count(*) on a cold cache (FoundationServeService 270-277); the geodata pull's jurisdictionsCounts also re-scans. ETL paradigm: never one planet-wide statement. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"The stamp rides each drained page (a scoped id-range UPDATE inside the page transaction); the tarball path is marked legacy and gets a chunked keyset stamp; completion = the page ledger (rows_applied equals total) plus one index-assisted exists() probe before seeded_at; the denominator reads pg_class.reltuples (bounded catalog read); the geodata counts get the existing 8-second cache. [desk rec, built]"},
    {"k":"B","t":"Stamp at insert time inside applyPage; ledger-only completion; keep the exact count with a longer cache TTL; geodata counts left to G3."},
    {"k":"C","t":"Keep both import paths first-class with chunked stamps; add a partial index for the NULL probe; a trigger-maintained counts table for the denominator."}]},
  {"id":"interjurisdictional-doors-s2","q":"Interjurisdictional acts (S2): how do constituents consent to a union or disintermediation, how is a border settlement opened, and what does scoped history mean?","status":"open","lane":"ui",
   "detail":"Union (F-LEG-029) and disintermediation (F-LEG-030) can be PROPOSED from the UI, but the applicant referendum, the constituent consents, the encompassing consent and finalize exist only as service methods with no routes; border settlement and restoration have no routes at all; restoration's tier 3 never completes (a degenerate ternary at RestorationService 111); the four histories are hard-capped at 25 rows. No new forms and no migration are needed. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Consent reuses the generic constituent_consent chamber-vote arm (the door opens a peg-quorum vote in the constituent legislature; on close the process records the consent and finalizes itself when both meters are met) with union_processes and disintermediation_processes branches added; the border settlement is opened from the Between Governments page as a between-governments act (no chamber proposal kind); restoration gains declare, confirm, tier and complete doors; each history is a bounded 25-row cursor page with its own scoped token. [desk rec, built]"},
    {"k":"B","t":"Consent as a direct per-constituent record route (no chamber vote); border gets a new chamber proposal kind adopted by both bordering chambers; histories filtered per jurisdiction as well as paged."},
    {"k":"C","t":"Ship proposal, finalize and paging now; consent and the border door as a follow-up item."}]},
  {"id":"lesson-publication-shape","q":"Lesson management and publication (LE-2): what does F-EDU-002 persist, how is a revision tracked, and what happens under a demo session?","status":"open","lane":"ui",
   "detail":"F-EDU-002 Training Material Publication validates and refuses answer keys but writes nothing (an audit entry only); the only writer of education rows is EducationCatalogService::publish from the seed command; lesson prose comes from the generated K-2 registry by surface id; no editor page exists. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Structural publish: the handler writes the module row (title, surface, status, revision_number, published_by, published_at via one additive migration) through EducationCatalogService; prose stays in the K-2 source and generator; an R-23 editor page lists modules and files F-EDU-002; under a demo session the write is captured and reversed at session end like any other demo write (ruling C). [desk rec, built]"},
    {"k":"B","t":"DB-stored prose: a body column on education_modules read when the registry has no entry (breaks the single-source prose model); revision by audit chain only; publication blocked in demo sessions."},
    {"k":"C","t":"Full module_revisions version table and a DB prose override; publication blocked in demo sessions."}]},
  {"id":"lesson-video-association","q":"Lessons and videos (LE-3): where does the surface-to-video association live, which videos map now, and where does the player render?","status":"open","lane":"ui",
   "detail":"The multi-track player, its error and caption repairs, the 61-video catalog (config/cga/media.php from video-translate subjects.json) and the /videos library exist; nothing associates a surface or lesson with a video, the generator emits no video field, and the lesson page renders no player. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"The association is authored in the K-2 source (a video line per surface) and emitted by the generator (no DB, no form); only surfaces with a clean match get a video now, the rest show the honest poster state and the /videos chip; the player renders on the lesson page, the Learn flyout deep-links the assigned video. [desk rec, built]"},
    {"k":"B","t":"An education_modules.video_id column (additive migration) seeded per module; every surface mapped to the closest existing marketing video now; player inline in the Learn flyout on every surface."},
    {"k":"C","t":"Produce the 20 missing WoS lesson videos through the video pipeline first, then map; player on the lesson page only."}]},
  {"id":"achievement-wiring-scope","q":"Achievements (AC-1): how are state-based awards delivered, do demo sessions earn awards, and is the jurisdiction/system milestone plane in scope now?","status":"open","lane":"ui",
   "detail":"AchievementService is the single idempotent writer (audit seal + row in one transaction) but only two of 126 catalog keys have a live call site (ACH-EDU-001 and the tour arcs); awardSubject and awardState have no callers. Under demo ruling C every demo write is captured and voided at session end, so a demo award would ride that path. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Personal ACH-* keys only this pass: subject awards at their action sites (engine handlers) and an idempotent sweep command for state awards read from the fact tables (seats, residency, ballots), plus write-site calls where the seat is minted; demo awards are captured and voided like any other demo write; the jurisdiction/system milestone plane is a tracked follow-up. [desk rec, built]"},
    {"k":"B","t":"As A but suppress awards entirely under a demo session (a demo user never earns)."},
    {"k":"C","t":"Include the jurisdiction/system milestone plane now (a PublicRecordService milestone publish path) and state awards only by write-site calls, no sweep."}]},
  {"id":"org-membership-agent-rules","q":"Organization membership review and agent reassignment (IO-4): who may be named the new agent, may a declined applicant re-apply, and does the incoming agent consent?","status":"open","lane":"ui",
   "detail":"The engine already carries accept_member, decline_member and reassign_agent as F-ORG-001 actions (OrganizationProfileManagement 78-82) with the two-layer R-23 gate; only routes, the pending-applications page data and the controls are missing. Today the handler lets the agent name any registered user, a declined applicant can file a fresh application, and the transfer needs no consent from the incoming agent. Built 2026-09-13 under the desk rec (no new form, no migration).","options":[
    {"k":"A","t":"Keep the built engine behaviour: any registered user may be named agent; declined is terminal for that row and a fresh application is allowed; the transfer is unilateral. [desk rec, built]"},
    {"k":"B","t":"Restrict the new agent to a resident of the organization's jurisdiction (R-01) and add a two-step consent (offer, accept) mirroring the contract co-sign gate."},
    {"k":"C","t":"Restrict the new agent to an existing active member or worker; add a cooldown before a declined applicant may re-apply."}]},
  {"id":"cgc-governor-removal-shape","q":"CGC governor removal (IO-7): reuse F-EXE-003 with dual-owner routing through the overseeing executive and the creating legislature, or mint a separate CGC removal form?","status":"open","lane":"ui",
   "detail":"Department governor removal exists (BoardGovernorService requestRemoval 357-421 / resolveRemovalVote 424-503, ordinary majority of the legislature). The CGC path is missing: the requester should be the seated principal of overseen_by_executive_id and the consent vote sits in created_by_legislature_id, matching nominateCgc. resolveRemovalVote also omits the board composition refresh after a removal. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"One owner-neutral service path (requestRemoval / resolveRemovalVote resolve the body from the board's owner), F-EXE-003 reused with dual-owner handler routing like F-EXE-001; the overseeing executive initiates, the creating legislature consents by ordinary majority; composition refresh added on adoption. [desk rec, built]"},
    {"k":"B","t":"A separate requestRemovalCgc branch and a new F-ORG form for CGC removal (raises the exact form-count pin), department path untouched."},
    {"k":"C","t":"As A, but the creating legislature must co-initiate the removal (two-body initiation)."}]},
  {"id":"org-staff-delegation-model","q":"Scoped organization staff delegation (IO-5): a dedicated delegation form, which task buckets, and do grants survive an agent reassignment?","status":"open","lane":"ui",
   "detail":"Organization authority is binary today: one agent_user_id derives R-23, membership derives R-24, and four separate gates check agent_user_id (profile handler, market participation, labor board, org economy). A delegation layer needs a grant table (additive migration), a derived delegate role that confers no constitutional office, a single mayPerform check every gate routes through, and grant/revoke controls; reassign_agent and grant/revoke themselves must never be delegable. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"New form F-ORG-011 Staff Delegation (grant and revoke as audited acts; pin rises deliberately); coarse task buckets profile, membership, contracts, documents, hiring, shares; grants persist across an agent reassignment and the new agent sees and can revoke them. [desk rec, built]"},
    {"k":"B","t":"Fold grant_task / revoke_task into F-ORG-001 (no new form); one key per action (finest control); auto-revoke every grant when the agent changes."},
    {"k":"C","t":"No form, service-only writes; two tiers (read configuration vs act); grants flagged orphaned until the new agent confirms each."}]},
  {"id":"challenge-tracker-controls","q":"Constitutional challenges (IO-3): expose the four existing handlers (finding F-JDG-004, recommendation F-JDG-005, override F-LEG-035, direct remedy F-JDG-006) on the tracker, and should the override be emergency-protected?","status":"open","lane":"ui",
   "detail":"All four handlers exist and are registered; only routes and controls are missing (the tracker renders read-only cards). Path 3 already auto-fires by clock CLK-11. F-LEG-035 is the only Art. IV sec. 5 form not in EMERGENCY_PROTECTED_FORMS (ConstitutionalValidator 362), so an active emergency can pause an override proposal but not a filing, finding or remedy. Path 1 (a remedial bill) has no affordance that sets bills.targets_challenge_id. Built 2026-09-13 under the desk rec; the emergency-protection question is a constitutional call left untouched.","options":[
    {"k":"A","t":"Add POST routes and controls for all four handlers on the tracker (each enabled only in its lawful state, the remedy button only once both windows closed), plus a 'Propose amendment bill' link that prefills targets_challenge_id; leave the emergency list as it is. [desk rec, built]"},
    {"k":"B","t":"As A, and add F-LEG-035 to EMERGENCY_PROTECTED_FORMS so an emergency can never pause an override (constitutional change)."},
    {"k":"C","t":"Controls for finding, recommendation and override only; Path 3 stays clock-fired with no button; Path 1 stays CLI-only for the demo."}]},
  {"id":"appeals-workflow-rules","q":"Appeals (IO-2): are criminal verdicts appealable, where do appeal outcomes live, and who files the appeal?","status":"open","lane":"ui",
   "detail":"The schema already carries cases.appeal_of_case_id and the status 'appealed' (edges decided/sentenced -> appealed in CaseService 39-40), but no form, route, control or outcome vocabulary exists. The constitution has no word 'appeal'; Art. II sec. 8 says a criminal prosecution can never be repeated and 'all other Judgements can be overturned only by proven contradictions in law and errors found in the cases'. ConstitutionalValidator 1349-1352 already reads that as: non-criminal verdicts can be vacated via the appeal path, a criminal one is final. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Criminal verdicts are final (appeal path refuses kind=criminal, citing Art. II sec. 8); the appeal is a NEW case row linked by appeal_of_case_id, heard by the parent judiciary (or the same court en banc when there is no parent); its outcome (affirm, reverse, remand) is recorded as the appeal case's opinion (no migration); a party to the original case files it, like a case filing (F-IND). [desk rec, built]"},
    {"k":"B","t":"Criminal verdicts appealable on error but only to vacate or acquit, never a new trial; otherwise as A."},
    {"k":"C","t":"As A, but outcomes get their own appeal_reviews table (additive migration) and an advocate may file on a party's behalf."}]},
  {"id":"case-lifecycle-controls-shape","q":"Court case lifecycle (IO-1): are hearing, deliberation and dismissal orders constitutional FORMS (engine, training gate, catalog) or bare controller transitions, and how hard are the panel checks on a verdict?","status":"open","lane":"ui",
   "detail":"Today a paneled case cannot reach a hearing, deliberation or verdict from any page: the three transitions exist only in CaseService (advanceToHearing 218, enterDeliberation 229, recordVerdict 252) and are called only by the Phase E demo command. Every other judge act (acceptance F-JDG-001, jury order F-JDG-002, opinion F-JDG-003, sentencing F-JDG-009, warrant F-JDG-010) is a form with the judiciary training gate. Two explicit design notes say the VERDICT is a CaseService transition, not a form. recordVerdict checks the actor is a seated judge of the court, not a member of THIS case's panel, and does not check that the recorded panel vote carries the outcome. Built 2026-09-13 under the desk rec.","options":[
    {"k":"A","t":"Hearing, deliberation, dismissal and motion/evidence rulings become F-JDG-011..014 forms (engine, catalog, training gate, surfaces, Learn copy; the exact form-count pin rises deliberately); the verdict stays a transition behind a judge-only route; the verdict actor must sit on the case panel, a panel verdict must record for+against equal to the panel size with the outcome carried by the majority, a jury verdict must record unanimity; the case row is locked for the write. [desk rec, built]"},
    {"k":"B","t":"All of it as bare controller transitions (no new forms, pin untouched, no training gate on these acts); same panel and vote checks."},
    {"k":"C","t":"Forms for hearing and deliberation only; dismissal and rulings deferred to a later item; panel membership enforced, vote fields stay advisory."}]},
  {"id":"individual-endorsement-rules","q":"Individual endorsements (EO-5): when may a resident endorse or withdraw, may they re-endorse after withdrawing, and is the record private by default?","status":"open","lane":"ui",
   "detail":"The punch list item EO-5 adds the first individual (person-to-candidate) endorsement controls; the writer Endorsement::recordFor existed (B6) but enforced nothing. The org path (F-ORG-002) binds only to candidacy standing; candidacy withdrawal binds to CLK-21 (the finalist cutoff); the endorsements table comment says an endorsement can be withdrawn before voting opens; the schema default for is_public is false and org endorsements are forced public. Built 2026-09-13 under the desk rec below (F-IND-025 endorse, F-IND-026 withdraw): change the ruling and the handler gates change, nothing else.","options":[
    {"k":"A","t":"Window: endorse and withdraw while the candidacy stands (registered..finalist) AND voting has not opened; re-endorse after withdraw allowed (one row toggled); private by default, opt in to public. [desk rec, built]"},
    {"k":"B","t":"Window: mirror the org grant exactly, candidacy standing only (endorse and withdraw even after voting opened); re-endorse allowed; private by default."},
    {"k":"C","t":"Window: bind to CLK-21 like candidacy withdrawal (nothing after the finalist cutoff); once withdrawn, locked (no re-endorse); public by default, opt out to private."}]},
  {"id":"conference-navigation-iteration","q":"How should attendees find places, maps and civic roles?","status":"resolved","lane":"ui",
   "detail":"Operator approved Astra's inventory-led consolidation on 2026-09-12: six everyday destinations (Today, Places, Community, Work & trade, Learn, My profile); host/developer tools separate; preserve all jurisdiction levels and make legislative maps prominent. Role workspaces are open to observation, with court/chamber/committee/board seating arrangements and public display names. The existing instant-residency beta configuration remains the timing mechanism. See docs/audits/2026-09-12/ITERATION.md for implementation and tested limits."},
  {"id":"jurisdiction-nav-flush-tools","q":"Jurisdiction navigation: how do the full-bleed tool pages (map viewer, districts mapper, panels) carry the place's tools?","status":"open","lane":"ui",
  "detail":"Design session 2026-09-10 (3 designers, 2 judges) chose ONE CONTEXT BAR: the header chain shows the place you are viewing on every place and institution page (built: JurisdictionContext, a1a23600..HEAD), and a JurisdictionRail carries the general jurisdiction tools on document pages (built on the place page). The open fork is the three flush tool pages, which keep their own left sidebar (the mapper's). Both judges warned against adding a rail column to the shell grid (a phantom grid column once left-pinned the app, components-v2.css:1146-1152). The routing boundary is settled by the panel: /legislatures/{id}/... routes stay; context rides the shared prop.","options":[
   {"k":"A","t":"Tools block at the TOP of each tool's own sidebar (same list, same component in a compact variant) — one source, no second sidebar, the mapper's scope trail stays beneath it as the in-map axis. [desk rec] Stage 2 of the panel's plan."},
   {"k":"B","t":"A slim PlaceTabs strip above the split (Overview · Map · Districts · Panels · Government · Elections) so the three tools read as tabs of one tool, plus A. Stage 3; more surface."},
   {"k":"C","t":"Header chain only on the tool pages (they are already reachable from the rail); the mapper sidebar keeps its own cross-nav links as today."}]},
  {"id":"demo-mode-write-isolation","q":"Demo mode: how are a user's go-through-the-motions actions kept from persisting beyond their session?","status":"resolved","lane":"demo",
  "detail":"Your ruling 2026-09-10: in demo mode a user goes through the motions and the actions do not persist beyond their session. The code has ONE seam for action gates: ConstitutionalEngine::file() -> authorize() (app/Domain/Engine/ConstitutionalEngine.php:107, 216-240) enforces each form's requiredRoles() and appends the audit entry in the same transaction (:160, :174). The audit log is a hash chain, hash(n) = sha256(hash(n-1) || payload) with one head (app/Services/AuditService.php:15, :254), so a row that enters it can never be removed without breaking every later hash. That fixes the shape: demo actions must NOT enter the permanent chain. The teardown pattern already exists: SimRunControl::revert deletes a run's provenance-scoped rows in bounded committed chunks (app/Services/Demo/SimRunControl.php:253). Session end = POST /logout (AuthenticatedSessionController::destroy) plus a sweep for expired sessions.","options":[
   {"k":"A","t":"Session-tagged writes + purge. In demo mode authorize() lets the actor through as if holding the role; every row the filing writes carries demo_session_id; the audit entry goes to a separate demo_audit_log (off the permanent chain); a purge deletes the session's rows in FK-safe chunks at logout and on session expiry (the SimRunControl::revert pattern). Downstream effects are real inside the session (a bill appears, a vote tallies). [desk rec]"},
   {"k":"B","t":"Client-side only. Demo actions never write: the page shows the result optimistically and nothing reaches the server. Cheapest; no downstream effects (a filed bill does not appear on the chamber page)."},
   {"k":"C","t":"Real writes, compensating purge. Demo actions enter the real tables AND the permanent audit chain, tagged; at session end a compensating void entry is appended per action. The chain stays valid but the permanent record carries every demo action forever."},
   {"k":"D","t":"Something else; describe it in the notes."}]},
  {"id":"demo-mode-identity","q":"What IS demo mode on a box: the instance's class, or a per-session toggle a user can switch on?","status":"resolved","lane":"demo",
  "detail":"Two axes exist today on instance_settings: game_mode ('production' | 'sandbox', the dev-toolbox gate, app/Support/GameMode.php) and instance_class ('production' | 'scale_demo', the federation class). Your plan names two boxes: demo.worldofstatecraft.org (the read-only simulation) and beta.worldofstatecraft.org (the writable instance where attendees make accounts). The read-everywhere ruling applies to BOTH; the go-through-the-motions ruling needs a switch that says which requests are demo.","options":[
   {"k":"A","t":"Box-level: demo mode = instance_class 'scale_demo' (the demo box). Every action on that box is a demo action; the beta box writes for real. One switch, no per-user state. [desk rec]"},
   {"k":"B","t":"Per-session toggle on any box: a user turns on 'Try it' and their actions become demo actions until they turn it off or log out; the beta box gets it too."},
   {"k":"C","t":"Both: box-level on the demo box, and the per-session toggle available on the beta box for attendees who want to rehearse before acting for real."},
   {"k":"D","t":"Something else; describe it in the notes."}]},
  {"id":"demo-residency-window","q":"Beta demo: the 30-day residency confirmation blocks attendees from acting during the conference. Which relief?","status":"resolved","lane":"demo",
  "detail":"Your heads-up (via the cloud lane, 2026-09-08): you are steering the beta toward a hybrid demo mode and flagged the 30-day residency ping as a problem for the demo. residency_confirmation_days is an AMENDABLE setting (default 30, constitutional_settings, per jurisdiction); the Art. I right itself (residency is the only requirement) is not touched by any option. The Kraków window is 21 to 23 September.","options":[
   {"k":"A","t":"Shorten residency_confirmation_days on the beta box only (a setting change through the normal amend path, e.g. 1 day), so attendees confirm and act within the conference."},
   {"k":"B","t":"Hybrid demo mode: attendee accounts are seeded as pre-confirmed residents of a demo jurisdiction at registration; the 30-day rule stays for every other place."},
   {"k":"C","t":"Keep 30 days; attendees observe and the simulated population does the acting (read-only for people, live for the sim)."},
   {"k":"D","t":"Something else; describe it in the notes."}]},
 {"id":"bench-scaling-law","q":"Court bench size: keep the three population bands (5, 7, 9 judges) or tie the bench to a continuous formula?","status":"open","lane":"3",
  "detail":"Not blocking the demo. Today the bench (judicial seats on a jurisdiction's one court) starts at 5 below 250,000 people, 7 from 250,000, 9 from 10,000,000; a court with constituents grows past that as judges per constituent x constituents; a leaf court stays at the floor unless its chamber votes a bigger bench. The constitution fixes the floor of 5 and no ceiling; the bands are a policy dial (InstitutionScaleService), pinned by test. Case panels are 3, 5 or the whole court regardless of bench size. Your note expects the bench to scale with population like the seat law.","options":[
   {"k":"A","t":"Keep the bands for the conference; revisit after. [desk rec]"},
   {"k":"B","t":"Tie the bench to the legislature: bench = max(5, next odd number at or above seats / 10) (Earth 1,999 seats gives 201; a 10-seat council gives 5)."},
   {"k":"C","t":"Tie the bench to population with its own cube-root style law and a floor of 5."}]},
 {"id":"europe-node-identity","q":"The Europe node behind demo.worldofstatecraft.org: a mirror of the Azure build box, or a sovereign restore from its export bundle?","status":"open","lane":"00",
  "detail":"Your plan (2026-09-05): build the world on the Azure box at 96 cores, scale it down, then mesh it to a node hosted in Europe. Two ways exist in code. A mirror joins the Azure box's mesh and copies its state; the Azure box stays the authority and must stay online for the whole conference. A sovereign restore loads the Azure box's full export bundle onto the Europe node, which becomes the authority; the Azure box can then scale to zero. The export panel on Step 4 and the import panel on Step 0 exist; the mirror join exists on the join fork.","options":[
   {"k":"A","t":"Sovereign restore on the Europe node; it is the authority for the conference; the Azure box is the backup. [desk rec]"},
   {"k":"B","t":"Mirror join; the Azure box stays authoritative and online 21 to 23 September."},
   {"k":"C","t":"Mirror for the conference, then flip authority to the Europe node after."}]},
 {"id":"seat-mint-owner","q":"Seat minting at scale: which engine creates the elections and races for 940,327 legislatures?","status":"open","lane":"3",
  "detail":"Seats exist only as integers on legislatures, districts and panels. Elections and races are created by ElectionLifecycleService::scheduleGeneral (per legislature), by the F-ELB-001 handler, and by openSuccessor at certification. None has a chunked caller. The sim's ElectionStage calls scheduleGeneral per jurisdiction item and needs an active board per jurisdiction; it runs only on a sandbox or scale_demo world. A live mesh has no sim, so it needs a non-sim caller. Members are created only at F-ELB-004 certification, and a legislature flips forming → active only there.","options":[
   {"k":"A","t":"A Step 4 lane calls scheduleGeneral per legislature after the boards land. Works in every game mode. Needed for the live mesh."},
   {"k":"B","t":"The sim's election phase mints them (exists today). Sandbox only. Seats depend on a sim run."},
   {"k":"C","t":"B for the conference demo now; A built after the conference for the live mesh. [desk rec]"}]},
 {"id":"zero-seat-chambers","q":"Zero-seat chambers and zero-seat districts: what does the seat-minting lane do with them?","status":"open","lane":"3",
  "detail":"17,250 legislatures hold type_a_seats 0 (zero population, Class D). scheduleGeneral creates the elections row before racePlan runs and keeps the row when the plan is fully blocked, so a mass caller leaves an orphan 'scheduled' election per zero-seat chamber; the F-ELB-001 engine path throws and rolls back instead. Nine ACTIVE maps carry one district with seats = 0 (a zero-population bin under the sub-2 rule); racePlan blocks the whole Type A half of those nine legislatures (type_a 10 to 78).","options":[
   {"k":"A","t":"Skip every zero-seat chamber (no election row). File the nine maps for redraw so the zero-seat bin is absorbed; those nine elect after the redraw. [desk rec]"},
   {"k":"B","t":"Skip zero-seat chambers. Leave the nine maps as they are; those nine legislatures elect nothing for the demo."},
   {"k":"C","t":"Read the nine bins first (population, geometry) and rule after the read."}]},
 {"id":"bench-and-quorum-law","q":"Judges per court and the stored quorum number: one rule for every path that creates them?","status":"open","lane":"3",
  "detail":"OPERATOR NOTE 2026-09-05: 'I need a deeper understanding of this and why this question is important.' RESTATED. Bench = the number of judges on a court. The constitution sets a minimum of 5 judges and no maximum. Two code paths create courts. The mass path (Step 4 provisioning, the one that runs at scale) gives 5, 7 or 9 judges by population band (below 250,000: 5; 250,000 and above: 7; 10,000,000 and above: 9). The single-jurisdiction path (the Activate button, jurisdiction:activate) gives 5 to every court. The same jurisdiction gets a different number of judges depending on which path reaches it first. Quorum = the minimum number of members present for a legislature to act; the constitution says a majority of all serving members. At vote time the code computes quorum from the serving members and does not read any stored number. At creation time, seven code paths also store a quorum number on the legislature row: two cap it at the seat count, five do not (a zero-seat chamber shows quorum 3). That stored number appears on legislature pages and in the ledger. The two sets of rules exist because the single-jurisdiction path was written in an earlier phase and the mass path later, and nobody unified them. Why it matters for the demo: two neighbouring places of the same size show a 5-judge court and a 7-judge court; legislature pages show quorum values that disagree with the rule the votes use. The seat floor for the cube-root sizing has the same split: a constant 5 in one path, the planet row in another, the jurisdiction's own row in the rest (every row holds 5 today, so no divergence yet).","options":[
   {"k":"A","t":"One rule everywhere: judges 5/7/9 by population band; stored quorum capped at the seat count; seat floor from the jurisdiction's own row. [desk rec]"},
   {"k":"B","t":"One rule everywhere: judges 5 for every court; stored quorum capped; seat floor from the own row."},
   {"k":"C","t":"Leave the two sets of rules; document them."}]},
 {"id":"sub-institutions-path","q":"Committees and departments for the demo: which path delivers them by 09-18? (Ruling scale-committees B, eager, stands.)","status":"open","lane":"3",
  "detail":"The provisioning steps are executives, judiciaries, election_boards, board_members, social_spaces. Committees K(S) and departments D(P) are sim vote targets: GovernanceStage files F-LEG-009 and F-LEG-016 and every seated member casts a vote. No provisioning step writes them. Boards of governors and rooms have no mass path either (the nightly social-structure sweep touches active legislatures only).","options":[
   {"k":"A","t":"The sim's governance phase produces them through real votes after seating (exists today). [desk rec]"},
   {"k":"B","t":"A Step 4 lane files F-LEG-009 and F-LEG-016 as system acts without a chamber vote. Needs an engine change."},
   {"k":"C","t":"Defer committees and departments past the conference."}]},
 {"id":"sim-scope-for-demo","q":"What does the demo simulation run cover before 09-18?","status":"open","lane":"4",
  "detail":"Every constitutional filing appends under one global advisory lock at about 28.6 appends per second (code comment). Seating alone is one F-ELB-004 per election: 940,327 chambers ≈ 9 hours of lock time. Governance adds K(S) + 1 + D(P) filings and one cast per seated member per vote; judiciary adds 1 + 2 per seat. A planet run is days, not hours, and no baseline exists. Jurisdictions by level: 1 / 232 / 3,238 / 49,263 / 104,020 / 83,860 / 699,711 (adm 0 to 6). The sim needs the worker heartbeat and the resume fix before a long run is trustworthy.","options":[
   {"k":"A","t":"One measured pilot first (one country, all stages), then choose the scope from the measured rate. [desk rec]"},
   {"k":"B","t":"Full planet, all stages, start when Step 4 lands, accept a multi-day run."},
   {"k":"C","t":"adm 0 to 3 only (52,734 jurisdictions), all stages; deeper levels as time allows."},
   {"k":"D","t":"The N largest jurisdictions by population (--limit), all stages."}]},
 {"id":"sim-revert-scope","q":"Roll back the simulation: how deep should the Step 5 rollback go?","status":"open","lane":"sim",
  "detail":"OPERATOR QUESTION 2026-09-06: how do Steps 2, 3, 4 handle rollback? THE PATTERN: each step's rollback deletes THAT step's own produced output and keeps every layer beneath it, chunked (the ETL rule), refusing a live run unless forced, scoped by provenance. Step 2 Fresh drops the whole world (geodata run tables TRUNCATE CASCADE, then jurisdictions chunked deepest-first, residencies, pings, settings), gated to refuse if real court filings exist. Step 3 autoscale:revert deletes drawn output (districts, memberships, subdivisions) and keeps the facts (legislatures, ledger reset to pending, map containers flipped active to draft not deleted, accepted maps). Step 4 provision revert deletes the run's product (elections, races, timers, system-act committees, departments with boards and seats and charter laws, zero-balance treasuries; --shells also executives, courts, boards, spaces) and keeps maps and jurisdictions. So Step 5's product is the POPULATION layer: people (sim-%@demo.invalid), cohorts, candidacies, ballots, tabulations, seated members, civic records. What is BUILT today is only the bookkeeping part (sim:revert clears the run worklist + leases so a fresh run re-enumerates; the produced world stays). To match 2/3/4, Step 5 needs the full population teardown: delete the sim's people and every FK-dependent row in FK-safe chunks (the same problem Step 2 already solved for jurisdictions), un-certify the elections seating advanced, and stop before Step 4's institutions. The ~40 RESTRICT foreign keys make it a real build, but the chunked-provenance-scoped template exists in Step 2.","options":[
   {"k":"B","t":"Build the full app-level population teardown, matching Steps 2/3/4: delete the sim's people and every FK-dependent row in FK-safe chunks scoped by the sim provenance, un-certify the touched elections, leave Step 4's institutions and maps. The bookkeeping reset already built stays as its first step. [desk rec]"},
   {"k":"A","t":"Keep only the safe bookkeeping reset (built). A clean slate comes from a box-level snapshot restore, not an app cascade. Inconsistent with how 2/3/4 roll back."},
   {"k":"C","t":"No app rollback of the product. 'Roll back' means restore the post-Step-4 box image with the existing box tooling."}]},
 {"id":"read-only-lock","q":"Read-only lock for the demo mesh: what does the lock refuse, and where is it enforced?","status":"open","lane":"demo",
  "detail":"Your words: once the scaled demo mesh is proven, lock it to read only; the read-only view is public and walkable. No such flag exists. Writes enter through the ConstitutionalEngine (every form), through non-form endpoints (residency pings, registration, orgs), and through the pumps and clocks (the sim, elections advancing).","options":[
   {"k":"A","t":"A new instance flag. The engine refuses every filing; every write endpoint returns 423; registration closes; the sim and clock pumps pause. Reads and walking stay open. Operator toggles it. [desk rec]"},
   {"k":"B","t":"Close registration and pause the pumps only; the engine stays open for existing accounts."},
   {"k":"C","t":"Enforce at PostgreSQL with a read-only role (breaks sessions, queues and caches; not recommended)."}]},
 {"id":"public-walk","q":"Public walk on the demo mesh: which surfaces open to a guest?","status":"open","lane":"demo",
  "detail":"After setup completes, the setup redirect lifts. Most read routes (jurisdictions, legislatures, federation, elections views) are public today; /simworld and /building sit inside auth groups; the operator console and dev tools stay gated. A guest can register on /register unless registration is closed.","options":[
   {"k":"A","t":"Every read surface public, including the sim console as a read-only view; all writes refuse under the lock. [desk rec]"},
   {"k":"B","t":"Public = the viewer, legislatures, elections and institution pages; the sim console and the build page stay behind login."},
   {"k":"C","t":"Everything requires an account."}]},
 {"id":"demo-mesh-host","q":"Where does the demo mesh run for the conference?","status":"open","lane":"00",
  "detail":"Box E holds the world (940,327 legislatures, 940,315 maps, 36,810 panel maps). The WoS Azure box (project wos, D8als_v7, 10 vCPU) is the cloud target. Memory records the open identity question for Poland access: mirror versus sovereign restore. A mirror keeps box E authoritative and online for the whole conference; a sovereign restore makes WoS the authority and box E a backup.","options":[
   {"k":"A","t":"Sovereign restore on WoS from a full export bundle of box E; WoS is the authority; box E is the backup. [desk rec]"},
   {"k":"B","t":"WoS joins as a mirror of box E; box E stays authoritative and must stay online 21–23 Sep."},
   {"k":"C","t":"Serve from box E only through a tunnel."}]},
 {"id":"node-mail-server","q":"Which mail server does a node install?","status":"open","lane":"ui",
  "detail":"A node needs its own mail for addresses. Stalwart is one small program. Postfix with Dovecot is the proven set of parts. Mailcow is a full bundle that needs about 4 GB of memory. See docs/architecture/PACKAGES_AND_CREDENTIALS.md.","options":[
   {"k":"A","t":"Stalwart. [desk rec]"},
   {"k":"B","t":"Postfix with Dovecot and Rspamd."},
   {"k":"C","t":"Mailcow."}]},
 {"id":"node-registration-default","q":"Who may make an account on a new node?","status":"open","lane":"ui",
  "detail":"Today anyone who reaches the address can register. The node rulings say the operator onboards each person. The demo box stays open either way. Plan: docs/architecture/PACKAGES_AND_CREDENTIALS.md and the security sweep of 2026-12-12.","options":[
   {"k":"A","t":"Invite only. The operator or a member sends an invite. [desk rec]"},
   {"k":"B","t":"Open. Anyone can register."},
   {"k":"C","t":"Closed. Only the operator creates accounts."}]},
 {"id":"credential-key-custody","q":"Who holds the key that opens a stored credential?","status":"open","lane":"ui",
  "detail":"A connection must refresh itself and run for a grantee while the owner is away. That needs a key the node can use. A key that only the owner's passphrase opens is stronger against a stolen box, but every background use stops until the owner signs in.","options":[
   {"k":"A","t":"The node holds the keys, one per owner, wrapped by the node key. Background use works. [desk rec]"},
   {"k":"B","t":"Only the owner's passphrase opens it. No background use."},
   {"k":"C","t":"The owner chooses per credential."}]},
 {"id":"org-credential-granting","q":"Who may grant the use of a credential that an organization or household owns?","status":"open","lane":"ui",
  "detail":"The organization module has one agent and delegable task buckets (org_staff_grants). A vote per grant is possible but slow for a family.","options":[
   {"k":"A","t":"The agent, plus members who hold a delegable 'manage credentials' task. [desk rec]"},
   {"k":"B","t":"The agent only."},
   {"k":"C","t":"A vote of the body for each grant."}]},
 {"id":"second-factor-scope","q":"When is a second factor (authenticator app or passkey) required?","status":"open","lane":"ui",
  "detail":"No second factor exists today. Requiring it at every sign-in is strongest. Requiring it only for sensitive acts keeps a TV and voice use simple.","options":[
   {"k":"A","t":"Only to reveal a secret, create a grant or transfer a credential. Optional at sign-in. [desk rec]"},
   {"k":"B","t":"At every sign-in for everyone."},
   {"k":"C","t":"Each person chooses."}]},
 {"id":"household-visibility","q":"How visible is a household organization?","status":"open","lane":"ui",
  "detail":"Household is ruled to be an organization type. Organization registration (F-IND-012) today publishes a public record entry, lists the organization in the public registry, and gives it a public detail page. The standing access policy says every page is readable by everyone. A household holds private family data. The type is not built until this is ruled.",
  "options":[{"k":"A","t":"Private. No public record entry, not in the registry, detail page for members only. [desk rec]"},
             {"k":"B","t":"Name is public (record entry and registry row). Members and contents are for members only."},
             {"k":"C","t":"Same as every other organization. Fully public."}]},
 {"id":"wizard-ladder","q":"Wizard ladder: Steps 0 to 6 as your diagram, or fold the new work into the existing five steps?","status":"open","lane":"ui",
  "detail":"Today: 0 Cosmic Address, 1 Constitutional Defaults, 2 Map Data, 3 Build Districts, 4 Confirm and Seat Institutions. The route accepts n in 0 to 4 and the stepper renders five steps. The counter convention is 'n done, next is n'; Step 4 already writes 5. Your diagram: Step 4 Scale Up (optional), Step 5 Simulate (optional, sandbox), Step 6 Confirm and Close.","options":[
   {"k":"A","t":"Steps 0 to 6 as the diagram. Route range and stepper extend; the counter convention stays. [desk rec]"},
   {"k":"B","t":"Keep 0 to 4. Scale Up and Simulate become sections on the Step 3 page; Step 4 stays Confirm."}]},
 {"id":"done-flip-vs-pages","q":"Who starts Steps 4 and 5: the map run's done flip, or the wizard pages?","status":"open","lane":"ui",
  "detail":"Today eager acceptance starts the map run and the run's done flip dispatches provisioning and (with the simulate flag) the sim, with no wizard surface for either. The Step 4 page then re-dispatches provisioning only. The two pages must either observe an automatic chain or trigger the work themselves.","options":[
   {"k":"A","t":"The pages trigger: Step 4 'Scale institutions? yes/no', Step 5 'Simulate data? yes/no'. The done flip only refreshes the map quality statistics. Eager acceptance ends at maps. [desk rec]"},
   {"k":"B","t":"Acceptance triggers the whole chain as today; the pages observe and offer halt/resume only."}]},
 {"id":"boot-prewarm","q":"Boot-time prewarm: keep the planet raster and geojson warm on every horizon restart?","status":"open","lane":"00",
  "detail":"docker/php/entrypoint.sh queues rasters:prewarm z0-12 and geojson:prewarm on every fc_horizon container start. The deploy recipe is docker restart fc_horizon. Both ride the long lane (retry_after 14400 s, tries 1); 139 of the 343 failed rows are these jobs. They compete with provisioning and the sim for the box.","options":[
   {"k":"A","t":"Gate on a per-dataset sentinel: warm once after ingest, never on restart. [desk rec]"},
   {"k":"B","t":"Remove from the entrypoint; run by CLI when wanted."},
   {"k":"C","t":"Keep as is."}]},
 {"id":"default-queue-sweeps","q":"Clock sweeps on the default queue: move them to the long lane?","status":"open","lane":"00",
  "detail":"EvaluateClocksJob runs every minute on the default queue (tries 1, timeout 60), fires up to 500 timers, and dispatches the residency, critical-population and petition sweeps onto the same lane; SnapshotWorldStatsJob runs nightly there. Nine timeout rows exist with zero timers armed. Founding elections armed by Step 4 are advanced by this engine.","options":[
   {"k":"A","t":"Long lane, chunked, own timeout per job. [desk rec]"},
   {"k":"B","t":"Raise supervisor-1's timeout for the whole default queue."},
   {"k":"C","t":"Keep as is."}]},
 {"id":"dup-legislatures","q":"Two jurisdictions each hold two identical legislature rows: delete the duplicate row?","status":"open","lane":"1",
  "detail":"OPERATOR NOTE 2026-09-05: provisional answer B with 'I dont know what you mean. Are you referring to the Type A map and Type B maps?' RESTATED. Not Type A and Type B: one legislature row holds both chambers (the columns type_a_seats and type_b_seats). This is two ROWS in the legislatures table for the same jurisdiction. Box read 2026-09-05: two jurisdictions are affected; each has two rows created in the same second (2026-08-29 16:05:47) by the parent seeding pass, with identical seats (55 Type A + 25 Type B; 41 Type A + 34 Type B), both forming. The elections and the sim take the first row per jurisdiction; the second row never elects and its map and seats are a shadow. The table has no unique index on jurisdiction_id, so the double insert can recur on the fresh cloud run.","options":[
   {"k":"A","t":"Soft-delete the later row of each pair and its map; add a live-unique index on legislatures(jurisdiction_id) so it cannot recur. [desk rec]"},
   {"k":"B","t":"Keep both rows; the first elects, the second stays forming."}]},
 {"id":"founding-map-mint-phase","q":"Founding-map minting — stay a run-launch step, or move to the ingest tail beside the ledgers?","status":"open","lane":"map",
  "detail":"From the 2026-08-31 pipeline review (the phase list walk). A founding map is an empty container per legislature. Today the RUN mints it at launch (after the adopt pass), and the run's revert deletes and re-mints — the run owns map lifecycle, and adopt distinguishes run-minted from operator-accepted work. The ingest tail now owns the dataset-shaped precomputes (geometry ledger, apportionment ledger), and the same once-per-dataset argument could cover the empty map containers. Moving it changes ownership: revert must spare tail-minted maps, empty containers exist whether or not a run fills them, and the adopt distinction needs a new marker. Functional order today is correct (adopt before mint prevents minting beside accepted work); this question is only about which phase OWNS the container.","options":[
   {"k":"A","t":"Keep at run launch: the run owns map lifecycle end to end (mint, fill, revert). The mint is chunked and fast; nothing is gained but seconds. [desk rec]"},
   {"k":"B","t":"Move to the ingest tail: containers become dataset infrastructure like the ledgers; revert learns to spare them; adopt keys on districts-present only."},
   {"k":"C","t":"Split: tail mints for leaves (which trivially self-fill), run mints for composites."}]},
 {"id":"wos-vcpu-quota","q":"WoS box — raise the Azure vCPUs quota so the box can scale past 8 cores?","status":"open","lane":"00",
  "detail":"Filed by node 00 after the 2026-09-01 crash review. The eastus Dalsv7 family quota is 10 vCPUs (regional total also 10, 2 used elsewhere); the largest self-resize target is D8als_v7 (8c/16Gi). Benchmark ladder sizes D16/D32 are refused at current quota. The raise is a portal request (Quotas > Compute > Standard Dalsv7 Family vCPUs, eastus), usually auto-approved in minutes; cost accrues only when a bigger size runs.","options":[
   {"k":"A","t":"Raise Dalsv7 + regional to 32 vCPUs — unlocks D16 and D32 for the benchmark ladder. [desk rec]"},
   {"k":"B","t":"Raise to 16 vCPUs — unlocks D16 only."},
   {"k":"C","t":"Stay at 10 — benchmarks cap at D8als_v7 on this box."}]},
 {"id":"host-memory-budget","q":"Close the memory derivation into one budget ledger so the app can never exhaust the host?","status":"open","lane":"00",
  "detail":"The WoS freeze (2026-09-01 03:10Z): every memory value is derived, but each derives independently against the whole host and nothing enforces that the parts sum below it. Postgres takes 60% of RAM alone, the etl container is derived-to-unlimited (the live wall governs admission, sets no bound), other containers carry no caps. Commit hit 293% of host and the kernel entered reclaim livelock before its own OOM killer could act: frozen guest, no logs, 18 hours dark. Azure reported the VM running the whole time. Operator constraints (2026-09-01, verbatim intent): values stay derived and expand to the host; a mechanism must hold the total below it (~80%); hard caps acceptable only if OS-derived; no swap. The E box carries the same exposure (sum of its container limits exceeds its host today). Failure contract: app fails, host lives — worker dies, chunk parks, the pg-crash breaker absorbs postgres kills.","options":[
   {"k":"A","t":"Adopt the budget ledger: derived HOST_BUDGET_PCT (default 80), every container cap = a fixed share of the budget, shares sum to 1.0 so overcommit is impossible by construction; enforcement = the cgroup OOM killer. Revises the 2026-08-06 live-wall ruling: the wall stays as governor, the cap becomes the guarantee. [desk rec]"},
   {"k":"B","t":"Ledger + earlyoom on Linux nodes as a second belt (userspace OOM daemon catches any derivation bug that leaks past the caps)."},
   {"k":"C","t":"No caps: harden the live wall's admission instead (peak-sum charging per the lane law). Host stays exhaustible when estimates lag."},
   {"k":"D","t":"A different closing mechanism; the recorded constraint stands: derived, closed, app-fails-host-lives."}]},
 {"id":"era1-retest-maps","q":"First-era problem maps not yet re-tested — which join the retest round before the mass respawn?","status":"open","lane":"map",
  "detail":"Sweep of the surviving first-era record (git era log, engine/test fossils, True-All-Scale + run-6 + pipeline memories). Every jurisdiction fossil in the engine and every draft-campaign specimen (Ukraine, Russia 6x6, Oromia 8+5, Puducherry 16-of-17, Germany +3, Serravalle, Zhoushan, LA/Kentucky/Texas...) is INSIDE the eight standards' scope trees — covered. Named era trouble NOT covered by the block, with the recorded evidence: (1) MALDIVES — the zero-pop atoll district (run-6: Gnaviyani 'FOA' 5 seats @ population 0, Dev -100%, ACTIVATED, 16/21 seats unrepresented; micro-island raster/geometry mismatch); (2) MALAYSIA — champion of the capital-metro stranded-giant class (~8-10% of first-era country sweeps: local-frame giant the root-frame BFS never drills into, 'No compositable children'; siblings Nepal (2 provinces), Portugal/Lisboa, Bolivia/Cochabamba, Cameroon/Mfoundi — one champion exercises the class, the era remedy was geodata repair and a retest shows whether the current engine clears it); (3) BANGLADESH — all-giant-children false-review class (gate fix 712a4fa at 550/551) + delta fragmentation, 552 seats over just 8 divisions = extreme giant recursion; (4) TAIWAN synthetic tree — dual-footprint ISO-independence (Kinmen lives under PRC Fujian; overlap keyed on the Taiwan-province row alone misses Kinmen/Matsu); (5) PUERTO RICO synthetic tree — dual-tree sibling (901 barrios exist only in the PRI tree; the USA standard covers usa-2-puerto-rico, not this legislature); (6) informational first-era giant-drift records: China +10 (1,129 seats/34 provinces — the deepest recursion anywhere), Japan +1 (metro giants + archipelago), Nigeria -1. All candidates verified live on the box with geometry-bearing children. Each pick = auto map on the block engine (6f4ee42) -> your walk -> gate panel if it earns it.","options":[
   {"k":"A","t":"The three era champions: Maldives + Malaysia + Bangladesh — each the named worst of an uncovered class (atoll zero-pop, capital-metro strand, all-giant-children delta). [desk rec]"},
   {"k":"B","t":"Five: the three + the dual-footprint pair (Taiwan, Puerto Rico) — adds the ISO-independence overlap class the pipeline memory flags."},
   {"k":"C","t":"The full named set (the five + China/Japan/Nigeria drift-record nationals) — eight retests, heaviest coverage, China alone is a 1,129-seat run."},
   {"k":"D","t":"None — the block's eight already cover every class champion the era record names inside their scope trees; proceed to the next phase."}]},
 {"id":"gate-expansion-maps","q":"Regression-gate expansion — which national maps join Earth+USA as auto-vs-manual standards?","status":"open","lane":"map",
  "detail":"History mined (lane-H mixed-autoseed record + the engine's comment fossil record + the Good Maps campaign): the broken-map/reprocessing era's failure classes each have a champion jurisdiction. Earth+USA already gate: planetary composite, satellite pools, fat-atom states, leaf-giant line-split (LA), smalls pools, Kentucky share-base, Texas land-then-compete. NOT deeply exercised: deep multi-level giant recursion (India — Draft-9 undercount birthplace, Kerala/Kozhikode one-frame law, UP shatter class), end-to-end archipelago (Philippines — chain adjacency + island exemption + spread-over-water; the iter-12 walk flagged PHL grouping), vertex-monster geometry + giant-separated composite (Canada — Nunavut 5.4M verts, Maritimes class), fat-atom linear chain (Egypt — the Nile 7+7+7+7 probe class), tiny-chamber floor dance (San Marino — 9 castelli, ladder/override at national scale), extreme aspect ratio (Chile — cut-vs-hull anticorrelation champion). Each new gate = one manual blessing (auto-draft + your tweaks, the USA method), stats saved to database/good_maps, added to the per-tweak gate run. Cost: every algorithm tweak re-runs all gates (~5-15 min per national map; India the heavyweight at ~1,118 seats).","options":[
   {"k":"A","t":"Core trio: India + Philippines + Canada — the three heaviest uncovered classes (recursion depth, archipelago, vertex-monster). Gate stays fast. [desk rec]"},
   {"k":"B","t":"Five: the trio + Egypt (linear fat-atom chain) + San Marino (tiny-chamber floor dance — seconds to run, and the planet sweep will hit that class ~hundreds of thousands of times)."},
   {"k":"C","t":"Earth + USA suffice — their 81+30 scopes already contain PHL/India/Canada AS SCOPES; skip national-depth gates and rely on the planet sweep's own review lane."},
   {"k":"D","t":"A different set — name the jurisdictions from your memory of the broken-map pile (note them in the box)."}]},
 {"id":"good-maps-adopt","q":"Good Maps achieved — adopt iteration 12 and proceed to the planet re-hook?","status":"open","lane":"map",
  "detail":"Campaign 2026-08-23, twelve full-planet iterations against your two standards (record: database/good_maps/, scoreboard artifact bf1116d9). Iteration 12 (engine 0c60da4) vs your maps, in your priority order — Earth: legality parity (2003 exact) · contiguity BETTER (19 clusters vs 21) · compactness BETTER (CHR .6334 vs .6320) · deviation ~parity (fit 37.86 vs 37.21). USA: legality parity (702 exact) · contiguity BETTER (5 vs 7) · compactness BETTER (.7729 vs .7677) · deviation trails (12.33 vs 10.96 — the measured price of the two wins above it; iterations 10–11 proved the frontier both ways). Known per-scope residue: California .740 vs your .834 (the 9.5-ceiling fat-assembly wall — fat plans strand members during BFS growth; a deeper structural build, deliberately deferred). Twelve draft maps from the campaign sit on the box under 'Good Maps — Auto Iteration N'.","options":[
   {"k":"A","t":"Adopt: iteration 12's engine is the auto-districting result; delete iterations 1–11's draft maps (keep 12's two as reference), and the planet-wide Type A re-hook ('Start planet-wide generation') runs on this engine. [desk rec]"},
   {"k":"B","t":"Adopt after your eye: walk the two iteration-12 maps in the mapper first (they are ordinary draft maps in the picker); then A."},
   {"k":"C","t":"One more push first: crack the California fat-assembly wall (assembly must reach 9.4-frac bins) before the re-hook — a structural build with planet-wide regression risk, worth its own session."}]},
 {"id":"cloud-geodata-source","q":"First cloud box — how does it get the planet's geodata?","status":"open","lane":"2",
  "detail":"Setup-loop audit 2026-08-23 (code read, not docs): a cloud VM has NO /archive, and the wizard's only in-box alternative — 'Download from official sources' — is hard-routed to the LEGACY single-threaded seeder (Step2_MapData.vue: 'a download run always uses legacy'; seed_database.py last touched 2026-05-25, attribution = the old per-level population_within() SQL the grid engine replaced). The proven 3h20m engine is the PULL engine, which only accepts archive|folder. The downloader writes exactly the layout the pull engine reads (geoBoundaries_repo/releaseData/gbOpen + worldpop_100m_latest under /data), so the pieces fit — the wizard just never offers download→pull. Also: maps:export/maps:import (export-bundle-equals-seed) can carry the finished planet from the home box instead of re-ingesting. FRESH-NODE-START-CLOUD.md + the rehearsal runbook are silent on the data step.","options":[
   {"k":"A","t":"First cloud run: stage the ~14 GB archive on the VM data disk (scp/rsync from D:\\fair-constitution-map-files), set ARCHIVE_PATH, force-recreate etl+app, run the PULL engine from 'Local archive'. Zero code; the engine that already holds the record. Doc the step in FRESH-NODE-START-CLOUD.md. [desk rec for the FIRST box]"},
   {"k":"B","t":"Carry the finished planet: maps:export on the home box (skip-rasters optional) → upload/import on the cloud box → accept. No ETL on the cloud at all; the cloud box inherits the accepted map (and, if you choose, the manual districts)."},
   {"k":"C","t":"Build download→pull: add source=download to pull-start (downloader step first, pool mode after, pump waits on the download phase), retire the legacy-seeder routing for downloads. The right long-term shape for instant-deploy templates; a real build, not a first-box task."}]},
 {"id":"cloud-burst-architecture","q":"Cloud world build: what machine shape runs the big ingest, and what happens to it after?","status":"open","lane":"2",
  "detail":"Full research: docs/plans/launch/CLOUD_BURST_SCALING.md. Short form: the engines size themselves from whatever host they wake on, one 48-core VM reaches the current 56-lane postgres ceiling, and the full build burst costs $33 to $200 pay-go or $8 to $46 spot. Serverless cannot serve the game itself (no inbound UDP for voice). A deallocated VM bills zero compute and resizes in place.","options":[
   {"k":"A","t":"One standard VM, the resize law: create D48 or D64 pay-as-you-go, run the full build (about $33 to $200 total), then deallocate, resize to D4as_v5, start. Simplest, one identity, disks persist, no eviction risk. [desk rec]"},
   {"k":"B","t":"Spot build box: same build for $8 to $46. Azure can evict with 30 seconds notice (the chunked resumable engines tolerate this; an eviction costs one chunk). Because spot cannot become standard, serving afterward means creating a small standard VM and attaching the same data disk. Saves roughly $25 to $150 for extra steps."},
   {"k":"C","t":"Container Apps Jobs worker burst: queue-scaled worker containers that scale to zero, next to a small always-on VM. Needs an image registry and VNet wiring, and the postgres ceiling still binds. The right long-term shape for instant-deploy volunteer templates; a real build, not the first run."}]},
 {"id":"cloud-idle-posture","q":"Cloud box between play sessions, before public launch: keep it running or deallocate?","status":"open","lane":"2",
  "detail":"A deallocated VM bills zero compute; disk plus static IP is about $45/mo. Always-on small is about $170/mo. Start takes about 2 minutes. Applies only to the window before real players exist.","options":[
   {"k":"A","t":"Deallocate between sessions until launch: about $45/mo idle, start on demand for playtests. [desk rec pre-launch]"},
   {"k":"B","t":"Always on from day one: about $170/mo, the box is continuously reachable for peers and testing."}]},
 {"id":"cloud-region","q":"Which Azure region hosts the first cloud box?","status":"open","lane":"2",
  "detail":"Prices verified for East US 2. Pay-go, spot, and eviction rates differ per region; the portal compares them side by side at create time.","options":[
   {"k":"A","t":"East US 2: prices verified there, near the home mesh. [desk rec]"},
   {"k":"B","t":"Another US region picked at create time by comparing spot price and eviction rate in the portal."},
   {"k":"C","t":"A European region: closer to September travel, higher latency to the home mesh, prices unverified."}]},
 {"id":"population-mode-autoboot","q":"Population mode — should CLK-06 actually BOOT a place, or only record the crossing?","status":"open","lane":"3",
  "detail":"Setup-loop audit 2026-08-23: acceptMaps documents 'population → CLK-06 boots each place as verified residents cross its threshold', but in code EvaluateCriticalPopulationJob only calls ActivationService::onCriticalPopulation, which writes the activation row to critical_population and audits it. Nothing then calls activate() — its callers are the CLI (jurisdiction:activate), the dev controller and elections:demo (the job's own docblock says so). So a population-mode world stalls at the crossing: no legislature sized, no map, no board, until the operator runs the CLI per place. ScheduleFoundingElectionJob already assumes population mode auto-activates ('a place activates because residents arrived').","options":[
   {"k":"A","t":"Close the loop: on a crossing in population mode, dispatch a per-place boot job (the same WF-JUR-01 pipeline ActivateSubtreeJob drives — seed + jurisdiction:activate, WITH the founding election since residents are real). Pin it. [desk rec]"},
   {"k":"B","t":"Keep the crossing as consent-only and make the operator's activation the explicit act — then fix acceptMaps' wording + the mode's description so the UI doesn't promise a boot."}]},
 {"id":"subtree-activation-shape","q":"The '+ children' button activates a place and every place under it. How should the system do that work?","status":"open","lane":"map",
  "detail":"REWRITTEN IN PLAIN LANGUAGE (operator order 2026-08-29). The button on the jurisdiction viewer activates one place plus everything below it. Example: Sri Lanka holds 14,409 places. Today the system boots them one at a time, start to finish, with no progress display. That is about 29,000 commands and hours of waiting. Most of the work can be done in bulk within minutes: sizing each place's seats and creating each place's board (the bulk method already exists and is proven). One part cannot be bulked: each place's FIRST ELECTION, because every election writes its own tamper-proof audit records one at a time. The choice: what should the button include?","options":[
   {"k":"A","t":"Bulk the seats and boards; skip the first elections. Every place is ready in minutes. Elections then happen through normal play or the simulation, which runs its own. [desk rec]"},
   {"k":"B","t":"Keep the first elections, but run many places at the same time with a progress bar. Faster than today, much slower than A."},
   {"k":"C","t":"Change nothing. The button is rarely used, so slow is acceptable."}]},
 {"id":"sim-org-bill-rates","q":"Sim org + bill generators — what should the simulation create, and how much?","status":"open","lane":"sim",
  "detail":"The sim now seats chambers, grows committees/departments, and forms courts through the real forms — but generates ZERO organizations and ZERO bills (only 'org affinity' priors are reserved in the plan). Rates are policy-flavored choices, not derivable from code. Real-world anchors: effective parties per chamber 2–8; US nonprofits ≈ 1 per 180 people; bills: one founding bill per committee ties to the already-ruled K(S) formula.","options":[
   {"k":"A","t":"Minimal-legible: 3 parties per active chamber + 1 founding bill PER COMMITTEE (rides K(S)) + a handful of orgs per local place — dialed via config, demo-scale not census-scale. [desk rec]"},
   {"k":"B","t":"Census-flavored: per-capita org rates (parties, nonprofits, businesses) + bills per session — realistic but mints millions of org rows planet-wide."},
   {"k":"C","t":"Defer both — demo ships with governance+courts only; orgs/bills stay player-driven."}]},
 {"id":"sim-leaf-courts","q":"Leaf-jurisdiction courts in the sim — when to build the committee-slate nomination round?","status":"open","lane":"sim",
  "detail":"JudiciaryStage forms constituent-mode courts (every non-leaf: Earth 232, USA 56, …) through F-LEG-017/021. LEAF courts derive COMMITTEE nomination — a different service verb (slate gated on a passed committee act) — and currently defer-with-reason on their sim items. ~90% of jurisdictions are leaves, but their courts are the least demo-visible.","options":[
   {"k":"A","t":"Next sim round, before the demo — full courts everywhere. [desk rec if the demo drills into villages]"},
   {"k":"B","t":"After the demo — the mapped/governed tiers carry the demo; leaf benches follow."}]},
 {"id":"edu-arming","q":"Education arming sequencing — how do untrained demo members behave when the gate arms?","status":"open","lane":"15",
  "detail":"education:seed arms the act-gate for 6 civic tracks; every untrained role-holder then redirects on their next role-act. Gates your browser walk of the training gate.",
  "options":[{"k":"A","t":"Pre-train demo members (seeders file F-EDU-001) — the walk shows a trained fleet. [lane 15 rec]"},
             {"k":"B","t":"Seed and leave demo members untrained — the walk DEMOS the redirect→train→act loop live."},
             {"k":"C","t":"Don't seed this wave — the gate is proven by the e2e only, no live walk."}]},
 {"id":"mass-pass","q":"Game-box mass pass — run the Type B mapper over the real ~9,708 flagged chambers?","status":"open","lane":"1",
  "detail":"The ~9,708 flagged chambers live on the GAME box, not dev. Waits on the Type B race fix so cleared chambers get the correct race.",
  "options":[{"k":"A","t":"After the race fix, pull lane 1's commits to the game box and run the mass pass now (ETL-chunked)."},
             {"k":"B","t":"Defer to the Wave-4 cloud rehearsal."}]},
 {"id":"lane3-compact","q":"Lane 3 compaction — run the keystone exit walk with fresh context?","status":"open","lane":"3",
  "detail":"The Live Civic Room is built but not yet WALKED end-to-end (the acceptance gate). The exit walk needs lane 3 compacted.",
  "options":[{"k":"A","t":"Compact lane 3 now — it resumes straight into seating a committee + the exit walk."},
             {"k":"B","t":"Hold lane 3 for now."}]},
 {"id":"ranked-live","q":"RankedBallot live standings — spin the secrecy-critical build?","status":"open","lane":"3",
  "detail":"Live provisional standings during an OPEN ranked ballot, without an in-request decrypt. Cold-start spec ready; cadence ruled daily-batch.",
  "options":[{"k":"A","t":"Trigger the fresh-session build now."},
             {"k":"B","t":"Defer — the electoral partial stays as-is."}]},
 {"id":"secondary-trade","q":"Secondary share trading — pull into Wave 4 or leave deferred?","status":"open","lane":"13",
  "detail":"You ruled share ISSUANCE (delivered). A holder RESELLING issued shares needs its own schema.",
  "options":[{"k":"A","t":"Pull into Wave 4 — lane 13 builds share resale on the exchange."},
             {"k":"B","t":"Leave deferred — the exchange shares floor stays honest-empty."}]},
 {"id":"handshake-4xx","q":"Cross-class federation handshake — return a graceful 4xx instead of 500?","status":"open","lane":"2",
  "detail":"A genuine cross-class handshake surfaces the class-rule refusal as an uncaught 500 rather than a 409/422. Pre-existing.",
  "options":[{"k":"A","t":"Fix in Wave 4 — catch it, return 409/422 gracefully."},
             {"k":"B","t":"Leave as-is (pre-existing, low priority)."}]},
 {"id":"b2-pairing","q":"B2 remainder rule — compact-first vs strictly-lowest-population pairing?","status":"open","lane":"1",
  "detail":"On real adjacency, compactness drives which children pair (population only orients the walk head). Lane 1 shipped compact-first.",
  "options":[{"k":"A","t":"Keep compact-first (shipped, matches intent)."},
             {"k":"B","t":"Force strictly-lowest-population pairing even when less compact."}]},
 {"id":"oversight-live","q":"Oversight — does 'public to watch' extend to the LIVE console of in-progress proceedings against NAMED members?","status":"open","lane":"3",
  "detail":"§10-1 makes government proceedings public. Open: the LIVE console of an in-progress removal/discipline against a named member, or only the sealed public record after?",
  "options":[{"k":"A","t":"Keep the live console gated; the public RECORD stays public. [desk rec]"},
             {"k":"B","t":"Make the live console public too (fully open in-progress)."}]},
 {"id":"orphans","q":"Orphan-surface deletions — remove unreferenced surfaces?","status":"open","lane":"6",
  "detail":"e.g. Elections/CandidateProfile.vue (unreferenced) + a couple of orphan surface records.",
  "options":[{"k":"A","t":"Delete the orphan surfaces."},
             {"k":"B","t":"Keep them for now."}]},
 {"id":"q4a-rooms","q":"Q4a — provisioning can't materialise court tiers / extra civic rooms (the schema forbids it). How should the scaling model resolve this?","status":"open","lane":"4",
  "detail":"One live court per jurisdiction (hierarchy is expressed ACROSS THE TREE via parent_judiciary_id); one public space per type. courtTiers/extraRooms have no lawful shape as extra rows at one place. The min_judges-from-tier fix already wires the meaningful bench scaling. Your framing: the court JURISDICTION stays singular; the scalable thing is rooms/chambers within the infrastructure.",
  "options":[{"k":"A","t":"Reframe courtTiers as a jurisdiction's tree-DEPTH; extra rooms = group-type or a future room model. Doc amendment, no schema, nothing built moves. [desk rec]"},
             {"k":"B","t":"Weaken the two uniqueness constraints (allow duplicate courts/squares). Needs a migration; trades two real safety rails."},
             {"k":"C","t":"Defer past this wave — the min_judges-from-tier fix already advances the scaling capability; build the room model later."}]},
 {"id":"advocate-gate","q":"Should advocates have a qualification catalog + an approval lifecycle, or stay an instant competence register?","status":"open","lane":"6",
  "detail":"The advocate-registration mockup wanted 'I attest to X law' checkboxes + a 'pending judiciary review' banner. F-IND-015 registers instantly (rejecting only on association + duplicate) — the bar is a competence REGISTER, not a merits gate on a client's Art. I right. A catalog + pending→approved lifecycle would be a RULE change + an advocates.status CHECK migration. Held honest-empty, flagged not smuggled.",
  "options":[{"k":"A","t":"Keep it a competence register — instant, no merits gate. [held honest-empty; desk rec]"},
             {"k":"B","t":"Add a qualification catalog + an approval lifecycle (rule change + schema)."}]},
 # ── Setup + Jurisdiction-Viewer walkthrough, opened 2026-08-04. Raised during
 #    the operator's live walk of the post-ingestion screens; lane "map"/"ui"
 #    rather than a fleet number (this is direct desk work, no lane owns it). ──
 {"id":"map-adopt-scope","q":"Map adoption — planetary only, or scoped per jurisdiction?","status":"open","lane":"map",
  "detail":"Your two phrasings point different ways: 'this is the map that applies to this CHAIN of jurisdictions' reads scoped; 'we as a planet kinda need to agree' reads planetary. Decides whether adoption carries a jurisdiction_id and whether a child can adopt a geography its parent has not.",
  "options":[{"k":"A","t":"Planetary only — one Earth-wide geography per adoption; every jurisdiction inherits it. Simplest, and matches 'we as a planet need to agree'. [desk rec for v1]"},
             {"k":"B","t":"Scoped — any jurisdiction adopts for its own subtree; children inherit unless they adopt their own. Federation-shaped, much larger build."},
             {"k":"C","t":"Planetary now, scoped-ready later — ship planetary but carry the scope column so B is additive, not a rewrite."}]},
 {"id":"map-select-authority","q":"Who SELECTS which draft map becomes the next one?","status":"open","lane":"map",
  "detail":"Given the ruled lifecycle (drafts → one selected → locked in → effective at a term boundary): anyone may DRAFT, but selection is the consequential act — it redraws every district for the coming term. Your census example sets the cadence by rule ('if we set a rule that we do a census every ten years'), which reads legislative, but you did not say who pulls the trigger on the map itself.",
  "options":[{"k":"A","t":"Bicameral legislative act, like any other — both chambers agree on the next map. Matches 'we as a planet need to agree'. [desk rec]"},
             {"k":"B","t":"Referendum / constituent supermajority — it changes everyone's district, so it goes to the people."},
             {"k":"C","t":"Operator/admin act — geography stays infrastructure even after setup."},
             {"k":"D","t":"Whoever the standing census RULE names — selection is automatic from the rule (census year → derived map → next term), with a legislative act only to override."}]},
 {"id":"merge-bulk","q":"11,919 same-space chains, no bulk apply — how do we work that queue?","status":"open","lane":"map",
  "detail":"Every repair endpoint is one-chain-per-POST, and the repair window shuts on acceptance. Working 11,919 by hand is not a thing. They are real-world (a source recording one village at two ADM levels), concentrated in CZE/SVK/IND/JAM/AUT — not damage.",
  "options":[{"k":"A","t":"Build a filtered bulk apply — 'merge all chains in ISO X' / 'at level N' / 'all', chunked + resumable per the ETL rule. [desk rec]"},
             {"k":"B","t":"Collapse them at INGEST — a single-child same-space pair merges on import, so the queue never fills with them."},
             {"k":"C","t":"Leave manual and accept with them open — they are real geography, and the flag is informational."}]},
 {"id":"adm-empty-walk","q":"The empty-ADM-level walk — fix it before the next fresh run?","status":"open","lane":"map",
  "detail":"Pass 2 walks levels 0-5 for every country unconditionally, and discover_geoboundaries_files() re-lists the whole 715-entry tree on EVERY call with no memoisation — measured 11.07 s a call. 678 nonexistent levels planet-wide ≈ 2 h of aggregate lane time, ~25 min of wall clock per run. The metadata that says which levels exist is ALREADY loaded in the same function (used for the split decision) and simply is not consulted.",
  "options":[{"k":"A","t":"Fix both now — skip levels the metadata says are absent, and memoise the directory walk. Small, self-contained, ~25 min/run back. [desk rec]"},
             {"k":"B","t":"Memoise the walk only — the cheap half, keeps the level loop untouched."},
             {"k":"C","t":"Leave it — the run completes correctly, it is only slow."}]},
 {"id":"list-stats-columns","q":"Jurisdiction list — which statistics become sortable columns, over what scope?","status":"open","lane":"ui",
  "detail":"You asked for the statistics on columns, sortable, 'for their internal chain'. /api/geodata/flags has NO jurisdiction scoping at all — no subtree filter, no per-row rollup — so this needs a new endpoint before any column can exist. Scope decides how expensive that endpoint is.",
  "options":[{"k":"A","t":"Subtree rollup per row — the 7 map-health checks + populated/total + population, counted over each row's descendants. Most useful, needs a recursive-CTE endpoint. [desk rec]"},
             {"k":"B","t":"Own-row + direct children only — much cheaper, no recursion, less informative at Earth level."},
             {"k":"C","t":"Defer until the jurisdiction map viewer conversation you flagged as coming next."}]},
 {"id":"setup-shell-menus","q":"Setup inside the main shell — which menus unlock when?","status":"open","lane":"ui",
  "detail":"You asked for the nav bar and menu present during setup (you are authenticated anyway), with irrelevant menus locked. Needs a rule for what 'relevant' means at each step.",
  "options":[{"k":"A","t":"Lock everything except Setup, Jurisdictions and Learn until setup completes — the two surfaces setup actually uses, plus help. [desk rec]"},
             {"k":"B","t":"Unlock progressively — each completed setup step unlocks the menus it enables (elections after districting, etc.)."},
             {"k":"C","t":"Unlock everything and let empty states speak for themselves; setup is just another surface."}]},
 {"id":"guest-banner","q":"'You're viewing as a guest' — where does it go?","status":"open","lane":"ui",
  "detail":"Today a full-width banner eating the fold above the map. You said it is 'kinda like a pop-up thing, and I guess that can be in the map area somewhere'.",
  "options":[{"k":"A","t":"Dismissible chip overlaid in a map corner — present, not blocking. [desk rec]"},
             {"k":"B","t":"Collapse into the header bar as a small badge beside Log in / Register."},
             {"k":"C","t":"Keep it a banner but show once per session, then remember the dismissal."}]},
 {"id":"about-surface","q":"'About this surface' on the viewer — move to Learn, or delete?","status":"open","lane":"ui",
  "detail":"You said it 'doesn't need to exist' on the viewer and belongs in the Learn tab. Confirming whether the CONTENT survives, because deleting is not the same as relocating.",
  "options":[{"k":"A","t":"Move the content into the Learn tab, remove the block from the viewer. [desk rec]"},
             {"k":"B","t":"Delete outright — the surface explains itself."},
             {"k":"C","t":"Keep on the viewer but collapsed by default."}]},
 # ── District-mapping INTEGRATION package (the four scaling docs, stored
 #    ea1ed8e). Reviewer-flagged operator questions; lane "scale". These gate the
 #    Fable-5 integration build that follows the geodata run. ──
 {"id":"scale-committees","q":"Committee provisioning — eager (built up front) or tier-gated (created at chamber act)?","status":"open","lane":"scale",
  "detail":"Setup audit §3: committees are NOT in the eager provisioning STEPS; Committee::create runs only in CommitteeService at chamber-act time. That is consistent with the tier dial (\'what exists in a place is a function of how far it has come\'), but your stated expectation was \'should be built out already\'. The reviewer asks you to reconcile the two explicitly so it is not a surprise during setup review. Your answer seeds a disposition table naming every sub-institution family\'s class.",
  "options":[{"k":"A","t":"Tier-gated — a committee is a chamber\'s ACT, created when the chamber acts (matches current code + the tier-dial doctrine). [reviewer\'s read of the code]"},
             {"k":"B","t":"Eager — provision committees up front in STEPS alongside executives/judiciaries, so an accepted planet already has them."},
             {"k":"C","t":"Per-family disposition table — committees tier-gated, other sub-institutions (departments, oversight organs, Matrix rooms) each get their own class; specify in notes."}]},
 {"id":"scale-record-disposition","q":"On disintermediation, how do a dissolving intermediary\'s NON-ACT records move to its constituents?","status":"open","lane":"scale",
  "detail":"Courts addendum §5 — the one place the package explicitly requests your review BEFORE build. Acts already clone-merge to each constituent as an independent copy with full history (built, F-LEG-030). The sketch extends that to the sealed records of ALL branches: chamber votes & proceedings, executive records & offices, judicial records. Each family needs a disposition — COPY-PER-CONSTITUENT (like Acts), SEAL-ONLY (immutable snapshot on the dissolved row, constituents start fresh), or TRANSFER. (Open cases and sitting judges are the two questions below.) The reviewer also asks that whatever table this produces read correctly IN REVERSE for `union`, or the asymmetry be justified.",
  "options":[{"k":"A","t":"Mirror Acts — copy-per-constituent WITH history for every record family; the two hard cases handled separately. Symmetric with union by construction. [desk rec — least surprise, matches the built Act path]"},
             {"k":"B","t":"Seal-only — snapshot the intermediary\'s records immutably; constituents inherit a citation, not the content. Cleanest, loses continuity."},
             {"k":"C","t":"Per-family — you specify copy / seal / transfer for chamber, executive, and judicial each, in notes."}]},
 {"id":"scale-case-venue","q":"Open court cases when an intermediary dissolves — where does venue go?","status":"open","lane":"scale",
  "detail":"Courts addendum §5 hard case. A case in progress at the dissolving intermediary\'s court needs a new venue among the now-independent constituents. Where court panels exist (§3.2), the panel a case belongs to is a natural target; without panels the choice is open.",
  "options":[{"k":"A","t":"To the panel where panels exist, else to the encompassing (grandparent) court the constituents re-parent to. [desk rec — uses the structure §3.2 already builds]"},
             {"k":"B","t":"To the specific constituent court the case\'s parties/territory map to (case-by-case re-venue)."},
             {"k":"C","t":"Seal and require refiling — the case closes without prejudice at dissolution; parties refile in the successor court."}]},
 {"id":"scale-judge-tenure","q":"Sitting judges when their court\'s jurisdiction dissolves — serve out, or close?","status":"open","lane":"scale",
  "detail":"Courts addendum §5 hard case; the doc notes \'Art. IV needs to say so.\' The B7 serve-out doctrine (a fresh grouping while sitting members serve out) suggests seats close at TERM rather than at dissolution, but the constitution has not stated it for judges specifically.",
  "options":[{"k":"A","t":"Serve out the 10-year term — seats close at term end (mirrors the B7 serve-out doctrine); the judge migrates with the case load to the successor venue. [desk rec — consistent with existing serve-out]"},
             {"k":"B","t":"Close at dissolution — the court ceases with its jurisdiction; appointments end and the successor court re-nominates."},
             {"k":"C","t":"Migrate to the successor court for the remainder of the term, re-confirmed by the successor\'s nomination process."}]},
 {"id":"protomaps-online-fallback","q":"Basemap while the protomaps file downloads — online fallback, local seed, or none?","status":"open","lane":"map",
  "detail":"The self-hosted basemap is a ~128 GB pmtiles download that runs as a detached lane and can take many hours; until it lands, map surfaces have no basemap tiles (jurisdiction geometry still renders — this is cosmetics under the geometry, display-only, never gates ingestion). Operator asked (08-29) whether an online source could serve as a fallback meanwhile. Trade-off: self-host philosophy (a federation box should not depend on third parties) vs a blank background for the first hours of a new box. OSM's public tile servers prohibit production app traffic; Protomaps offers a hosted keyed API (free tier); Protomaps also publishes small low-zoom planet extracts (tens of MB) that could download FIRST in seconds and self-host immediately, upgraded in place when the full file lands.",
  "options":[{"k":"A","t":"Low-zoom local seed first — fetch a small z0-8 planet extract before the full file; instant self-hosted basemap, no third party, upgrades in place. [desk rec — preserves self-hosting, smallest build]"},
             {"k":"B","t":"Hosted API fallback — style points at Protomaps' keyed API until the local file is ready, then flips. Needs an API key per box and sends viewer traffic to a third party meanwhile."},
             {"k":"C","t":"Both — seed immediately, API only if the seed also hasn't landed yet."},
             {"k":"D","t":"None — blank background until the full file arrives (current behaviour)."}]},
 {"id":"box-vm-memory","q":"The database keeps getting killed for lack of memory during heavy scans. Give Docker's virtual machine a larger share of the computer's memory?","status":"open","lane":"ops",
  "detail":"The computer has 15.8 GB of memory. Docker's virtual machine gets the Windows default of half: 8 GB. Inside that, the database container is allowed 4.6 GB and sits near full; each heavy map-scan pass pushes one database process over the line and the system kills it. Today: six kills in two hours. Every kill self-healed (the engine reclaims and retries, no data lost), but each cost minutes to half an hour of waiting, and one made a scan detector report an error instead of a number. The fix is a small config file (.wslconfig) raising the virtual machine's share, then a Docker restart: the box is down about two minutes, done between runs. The same pressure existed on the C box; it was luckier.",
  "options":[{"k":"A","t":"10 GB to the virtual machine; Windows keeps 6. The database cap rises to about 6 GB. Comfortable for Windows and the browser; should end the kills. [desk rec]"},
             {"k":"B","t":"12 GB to the virtual machine; Windows keeps 4. Most headroom for the database; Windows may feel tight while the box grinds."},
             {"k":"C","t":"Leave it at 8 GB. Kills continue now and then; the engine keeps absorbing them with retries."}]},
 {"id":"ingest-tail-apportionment","q":"Move apportionment and the border precompute into the ingestion run itself?","status":"open","lane":"map",
  "detail":"Ruled 2026-08-29 (see answer). The border precompute needs only shapes and the tree; sizing needs only population plus the constants, which the wizard authors before map data loads. Neither needs map acceptance — unaccepted data makes them moot, not wrong. Folding both into the ingestion tail means a fresh box arrives at the district phase already sized and border-paid, cutting about seventy minutes of waiting from the interactive path.",
  "options":[{"k":"A","t":"Build it for the next fresh box: ingestion tail runs sizing + border precompute after finalize; repairs that change parentage re-queue just the touched parents. [desk rec]"},
             {"k":"B","t":"Keep them where they are (acceptance-triggered)."}]},
 # --- resolved (read-only, recorded) ---
 {"id":"map-adopt-lifecycle","q":"Map re-adoption after setup — is the certification lock overturned?","status":"resolved","lane":"map",
  "detail":"RULED 2026-08-04: NOT OVERTURNED — EXTENDED. A certified map is never reopened; the desk had this backwards and proposed an overturn. Instead: after setup, maps made in-game are DRAFTS, and one draft is SELECTED as the next map. Selection LOCKS IT IN but does NOT take effect in the moment — the new geographic reality arrives when the next TERM starts. Operator's worked example (rules, not code): a rule sets a census every 10 years on the zero year → census 2030; terms run on 0 and 5 at 5-year length → the maps derived from that census take effect 2035. ⚑ TIMING WRINKLE, parked by the operator ('we'll have to explore when we get there'): districts must be remapped, and elections open INSTANTLY at the end of a term for the next term — so a new map can only land in the next election that has NOT yet opened, which is the term AFTER the next one. Consequence for the four sub-questions the desk raised: institutions already elected are never disturbed, because adoption only ever lands on a term boundary."},
 {"id":"map-fork","q":"Can a certified map be used as the basis for a new one?","status":"resolved","lane":"map",
  "detail":"RULED 2026-08-04: a certified map cannot be REOPENED, but a NEW map may be created BASED OFF an old map — fork/clone-from-existing as a first-class action. Operator: 'That would be a really cool and convenient mechanism. I would add that to every mapper.' Applies to EVERY mapper — jurisdiction mapper and district mapper alike. This is the mechanism that makes the draft lifecycle usable: you start the next map from the certified one rather than from nothing."},
 {"id":"typeb-shape","q":"Type B race shape — pooled vs per-child/per-clump?","status":"resolved","lane":"1",
  "detail":"RULED per-child/per-clump (each child, or clump, is its own at-large race). CLAUDE.md corrected @55b8846. Build = Wave 4 (lanes 1+3)."},
 {"id":"video","q":"Video library / multi-track player — build from scratch?","status":"resolved","lane":"5",
  "detail":"NO from-scratch build — the operator's player already exists; the mockups are based on it. Wave 4 = integrate it (ref fleet-11 + coalition site)."},
 {"id":"founding-stake","q":"Founding-stake-on-registration — auto-equity when an org is founded?","status":"resolved","lane":"13",
  "detail":"DEFERRED to Wave 4, structure-aware (100% stake wrong for member-owned/nonprofit; only stock has shares)."},
 {"id":"setup-order","q":"Setup order — account-first (mockup) or fork-first (ruling)?","status":"resolved","lane":"2",
  "detail":"RULED FORK-FIRST: join-or-start, THEN account. Mockup swapped; SetupController already fork-first."},
 {"id":"oversight-public","q":"Oversight console — public or gated?","status":"resolved","lane":"3",
  "detail":"RULED PUBLIC ('public if it's government'; no closed-session provision). Console read public; write controls authenticated. @4057b3c."},
  {"id":"dns-name-shape","q":"How should a node's DNS name map onto the jurisdiction tree under worldofstatecraft.org?","status":"open","lane":"net",
   "detail":"A wildcard certificate covers ONE label. The demo moved from dots to hyphens for that reason. A deeper tree (place.parent.country.worldofstatecraft.org) needs a certificate per zone, which is free only when each operator runs its own delegated zone and uses ACME DNS-01. Boundary changes and renames mean a name that encodes the path breaks when the path changes, so the stable key should be the jurisdiction id or slug, never the position.",
   "options":[{"k":"A","t":"Delegate subzones: the root zone holds NS records for each country or community zone, and each community node runs its own zone and mints its own certificates. Names may be deep. Stable slug labels. [desk rec]"},
    {"k":"B","t":"Flat: one label under the root, hyphen-joined slug (the current demo form). The path lives only in the signed directory. No delegation, but one wildcard certificate and one operator for the whole tree."},
    {"k":"C","t":"Both: a flat canonical name per node plus a CNAME path alias under the delegated zone, so renames move the alias and never the node."}]},
  {"id":"dns-foreign-domain-keys","q":"How does a domain holder let chosen nodes host their domain?","status":"open","lane":"net",
   "detail":"Sharing a domain's private key spreads the risk to every node that holds it. The holder can instead delegate only the certificate challenge by a CNAME on _acme-challenge to a zone the chosen nodes control. Removing the CNAME revokes the right to mint. The existing sealed-box code (Ed25519 to X25519) can still wrap a key bundle to named node keys for a domain that cannot delegate.",
   "options":[{"k":"A","t":"ACME challenge delegation by CNAME. No private key leaves the holder. Revoke by deleting one record. [desk rec]"},
    {"k":"B","t":"Sealed key bundle wrapped to the public keys of the designated nodes only (community node, or a unit inside it)."},
    {"k":"C","t":"Both: A is the default, B is the template for a holder who cannot delegate."}]},
  {"id":"dns-home-node-reach","q":"How does a family node behind a home router reach the mesh?","status":"open","lane":"net",
   "detail":"Many home lines sit behind carrier NAT with no inbound port and a changing address, and port 25 is often blocked. The demo reaches the world through a Cloudflare tunnel. Inbound email, Matrix federation and LiveKit media all need a reachable address.",
   "options":[{"k":"A","t":"Cloudflare Tunnel per node, as the demo does now. Simple, one outside vendor in the path."},
    {"k":"B","t":"A community node acts as the relay for its families (an overlay such as WireGuard), and the community zone holds the public address. No outside vendor. Needs one reachable community node. [desk rec]"},
    {"k":"C","t":"Public address and dynamic DNS only. Works for nodes with a public line and fails for the rest."}]},
  {"id":"assistant-confidential-memory","q":"What happens to an assistant's personal memories that quote confidential role data when the role ends?","status":"open","lane":"assistant",
   "detail":"The assistant writes personal memories for recall. During a confidential role (legislature closed session, court, board) a note may quote protected data. The ruling is that the toolkit ends with the role and the memory stays. This question covers only notes that quote confidential material.",
   "options":[{"k":"A","t":"The memory stays. A note tagged confidential by its source stays sealed until the source's own rules release it. [desk rec]"},
    {"k":"B","t":"The assistant never writes notes that quote confidential role data. Only the user may save them."},
    {"k":"C","t":"Confidential notes are deleted when the role ends."}]},
  {"id":"assistant-community-key-fair-use","q":"What fair-use rule governs a community-issued assistant key?","status":"open","lane":"assistant",
   "detail":"A community may share cloud compute among its members. It needs a quota per person and a view of use. The ruling already says a key lends compute only and data stays under the permission check.",
   "options":[{"k":"A","t":"Quota per person per period. The community sees counts only, never content. [desk rec]"},
    {"k":"B","t":"Quota per person. The community sees counts and the tool classes used, never content."},
    {"k":"C","t":"No quota. The community pays and decides case by case."}]},
  {"id":"node-types-default","q":"Which node types does a fresh box host by default?","status":"open","lane":"setup",
   "detail":"Setup today builds only a Community node (steps 0 to 6). A node profile step is needed so an operator chooses what the box hosts. The default decides what a first-time operator sees: a full community build, or a light personal box. Existing installs that already finished setup would keep Community on. See docs/architecture/NODE_PARADIGM.md section 7.",
   "options":[{"k":"A","t":"Individual only. Household, Organization and Community are opt-in choices in the new step. The community build runs only when chosen. [desk rec]"},
    {"k":"B","t":"Individual and Community on, as the product behaves today. The operator switches Household and Organization on, and may switch Community off."},
    {"k":"C","t":"No default. The operator must choose at least one type before Setup continues."}]},
  {"id":"node-scope-vocabulary","q":"How does the operator describe who may hold an account on a box and what it shares?","status":"open","lane":"setup",
   "detail":"Each hosted type needs a scope: who may have an account here, which places or groups the data covers, and what is shared outward. The vocabulary becomes the setup screen and the stored value on instance_settings, so it should stay small enough to read at a glance.",
   "options":[{"k":"A","t":"Three fixed levels per type: Private (only me), Invited (named people), Open to residents of chosen places. Sharing outward is a separate list of peers and domains. [desk rec]"},
    {"k":"B","t":"Free-form rules per type, written by the operator. Most flexible, hardest to read and to check."},
    {"k":"C","t":"Reuse the existing role vocabulary (R-xx) as the account scope. Consistent with the engine, but it ties household and individual boxes to civic roles."}]},
  {"id":"display-pin-scope","q":"On a shared household display, does a PIN take-over give the member's full session without a second factor?","status":"open","lane":"ui",
   "detail":"A member takes over a shared display with a 4 to 8 digit PIN. The session then acts as that member.",
   "options":[{"k":"A","t":"Yes for now. No second factor is required at this stage."},{"k":"B","t":"A PIN session is limited until a full sign-in."}]},
  {"id":"household-decision-rule","q":"Is a household's decision rule enforced by the app?","status":"open","lane":"ui",
   "detail":"The household page stores a rule such as 'the head decides' or 'all adults decide together'. Today it is shown only.",
   "options":[{"k":"A","t":"Shown only."},{"k":"B","t":"Each household setting carries its own requirement: one person, or two or more people. The household chooses how simple or how detailed."}]},
  {"id":"household-as-organization","q":"What does a registered household get from the organization module?","status":"open","lane":"ui",
   "detail":"A registered household is an organization row. The organization pages offer memberships, workers and contracts.",
   "options":[{"k":"A","t":"It is an informal organization. Once registered, it has whatever relationships its members define. No special limits now."},{"k":"B","t":"Hide business features for households."}]},
  {"id":"closed-account-household-agent","q":"A person's account is closed, and that person was the registered contact of a household. Who becomes the registered contact?","status":"open","lane":"ui",
   "detail":"A registered household has one person on record as its contact with the community (the 'agent'). Only that person can hand the record to someone else or withdraw it. If that person's account closes or the person dies, the app first tries to hand the record to the named successor in that person's name. That hand-over can fail, for example when the household has an open agreement. Then the record still names the closed account and nobody in the household can change it. This case is rare.",
   "options":[{"k":"A","t":"The app moves the record to the new head automatically and writes that it did so. [desk rec]"},{"k":"B","t":"The node operator moves it by hand on request."},{"k":"C","t":"Leave it. Build nothing now."}]},
  {"id":"community-kit-off-menu","q":"When the operator switches the Community kit off on a node, do the civic pages disappear from the menu?","status":"open","lane":"ui",
   "detail":"A node can run without the Community part (a personal or family box). Fleet 2 built it so that with Community off, the 'Community' menu entry and the civic pages (square, elections, legislature) are hidden and answer 'switched off on this node'. The demo box has Community on, so nothing changed there.",
   "options":[{"k":"A","t":"Yes. Off means hidden. This is what is built. [desk rec]"},{"k":"B","t":"Keep the entry visible and show pages from other community nodes the person belongs to."}]},
 {"id":"gp-order","q":"Grand plan: after the cleanup, which work comes first?","status":"open","lane":"plan",
  "detail":"Two drafts of the plan agree on everything except the order. One builds the single interface and the assistant first, so every later feature lands in the right frame once. The other proves a second real node first, because nothing has yet crossed two real boxes and that is the largest unknown. The second-node work needs a second machine on another network.",
  "options":[{"k":"A","t":"One interface and the assistant first. The second-node proof starts as soon as a second machine exists. [desk rec]"},{"k":"B","t":"The second real node first. The interface work follows."},{"k":"C","t":"Both at once, in two fleets side by side."}]},
 {"id":"gp-sim-data","q":"Grand plan: what happens to the simulated world on the demo box?","status":"open","lane":"plan",
  "detail":"The demo box disk is 84 percent full. The database is 450 GB and almost all of it is the simulated world (the record of simulated acts alone is 86 GB). The media worker, pilot copies and new features need room. Nothing is removed without this answer.",
  "options":[{"k":"A","t":"Keep all of it. Add disk or accept the limit."},{"k":"B","t":"Keep a smaller simulated world on the demo box."},{"k":"C","t":"Move the simulated world to another machine. The demo box keeps the personal, household and mesh features."}]},
 {"id":"gp-small-node","q":"Grand plan: does a node for one person or one household start small?","status":"open","lane":"plan",
  "detail":"Today every new node starts the group-chat server, its sign-in service and the map tools, also when the owner wants only personal features. A small start uses less memory and disk. The parts are added when the person switches the community part on.",
  "options":[{"k":"A","t":"Start small. Add the chat server and map tools when community features are switched on. [desk rec]"},{"k":"B","t":"Start everything on every node."}]},
 {"id":"gp-space-word","q":"Grand plan: what is the public word for the named parts of a person's life?","status":"open","lane":"plan",
  "detail":"A person will split notes, contacts, calendars, media, accounts and assistant memory into named parts, with a switcher on every screen. The word 'space' is already used in the app for public squares and group rooms.",
  "options":[{"k":"A","t":"Pillars. [desk rec]"},{"k":"B","t":"Spaces."},{"k":"C","t":"Spheres."}]},
 {"id":"gp-lock-unlock","q":"Grand plan: how does a person open the locked private part?","status":"open","lane":"plan",
  "detail":"One named part can be locked. It never opens on a shared TV. It opens on a personal device for a short time and closes when idle.",
  "options":[{"k":"A","t":"The device's built-in key only (fingerprint, face or security key)."},{"k":"B","t":"The built-in key, or a second PIN that is different from the TV PIN. [desk rec]"}]},
 {"id":"gp-pillar-groups","q":"Grand plan: may a named part be tied to a household or an organization?","status":"open","lane":"plan",
  "detail":"Example: a business part that also shows that organization's shared calendar, files and accounts. The alternative keeps each part private to one person, with sharing done item by item.",
  "options":[{"k":"A","t":"Yes, to one household or organization. [desk rec]"},{"k":"B","t":"Yes, to several."},{"k":"C","t":"No. A part is always private to one person."}]},
 {"id":"gp-ballot-assistant","q":"Grand plan: may the assistant help with a secret ballot?","status":"open","lane":"plan",
  "detail":"The assistant will be able to file most forms after an approval. A ballot is different: a ranking that passes through the assistant, its memory or an approval record is no longer secret.",
  "options":[{"k":"A","t":"The assistant opens the ballot and reads the choices. The person marks the ranking on their own screen. The assistant never sees it. [desk rec]"},{"k":"B","t":"The assistant may also carry the person's ranking."}]},
 {"id":"gp-handshake","q":"Grand plan: when another node connects to yours for the first time, must you approve it?","status":"open","lane":"plan",
  "detail":"Today any node of the same kind that can reach yours becomes a known node with no approval. Only the later request to join a household, organization or community is approved. The demo box is reachable from outside.",
  "options":[{"k":"A","t":"Approve each new node first. [desk rec]"},{"k":"B","t":"Accept any node as known. Approve only the join request."},{"k":"C","t":"Approve each new node, except nodes on a list the owner keeps."}]},
 {"id":"gp-workout-generator","q":"Grand plan: what does the workout feature ship with?","status":"open","lane":"plan",
  "detail":"The feature on the home assistant builds workouts automatically with logic a colleague wrote, and it reads two outside exercise catalogues. Those catalogues cannot enter the public code. The module here will have its own exercise list and a link field a person fills with a public video address.",
  "options":[{"k":"A","t":"Programs that a person writes or imports. No automatic builder at first. [desk rec]"},{"k":"B","t":"Also include the colleague's automatic builder, with his written permission to publish it."}]},
 {"id":"gp-dub-voice","q":"Grand plan: which voices may translated videos use?","status":"open","lane":"plan",
  "detail":"The translation pipeline can speak a translated script with a stock voice or with a copy of a real person's voice.",
  "options":[{"k":"A","t":"Stock voices only."},{"k":"B","t":"Each owner chooses. A copy of a real voice needs that person's consent, and the voice sample never enters the public code. [desk rec]"}]},
 {"id":"gp-post-platforms","q":"Grand plan: which outside platforms come first for scheduled posts?","status":"open","lane":"plan",
  "detail":"Each platform needs its own developer registration, entered by the node owner. Some need a long review or a paid plan.",
  "options":[{"k":"A","t":"Mastodon, Bluesky and YouTube first. [desk rec]"},{"k":"B","t":"Facebook, Instagram and Threads first."},{"k":"C","t":"YouTube and the Meta family together."}]},
 {"id":"atproto-depth","q":"How far does the node connect to the Bluesky network (the AT Protocol)?","status":"open","lane":"plan",
  "detail":"Posting out to Bluesky is already planned with the other platforms. The network also lets another program read a person's follows, and lets a person keep the account data on a server of their own. Each step is more work and more upkeep.",
  "options":[{"k":"A","t":"Post out and read in: your posts go there, and the accounts you follow show in your Statecraft feed. [desk rec]"},{"k":"B","t":"Post out only."},{"k":"C","t":"Also hold the account data on your own node, so the node is your home on that network."}]},
 {"id":"age-majority-bound","q":"What are the lowest and highest values the age of majority may be set to?","status":"open","lane":"plan",
  "detail":"The age of majority is now a setting. Its default is 18. An act of an encompassing place can change it. The code had no bound for it, so the desk set 16 to 21 for now. Voting and candidacy do not read this age.",
  "options":[{"k":"A","t":"16 to 21. [desk rec]"},{"k":"B","t":"18 only. The setting cannot be changed."},{"k":"C","t":"Other bounds. Write them in the notes."}]},
 {"id":"policy-endorse","q":"May people and organizations publicly endorse a bill or a law, the way they endorse a candidate?","status":"open","lane":"plan",
  "detail":"Today an endorsement names a candidate only. A person or an organization cannot put its name behind a bill or a law. Work row W-0700 waits for this answer.",
  "options":[{"k":"A","t":"Yes. Build it: a bill or law page lists its public endorsements. [desk rec]"},{"k":"B","t":"No. Endorsements stay for candidates only."},{"k":"C","t":"Later. Leave the row open and do not build it now."}]},
 {"id":"committee-split-law","q":"Does the seat law (no textbook method) also cover how committee seats are split between the two chambers?","status":"open","lane":"plan",
  "detail":"The seat law governs seats of places and legislatures. The committee code uses its own split between the two chambers of a legislature. Neither side changes without your word. Work row W-0701 waits for this answer.",
  "options":[{"k":"A","t":"Committee splits are a separate layer. Keep the committee code and say so in the law text. [desk rec]"},{"k":"B","t":"The seat law covers committees too. Change the committee code to match."}]},
 {"id":"subject-courts","q":"May a place have a second court for one subject, with its own district map?","status":"open","lane":"plan",
  "detail":"On 2026-08-04 you ruled that a court for one subject may have its own map. The code allows one court per place. Work row W-0711 waits for this answer: keep the ruling and build it, or keep one court per place.",
  "options":[{"k":"A","t":"Keep the ruling. Build subject courts with their own maps after the single-node work. [desk rec]"},{"k":"B","t":"One court per place. Close the row."}]},
 {"id":"article-community","q":"May a long article be published to a community audience?","status":"open","lane":"plan",
  "detail":"A post to a community goes to the public square as public speech. It cannot be edited or taken back there. An article can be edited and unpublished. So today an article goes to yourself, your household, an organization, a circle or the public, and not to a community.",
  "options":[{"k":"A","t":"Leave it. An article for a community is published as public. [desk rec]"},{"k":"B","t":"Allow it, and such an article cannot be edited or unpublished after."},{"k":"C","t":"Allow it as a separate community notice board that is not the public square."}]},
 {"id":"site-paid-how","q":"When a node hosts a site or a writer charges for a subscription, how is the money taken?","status":"open","lane":"plan",
  "detail":"The app has wallets and a ledger inside the community tools. Real money from a visitor needs an outside payment provider account that the node owner enters.",
  "options":[{"k":"A","t":"An outside payment provider that the node owner connects. Statecraft records who paid. [desk rec]"},{"k":"B","t":"The wallets inside Statecraft only."},{"k":"C","t":"Both: wallets between members, a provider for visitors."},{"k":"D","t":"No payment for now. Build the sites and the subscriptions free, add payment later."}]},
 {"id":"gp-calls","q":"Grand plan: how are voice calls placed?","status":"open","lane":"plan",
  "detail":"The phone page and the call words exist. No call is placed today.",
  "options":[{"k":"A","t":"Through a provider account that the node calls. [desk rec]"},{"k":"B","t":"Through a phone line program that runs on the node."}]},
 {"id":"gp-old-rows","q":"Grand plan: close the four old conference-period work rows?","status":"open","lane":"plan",
  "detail":"Four open rows date from the September conference: the conference walkthrough, the old phone wrapper, the old two-node check and the conference cloud-host fix. The plan has replaced each one.",
  "options":[{"k":"A","t":"Close them as no longer needed. [desk rec]"},{"k":"B","t":"Keep them open."}]},
 {"id":"gp-instructions-file","q":"Grand plan: add the node model and the December rulings to the project instructions file?","status":"open","lane":"plan",
  "detail":"The main instructions file was last changed on 2026-11-08. It does not record the node model or the 2026-12-12 rulings, and it still names an older phase as next. A short pointer section makes new sessions start from the current plan.",
  "options":[{"k":"A","t":"Yes. Add a short pointer section and correct the stale lines. [desk rec]"},{"k":"B","t":"No change."}]},
 {"id":"gp-merge-pages","q":"Grand plan: merge the pages that do the same job?","status":"open","lane":"plan",
  "detail":"Some pairs appear to overlap: two assistant-tools pages, two sharing pages, three message and room lists, five start pages. Each pair is compared side by side first.",
  "options":[{"k":"A","t":"Merge each pair into one page after the comparison. [desk rec]"},{"k":"B","t":"Keep them separate and only fix the menus."}]},
 # Lane home-shares (W-0723): the shape of the box in the car.
 {"id":"committee-zero-side","q":"On a small committee, may one of the two chambers hold no seat?","status":"open","lane":"plan",
  "detail":"You ruled that a committee keeps the proportion of the two chambers. On a small committee the share of the smaller chamber can round to nothing. Example: the chambers are 9 to 1 and the committee has 5 seats, so the split is 5 and 0. An older check in the code requires at least one seat for each chamber on a committee of 2 or more seats. Today that check wins, so such a committee is refused and cannot be created. Large legislatures have this ratio often.",
  "options":[{"k":"A","t":"Each chamber holds at least one seat on every committee of 2 or more seats. The larger chamber gives up one seat. [desk rec]"},{"k":"B","t":"Pure proportion. A chamber may hold no seat on a small committee."},{"k":"C","t":"Such a committee must be made larger, until both chambers hold a seat by proportion."}]},
 # Setup flow design 2026-12-14 (docs/architecture/FRESH_NODE_SETUP_FLOW.md).
 {"id": "sf-join-residency", "q": "Setup flow: When a person's box joins a community box, where does that person live in the community?", "status": "open", "lane": "setup", "detail": "Today an approved community join gives only a shared link. The person still declares a home only in places on their own box, because each box with the prebuilt map holds every place itself. A small box or helper box then has no way to live in the community's places. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Each box keeps its own places; a join only shares things"}, {"k": "B", "t": "Approval hands the matching places to the community box, so people declare there"}, {"k": "C", "t": "People on small and helper boxes declare on the community box; full boxes keep their own [desk rec]"}]},
 {"id": "sf-first-resident-wake", "q": "Setup flow: When the first resident is confirmed, should the place wake up at once?", "status": "open", "lane": "setup", "detail": "Today one confirmed resident wakes a place. It then gets a legislature, an election board and a real first election date. On a new home box, the owner alone would start a real election in their neighbourhood. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Wake at once with one resident, with a clear warning [desk rec]"}, {"k": "B", "t": "Wait until a set number of residents"}, {"k": "C", "t": "Ask the owner on the founding rules page"}]},
 {"id": "sf-account-default", "q": "Setup flow: Who may make an account on a new box by default?", "status": "open", "lane": "setup", "detail": "Today the default is open: anyone who can reach the box can make an account. No page sets it. The flow will show it in the household step and on the defaults page. An owner who skips the household step keeps the default. This also decides what a call guest sees: on a box that takes only invited people, a guest can still join the call but is not offered the account form. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Only people I invite [desk rec]"}, {"k": "B", "t": "Anyone who can reach the box (today)"}, {"k": "C", "t": "Nobody until I change it"}]},
 {"id": "sf-home-confirm", "q": "Setup flow: On a new box, should a declared home be confirmed at once?", "status": "open", "lane": "setup", "detail": "Today a new box confirms a home only after the person checks in from home over 30 days. Until then the person cannot vote or stand, the place cannot wake, and the community wallet stays closed. Instant confirmation lets the owner see the community work on the first day, but anyone could claim any home. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Wait the 30 days, and show the days left on the Finish card"}, {"k": "B", "t": "Confirm at once on every new box"}, {"k": "C", "t": "Ask the owner on the founding rules page [desk rec]"}]},
 {"id": "sf-guest-speak", "q": "Setup flow: In a formal public meeting (chamber, court, committee, public board), when may a call guest speak?", "status": "open", "lane": "setup", "detail": "A call guest is a person with no account who typed a name. In a private or household call the host admits each guest, so this is only about formal public meetings. Today any signed-in person who joins a public meeting call can turn on a microphone at once. The host can remove a guest in every option. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "A guest hears, chats and raises a hand. The microphone and camera open when the presiding officer recognizes the hand [desk rec]"}, {"k": "B", "t": "A guest may turn on microphone and camera at once, the same as a signed-in visitor"}, {"k": "C", "t": "Guests in formal public meetings only listen and chat. Speaking needs an account"}]},
 {"id": "sf-guest-stranger", "q": "Setup flow: May a person with no account and no invitation link join the call of a public meeting?", "status": "open", "lane": "setup", "detail": "Today a person with no account can read a public meeting page and watch its broadcast, but cannot join the call. A guest link from a host will let a named person in. This question is about a stranger who finds the page with no link. Letting them in makes public meetings easy to attend. It also lets anyone on the internet take a place in the call of a box that is reachable from outside. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "No. A stranger watches the page or the broadcast. Joining the call needs a guest link or an account [desk rec]"}, {"k": "B", "t": "Yes, and the presiding officer admits each one"}, {"k": "C", "t": "Each community host decides with one switch, off at the start"}]},
 {"id": "sf-home-connection-owner", "q": "Setup flow: Who should own a connection that the whole home uses?", "status": "open", "lane": "setup", "detail": "Today the link to the home's devices, the TV and speaker links and a media account belong to the one person who typed them. If that person leaves or closes the account, the home loses them. A household can already own a domain and a payment account, but not these. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Keep them with the person who set them up"}, {"k": "B", "t": "Let the household own them, so every adult in the home can use and repair them [desk rec]"}, {"k": "C", "t": "The person owns them and shares them with the household by one switch"}]},
 {"id":"travel-box-shape","q":"Is the box in the car a screen of your home node, or a node of its own?","status":"open","lane":"plan",
  "detail":"A car is often far from home, with a weak signal or none. If the car box is only a screen of the home node, it shows nothing new and saves nothing while home is out of reach. If it is a node of its own, it keeps working alone and catches up with the home node when it can reach it again. The catch-up part is built either way: the same event or task changed in both places comes back once, and a change made in both places shows you a card to choose.",
  "options":[{"k":"A","t":"A screen of the home node. It needs the home node to be reachable. With no signal it shows the last thing it loaded and cannot save new things."},{"k":"B","t":"A node of its own. It works alone in the car, keeps what you add, and catches up with the home node when it is back in reach. It needs its own setup and its own care. [desk rec]"}]},
 {"id":"voyager-os-install","q":"Four-box plan: who starts the Debian install on Voyager?","status":"open","lane":"plan",
  "detail":"Voyager runs Ubuntu today and answers the desk over the network. A new operating system needs a start from outside the old one. The safe way is a USB stick that you plug in once. The desk can also start the installer from the running system with no stick. If that fails, Voyager stays dark until someone plugs in a stick. Either way the install asks no questions and the desk takes over when it ends.","options":[
   {"k":"A","t":"You write one USB stick from a file the desk prepares, plug it into Voyager and start it once. The desk does the rest. [desk rec: one short step, and a failure cannot leave the box dark]"},
   {"k":"B","t":"The desk starts the installer from the running system with no stick. You keep a stick ready in case it fails."},
   {"k":"C","t":"Wait for a network KVM, then the desk does every install on every box."}]},
 {"id":"demo-home-after-defiant","q":"Four-box plan: what happens to the public demo when Defiant is wiped?","status":"open","lane":"plan",
  "detail":"Defiant serves demo.worldofstatecraft.org today. Defiant is the fourth box to be wiped, after Voyager, Vinculum and Discovery are good. The answer is not needed before then. The full copy of the demo is on the archive drive.","options":[
   {"k":"A","t":"The public demo address points to one of the real boxes, with a guest mode and no private data."},
   {"k":"B","t":"The public demo moves to a rented cloud machine, restored from the archive."},
   {"k":"C","t":"The public demo ends when Defiant is wiped. It returns later if needed."},
   {"k":"D","t":"Decide when the three other boxes are good. [desk rec: nothing waits on it now]"}]},
 {"id":"sf-founding-window","q":"Setup flow: A home box finishes its personal setup first and sets up its community later. May the owner still take the founding roles then?","status":"open","lane":"setup",
  "detail":"Today the founding window closes when the personal part of setup ends. The community part comes after it. On the page for founding roles and channels, the channels that the owner can turn on alone still turn on. The channels that the community governs show as locked, with a link to the operator console. So a home box that starts its community later cannot take those founding roles in setup. After setup, each governed channel can still be asked for through the normal request and consent path. The founding roles let the first owner run the governed channels until the community seats its own people. Rubric: /workspace/rubric on Defiant.","options":[
   {"k":"A","t":"Keep the window open until the community part of setup is finished. Only the owner of the box can use it. [desk rec]"},
   {"k":"B","t":"Keep it as it is. The window closes when the personal part ends. A community set up later asks for each governed channel through the normal request and consent path."},
   {"k":"C","t":"Close the window at the personal end, and let the owner open it again one time from the community setup."}]},
 {"id":"sf-small-box-install","q":"Setup flow: What should happen when a person installs on a small computer with 4 GB of memory or less?","status":"open","lane":"setup",
  "detail":"The full install needs more memory than a 4 GB board has, so on a first install it stops with a clear message. The light install fits, but it downloads a published release, and no release is published yet. So today a small board cannot be installed at all. This touches Vinculum and Discovery, which you ruled are light satellite boxes. Publishing a release is a step on the project page that you or the desk take once per version. Rubric: /workspace/rubric on Defiant.","options":[
   {"k":"A","t":"Publish a light release, so small boards use the light install. The full install keeps its stop. [desk rec]"},
   {"k":"B","t":"Keep the stop. Small boards wait until a release exists."},
   {"k":"C","t":"Let the full install run on a small board with smaller limits for each part. Parts can stop under load and start again."}]},
 {"id":"sf-fleet-update-source","q":"Setup flow: When the boxes of a home update, should they take the newest work or only a published version?","status":"open","lane":"setup",
  "detail":"The fleet tool moves each box to the newest work. It checks the box after the move and goes back to the old version when a step fails. A published version would be a fixed, tested point that every box takes at the same time. No published version exists yet. Your boxes are updated with the newest work today, by your order of 2026-12-16. Boxes of other people, such as Glendora and Barcelona, come later. Rubric: /workspace/rubric on Defiant.","options":[
   {"k":"A","t":"Newest work for the boxes of the operator. Published versions only for the boxes of other people, from the first release. [desk rec]"},
   {"k":"B","t":"Newest work for every box, with the return to the old version as the safety."},
   {"k":"C","t":"Published versions only, for every box. Updates wait until the first release."}]},
 {"id": "home-services-host", "q": "Which box hosts Home Assistant, Zabbix and UniFi?", "status": "open", "lane": "home", "detail": "Home Assistant runs the lights and the sensors. Zabbix watches the boxes and the network and sends the alerts. UniFi runs the network devices. All three ran on Vinculum. Vinculum is wiped, so they do not run now. Their backups are on a drive that is not connected. They must be on all the time. Voyager is the first real box and stays on. Voyager has 8 GB of memory. Its memory plan already gives 6298 MB to Statecraft parts (the database 1797 MB, the clock 576 MB and text to speech 256 MB among them). That leaves about 1.8 GB for the system. The three services need memory of their own, so on Voyager some Statecraft parts get less or the plan changes. Defiant cannot be wiped until Voyager is good. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Voyager, now. It is the first real box and it stays on. The desk makes room in its memory plan. [desk rec]"}, {"k": "B", "t": "Defiant, after its wipe. They stay off until then."}, {"k": "C", "t": "Vinculum again."}, {"k": "D", "t": "Not on the four boxes. A separate small machine runs them."}]},
 {"id": "voyager-public-name", "q": "Which web name does Voyager get, so outside accounts can return to it after sign-in?", "status": "open", "lane": "accounts", "detail": "Google, Meta, LinkedIn, TikTok, Twitch, Reddit, X and Microsoft send a person back to the node after sign-in. Each one accepts only a secure web name (https) that you write into the app at that company. Voyager has only a home network address now, and the companies refuse that. The name must exist before you make the apps, or each app needs an edit later. Stream keys, a Discord webhook, Twilio, Stripe test keys and the Cloudflare token need no name and can be entered now.", "options": [{"k": "A", "t": "A name on a household domain through a Cloudflare tunnel, for example voyager.yourdomain. You give the domain and enter one Cloudflare token on Voyager. [desk rec]"}, {"k": "B", "t": "A name on a Coalition or community domain through a Cloudflare tunnel."}, {"k": "C", "t": "No name yet. Only the connections that need no return address are tested now."}]},
 {"id": "helper-box-sign-in", "q": "Who may sign in on a helper box with their account from the main box?", "status": "open", "lane": "two-box", "detail": "Today a helper box has its own accounts. In the 2026-12-17 test the same owner was made by hand on both boxes. The main box can vouch for a person, so the password never leaves the main box and no account is copied. The open point is who gets this. A person who signs in this way needs the main box to be on at sign-in. A session that is already open keeps working.", "options": [{"k": "A", "t": "Only the owner of the two boxes."}, {"k": "B", "t": "Every member of the owner's household on the main box. [desk rec]"}, {"k": "C", "t": "Anyone with an account on the main box."}]},
 {"id": "helper-box-media-away", "q": "When a helper box is away from home, how does it play media from the main box?", "status": "open", "lane": "two-box", "detail": "At home the helper box shows the owner's library of the main box, and the player reads the file straight from the main box. This is being built now for the owner's own library. Away from home the player can reach the main box only when the main box has a public name. The other ways put load or copies on the helper box.", "options": [{"k": "A", "t": "Straight from the main box through its public name. Nothing is kept on the helper. [desk rec]"}, {"k": "B", "t": "Through the helper box, which passes the file on."}, {"k": "C", "t": "The helper box keeps copies of chosen items for use with no connection."}]},
 {"id": "design-round-direction", "q": "Which way does the design round go?", "status": "open", "lane": "ui", "detail": "The screens work but they do not look like one product. There are two menu bars, plain setup lists, and no clear split between me, my household, my organizations and my community. The desk can make clickable page designs and flow charts itself; no outside design tool is needed. The colors stay. Every way starts with the same reading of all screens in the code, which runs now. The choice is what comes after it.", "options": [{"k": "A", "t": "Frame first. One menu, four spaces (Me, Household, Organizations, Community), three screen sizes (small touch, monitor, TV), then the first-start welcome with a voice, one step at a time. You review clickable designs before any build. Pitch material comes from the approved designs. [desk rec]"}, {"k": "B", "t": "Welcome first. Only the first-start flow is designed and built now. The other screens stay as they are until later."}, {"k": "C", "t": "Pitch first. Storyboard, deck and a printed tour are made now from designs of the target look. The build follows."}, {"k": "D", "t": "An outside design tool makes the look. The desk builds what you bring back."}]},
 {"id": "crawler-rules", "q": "Should search engines and AI crawlers stay off the deep pages of the public demo?", "status": "open", "lane": "ops", "detail": "Search engines and AI crawlers read the public demo on their own. On 2026-12-13 two of them read about 50 deep pages a minute. Each deep page reads the disk, so this slows the box for real people. Today the demo lets every crawler read every page. A short public file can ask them to stay off the deep pages. Well-behaved crawlers follow it. The front pages can stay open so people still find the demo. Rubric: /workspace/rubric on Defiant.", "options": [{"k": "A", "t": "Ask them to stay off the deep pages and keep the front pages open. [desk rec]"}, {"k": "B", "t": "Block all crawlers from every page."}, {"k": "C", "t": "Leave it as it is."}]},
 {"id": "flow-practice-training", "q": "Does finishing a practice flow count as the training for a role?", "status": "open", "lane": "flows", "detail": "Today a role that files a form (an advocate, a legislator, a chair) needs its training first, and the training is a quiz. The guided flows add a practice run of each act with the other people simulated and nothing written to the record. The question is whether a finished practice run with its check questions passed opens the same door as the quiz. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Yes, when its check questions pass. [desk rec]"}, {"k": "B", "t": "No, the quiz stays the only way."}, {"k": "C", "t": "Both are needed."}]},
 {"id": "flow-voice-only-acts", "q": "Which real acts may be done by voice alone, in the car or on a speaker?", "status": "open", "lane": "flows", "detail": "The guided flows will speak every step, so a person can follow one with no screen. Some acts change the record: a vote in a chamber, a filing, a signature on a petition. On a speaker or in the car nobody sees the card that names the act before it happens. The ballot keeps its own rule. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "None. A real act ends on a screen. [desk rec]"}, {"k": "B", "t": "Rights acts other than the ballot."}, {"k": "C", "t": "Any act, after a spoken read-back and a spoken yes."}]},
 {"id": "flow-office-offer", "q": "When a person gains an office, how is the guided flow offered?", "status": "open", "lane": "flows", "detail": "When a person is seated (a legislator, a judge, a juror, a board member), the app can offer the flow for that office: the first day, the oath, the first vote. Today nothing is offered. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "A card on the home and in Your offices. [desk rec]"}, {"k": "B", "t": "It opens full screen once, with Skip."}, {"k": "C", "t": "Only a notice."}]},
 {"id": "flow-witness", "q": "A witness has no summons and no recorded testimony act today. What is built?", "status": "open", "lane": "flows", "detail": "You named witnesses among the people the guided flows must teach. In the app today a witness is only a person who speaks in the live court room. There is no summons and no testimony kept in the case record. The founding text and the roles chart do not name a witness either. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Build a summons and a recorded testimony act."}, {"k": "B", "t": "The witness stays a person in the live room for now. [desk rec]"}]},
 {"id": "flow-founding-text", "q": "May the founding text be shown inside the app beside the steps, while it is still advisory and behind the code?", "status": "open", "lane": "flows", "detail": "A guided step can show the part of the founding text and the law in force that it follows. You ruled that the founding text is advisory: the app has moved past it in places, and its words are yours to change. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Yes, with a line that says the app's rules are the ones in force. [desk rec]"}, {"k": "B", "t": "Only the law in force is shown."}, {"k": "C", "t": "Wait until the text is brought up to date."}]},
 {"id": "voice-ballot-kinds", "q": "You ruled that the assistant may carry a person's election ballot. Does the same hold for a referendum ballot and for a board-chair ballot?", "status": "open", "lane": "voice", "detail": "Today the assistant refuses both. The election ballot goes through an approval card and the assistant keeps nothing outside the person's space. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Yes, the same rule and the same approval step for all three. [desk rec]"}, {"k": "B", "t": "Referendum yes, board-chair no."}, {"k": "C", "t": "No, only the election ballot."}]},
 {"id": "term-early-end-date", "q": "When a term ends early, does the term record keep its first planned end date?", "status": "open", "lane": "law", "detail": "A test holds that the end date of a term is written once and never changed. Two parts of the app changed it when a court was dissolved or a middle layer closed. They now only mark the term as ended, and the planned end date stays. The day the term really ended is in the audit record. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Keep the planned end date. The real end is in the audit record. [desk rec]"}, {"k": "B", "t": "The term record also shows the real end day in a second field."}, {"k": "C", "t": "Allow the end date to be changed on an early end."}]},
 {"id": "one-constituent-conversion", "q": "A place has one member place below it. Does one yes from that member place pass its part of a change to an elected executive or an elected court?", "status": "open", "lane": "law", "detail": "The change needs a two-thirds vote of the member places. Your ruling of 2026-09-20 says a body of one or two decides by all of its members. The code applies that here too, so with one member place a single yes passes this part. Two tests held the old number and now follow the ruling. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Yes. The ruling covers this case. [desk rec]"}, {"k": "B", "t": "No. The ruling covers chambers only. State the rule for member places."}]},
 {"id": "fingerprint-election-lifecycle", "q": "The election timing code is not in the list that marks which rule code an election ran under. Add it?", "status": "open", "lane": "law", "detail": "Each election records a mark of the protected rule code it ran under. The list still names a file that no longer exists, and the file that replaced it (election triggers and cycles) is not in the list. Adding it changes the mark one more time. Elections that ran under the earlier marks still certify. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Add it now. [desk rec]"}, {"k": "B", "t": "Leave the list as it is."}]},
 {"id": "vote-counts-as-present", "q": "A member votes but is not marked present. Does the vote count toward quorum?", "status": "open", "lane": "law", "detail": "Found while the chamber-vote guided flow was built. Quorum of a session vote counts the members marked present. Casting a vote does not mark a member present. So a vote where every member votes yes can fail on quorum. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "A member who votes is counted as present for that vote. [desk rec]"}, {"k": "B", "t": "Keep it. A member must be marked present first, and the page says so."}]},
 {"id": "floor-vote-closing", "q": "A floor vote stays open until every member able to vote has voted. Does it need a closing time?", "status": "open", "lane": "law", "detail": "Found while the chamber-vote guided flow was built. No deadline closes a floor vote today. One member who does not vote keeps it open. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "The vote closes at a time the Speaker sets when it opens, with a default. [desk rec]"}, {"k": "B", "t": "The vote closes when the result can no longer change."}, {"k": "C", "t": "Keep it open until all have voted."}]},
 {"id": "court-order-panel-seat", "q": "Any judge of the court can file a hearing order, a ruling or a deliberation order on a case. Must it be a judge on that case's panel?", "status": "open", "lane": "law", "detail": "Found while the court-hearing guided flow was built. Three court orders check for a seat on the court. Only the verdict checks for a seat on the case's panel. A ruling on a motion also does not check that a motion exists. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Only a judge on the case's panel, and a ruling needs a motion. [desk rec]"}, {"k": "B", "t": "Any judge of the court, as today."}]},
 {"id": "panel-votes-per-judge", "q": "One judge types the panel's for and against counts for a verdict. Does each judge record a vote?", "status": "open", "lane": "law", "detail": "Found while the court-hearing guided flow was built. Today one judge on the panel enters both counts. The other judges record nothing. Rubric: /workspace/rubric.", "options": [{"k": "A", "t": "Each judge on the panel records a vote, and the app counts them. [desk rec]"}, {"k": "B", "t": "Keep it. One judge enters the counts."}]},
 {"id": "speaker-puts-question", "q": "The Speaker cannot put a question to a vote or close a vote. Is that right?", "status": "open", "lane": "law", "detail": "A member's motion opens the vote. The vote closes by itself when every member except the Speaker has voted. The Speaker opens and closes the sitting, publishes the quorum count and breaks a tie. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. Members move questions, and the vote closes when all have voted. [desk rec]"}, {"k": "B", "t": "Give the Speaker an act that puts a moved question to the vote."}, {"k": "C", "t": "Give the Speaker an act that closes a vote after a set time, with members who did not vote counted as absent."}]},
 {"id": "committee-vote-needs-meeting", "q": "A committee vote can be cast when no committee meeting is open. Must a meeting be open?", "status": "open", "lane": "law", "detail": "The committee vote is not tied to a meeting. A member can vote on a bill in committee at any time. Meetings have their own call, open and adjourn acts and their own minutes. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "A committee vote needs an open meeting of that committee. [desk rec]"}, {"k": "B", "t": "Keep it. A committee may vote at any time, and meetings are for discussion and the record."}, {"k": "C", "t": "The committee chooses its own rule."}]},
 {"id": "petition-signature-public", "q": "Is the list of people who signed a petition public?", "status": "open", "lane": "law", "detail": "The code calls a signature public participation. The petition page shows only the count, not the names. The guided flow tells the person what a signature means, so it must say the true thing. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Public. Show the names on the petition page, and tell the person before they sign. [desk rec]"}, {"k": "B", "t": "Count only. Names are kept for checking and are never shown."}, {"k": "C", "t": "The signer chooses for each signature."}]},
 {"id": "advocate-files-on-any-case", "q": "Any advocate registered at a court can file a motion or evidence on any case of that court. Should only the advocates of the case file?", "status": "open", "lane": "law", "detail": "The filing gate checks that the person is an advocate registered at the court of the case. It does not check that the person is an advocate named on that case. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Only an advocate named on the case, for one of its parties, may file. [desk rec]"}, {"k": "B", "t": "Keep it. Any advocate of the court may file, and the judge rules on standing."}, {"k": "C", "t": "Named advocates file freely. Another advocate may ask the judge for leave to file."}]},
 {"id": "residency-consent-under-instant", "q": "A residency declaration demands consent to location check-ins even when the box confirms residency at once and takes no check-in. Keep that?", "status": "open", "lane": "law", "detail": "With the instant rule on, no check-in is ever taken, but the declaration is refused without the check-in consent. The service also sends the consent as given every time. A person agrees to something that does not happen. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Ask for check-in consent only when the box uses check-ins to confirm residency. [desk rec]"}, {"k": "B", "t": "Keep it. Consent is asked always, so a later change of the rule needs no new consent."}, {"k": "C", "t": "Ask always, but the page says plainly that this box takes no check-ins now."}]},
 {"id": "voice-real-civic-act", "q": "May a person do a real civic act by voice alone, with no screen?", "status": "open", "lane": "ui", "detail": "Guided flows now run by voice. Practice runs fully by voice. A real act that files a civic form (a vote in a chamber, a motion, a signature) makes an approval card that the person confirms on a screen. A real ballot always goes to a screen, because the ranking is secret. One place in the code holds this gate. Voice has no proof of who speaks yet. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep the screen approval for every real civic act until a voice can prove who speaks. [desk rec]"}, {"k": "B", "t": "Allow by voice the acts that are public anyway (a floor vote, attendance), after a spoken confirmation. Secret and signed acts stay on a screen."}, {"k": "C", "t": "Allow every real act by voice except a ballot."}]},
 {"id": "witness-testimony-record", "q": "Witness testimony is not kept anywhere. Should it be recorded?", "status": "open", "lane": "law", "detail": "A witness takes the stand in the live court room. No form and no table stores what the witness says. The state of the room is held for a short time only. The code comments say testimony is formally recorded or sealed, but no code does it. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Record it: a judge files a testimony record on the case (who, when, a summary or the transcript), and a judge can seal it. [desk rec]"}, {"k": "B", "t": "Keep the room live only. The judge's findings are the record."}, {"k": "C", "t": "Record that the witness testified, with no content."}]},
 {"id": "juror-after-screening", "q": "A juror answers the screening questions and then nothing moves them forward. Build the rest of jury service?", "status": "open", "lane": "law", "detail": "No code clears, seats or discharges a juror. Jurors do not appear in the court room list. A judge types the jury's verdict for them. The guided flow for a juror therefore ends at screening in real use. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Build it: the judge clears and seats jurors, seated jurors enter the room, each juror records a vote, the jury's verdict comes from those votes. [desk rec]"}, {"k": "B", "t": "Build seating and the room list only. The judge still records the verdict the jury reports."}, {"k": "C", "t": "Leave it. Juries are not needed for the first real use."}]},
 {"id": "appeal-window-and-opinion", "q": "The judge's opinion closes the case, and a closed case cannot be appealed. When may a party appeal?", "status": "open", "lane": "law", "detail": "Today an appeal can be filed only after the verdict and before the judge files the opinion. A judge who files the opinion at once leaves no time to appeal. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "An appeal may be filed for a set number of days after the opinion. The case closes when that time ends with no appeal. [desk rec]"}, {"k": "B", "t": "Keep it. The party appeals between the verdict and the opinion."}, {"k": "C", "t": "An appeal may be filed at any time after the verdict, with no end."}]},
 {"id": "legislature-answers-order", "q": "A chamber has no act that strikes or overrides an executive order. Only a court can. Is that right?", "status": "open", "lane": "law", "detail": "The scope check stops an order that reaches outside the executive's power before it is issued. After issue, a court can strike it through a challenge. The legislature can pass a law, but it has no direct act on an order. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The legislature answers with a law, and a court strikes an unlawful order. [desk rec]"}, {"k": "B", "t": "Add an act: the legislature strikes an order by an ordinary majority of all serving members."}, {"k": "C", "t": "Add an act: the legislature strikes an order by a supermajority."}]},
 {"id": "bill-readings", "q": "A bill has no readings. A member introduces it, a member's motion refers it to a committee, and it goes to a floor vote. Add readings?", "status": "open", "lane": "law", "detail": "There is no first, second or third reading and no automatic referral. The steps are: introduce, refer by motion, committee vote and report, floor vote. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The steps are simple and each one is an act a person files. [desk rec]"}, {"k": "B", "t": "Refer every introduced bill to a committee automatically, by its subject."}, {"k": "C", "t": "Add readings with a set time between them, so members and residents can read a bill before the vote."}]},
 {"id": "first-start-who-may-begin", "q": "Who may begin the first setup of a new box when two devices reach it at once?", "status": "open", "lane": "ui", "detail": "Before any account exists, the setup now belongs to the first device that changes it. A second device sees a wait page. A device on the home network can take the setup from a device outside it at once. A hold that is not used for 10 minutes can be taken by another device. A home device that has only a public IPv6 address, or a Tailscale address, counts as outside the home. A cloud box has no home network, so the first device to arrive holds it.", "options": [{"k": "A", "t": "Keep this rule. [desk rec]"}, {"k": "B", "t": "The installer prints a short setup code. A device must give the code to begin. The box's own screen needs no code."}, {"k": "C", "t": "Only a device on the home network may begin. A cloud box is set up through the installer's command line."}]},
 {"id": "referendum-non-voter", "q": "A resident who does not vote in a referendum counts as a no. Keep that?", "status": "open", "lane": "law", "detail": "The result is measured against all residents of the place, not against the votes cast. A person who stays home has the same effect as a person who votes no. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. A change needs the yes of a set share of all residents. [desk rec]"}, {"k": "B", "t": "Count only the votes cast, with a minimum turnout for the result to stand."}, {"k": "C", "t": "Count only the votes cast, with no minimum."}]},
 {"id": "emergency-renewal-window", "q": "Emergency powers can be renewed only in the last 14 days before they end. The 14 days is a plain setting of the box, not a constitutional setting. Where does it belong?", "status": "open", "lane": "law", "detail": "The 90 day ceiling is a constitutional setting. The renewal window is read from the box configuration, so an operator of a box can change it without an act. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Make it a constitutional setting, changed only by an act, with 14 days as the default. [desk rec]"}, {"k": "B", "t": "Keep it as a box setting."}, {"k": "C", "t": "Remove the window. A renewal may be voted at any time while the power is in force."}]},
 {"id": "referendum-residency-level", "q": "A referendum vote needs residency in that exact place. A resident of a town inside a county cannot vote in the county's referendum through the town. Is that right?", "status": "open", "lane": "law", "detail": "Elections use the person's association with every place above their home. The referendum vote checks the exact place only. The two acts treat the same resident differently. Found while the guided flows were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "A resident of any place inside the referendum's place may vote, the same as in an election. [desk rec]"}, {"k": "B", "t": "Keep it. Only a person whose home is recorded at that exact place votes."}]},
 {"id": "org-board-ten-seats", "q": "An organization board election with 10 or more seats of one side cannot open. How are the seats elected?", "status": "open", "lane": "law", "detail": "The code makes one race for each 9 seats of a side. The database allows one at-large race of a kind in one election. A board with 10 worker seats therefore cannot hold its election. Found by the audit of database rules against the code (2026-12-19). The path fails today. No rule was changed.", "options": [{"k": "A", "t": "One at-large race for all seats of a side, whatever the number. [desk rec]"}, {"k": "B", "t": "Several races of at most 9 seats, each with a group number."}, {"k": "C", "t": "A board side holds at most 9 seats."}]},
 {"id": "member-wins-second-seat", "q": "A sitting member wins a special election for another seat of the same legislature. The member cannot be seated. What happens?", "status": "open", "lane": "law", "detail": "A person holds one current seat in a legislature. The win cannot be written while the first seat is current. Found by the audit of database rules against the code (2026-12-19). The path fails today. No rule was changed.", "options": [{"k": "A", "t": "The first seat ends when the win is certified. The first seat is then filled by countback. [desk rec]"}, {"k": "B", "t": "A sitting member may not stand for another seat of the same legislature unless the member resigns first."}, {"k": "C", "t": "The member chooses one seat within a set number of days."}]},
 {"id": "two-proposals-one-office", "q": "Two members each propose the same single office (the administrative office, or a department of one name) while none exists. Both votes can pass. The second fails when it closes. What is the rule?", "status": "open", "lane": "law", "detail": "Only one such office can exist. The second act passes its vote and then cannot be applied. Found by the audit of database rules against the code (2026-12-19). The path fails today. No rule was changed.", "options": [{"k": "A", "t": "Refuse a second proposal while one is open. The member is told which proposal is open. [desk rec]"}, {"k": "B", "t": "Allow both. The second closes as passed but not applied, with the reason recorded."}]},
 {"id": "org-race-needs-residency", "q": "A vote or a candidacy in an organization's board race needs residency in a place. Is that right?", "status": "open", "lane": "law", "detail": "The ballot and candidacy forms are gated by the civic voter and candidate roles, and both roles come from residency. A member or worker with no recorded home cannot vote for the board of their own organization. Found while the organization guides were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Membership or employment in the organization is enough. Residency is not needed for a board race. [desk rec]"}, {"k": "B", "t": "Keep it. A person needs residency to vote or stand in any race."}]},
 {"id": "org-endorses-unchecked", "q": "An organization may endorse a candidacy the election board has not checked. A person may not. Which rule holds for both?", "status": "open", "lane": "law", "detail": "A person's endorsement is refused until the election board has checked the candidacy. An organization's endorsement is accepted before that. Found while the organization guides were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Both wait until the election board has checked the candidacy. [desk rec]"}, {"k": "B", "t": "Both may endorse as soon as the candidacy is registered."}, {"k": "C", "t": "Keep the difference."}]},
 {"id": "agreement-change-accept", "q": "In an agreement, the party who proposed a change may accept it alone. Accepting a change clears every signature. Is that right?", "status": "open", "lane": "law", "detail": "Any party may accept a proposed change, the proposer included. After an accepted change, all parties must sign again. Found while the organization guides were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Only another party may accept a change. All signatures clear and all sign again. [desk rec]"}, {"k": "B", "t": "Keep it. Any party may accept, because nothing binds until all have signed again."}, {"k": "C", "t": "Every other party must accept a change before it enters the text."}]},
 {"id": "endorsement-withdraw-late", "q": "An endorsement cannot be withdrawn after the candidacy stops standing (elected, lost or withdrawn). Is that right?", "status": "open", "lane": "law", "detail": "The public record keeps the endorsement for good once the race is over for that candidate. Found while the organization guides were built (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The record of who endorsed whom in a finished race is history. [desk rec]"}, {"k": "B", "t": "An endorser may always withdraw. The record shows the endorsement and the date it was withdrawn."}]},
 {"id": "acquittal-appeal", "q": "The appeal form accepts an appeal of a criminal acquittal. The case page says an acquittal cannot be appealed. Which is the rule?", "status": "open", "lane": "law", "detail": "A not-guilty verdict sets the case to decided, and any decided case can be appealed by a party. The appeal form does not read the verdict or the double jeopardy lock. Found when every guided flow was read against the code (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Refuse it. A not-guilty verdict is final and no party may appeal it. [desk rec]"}, {"k": "B", "t": "Only the accused side may appeal a criminal case. The accusing side never may."}, {"k": "C", "t": "Keep the code. Change the page text."}]},
 {"id": "end-box-link", "q": "An approved link between two boxes has no way to end it. When an owner ends a link, what happens to a place whose authority this box gave the other box?", "status": "open", "lane": "mesh", "detail": "A link may carry the authority for a place. No code path ends a link today. Shares of single things already end on their own page. Found when every guided flow was read against the code (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Refuse to end the link until the authority is taken back. The owner is told what to take back first. [desk rec]"}, {"k": "B", "t": "End the link and take the authority back at once."}, {"k": "C", "t": "End the link and leave the authority with the other box until a settlement."}]},
 {"id": "spoken-ballot-readback", "q": "By voice, the box reads a ballot choice back to the person before the cast. It does this only in a turn marked private, and a real cast always finishes on a screen. May a choice be read back aloud at all?", "status": "open", "lane": "voice", "detail": "The ranked ballot and the referendum both read the choice back in practice so the person can confirm it. Another person in the room can hear it. Found when every guided flow was read against the code (2026-12-19). The code works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The read-back is in practice and in private turns only. [desk rec]"}, {"k": "B", "t": "Never read a choice back. The box says only that it holds a choice and asks to confirm."}, {"k": "C", "t": "Read back only when the person asks."}]},
 {"id": "training-gate-doubtful-forms", "q": "A role holder must pass the short training of the role before the first act of the role. Three forms are not clearly acts of one role. Does the training apply to them?", "status": "open", "lane": "ui", "detail": "The three forms are open to a person with no training today. One: the form that adds, renames or retires the standing rooms of a legislature or a court. The Speaker, office staff and judges all file it, and rooms are infrastructure. Two: the form of a public borrowing. Any person may lend with it, and a treasury officer draws and repays with the same form. Three: the order of a justice of a closed court that moves a waiting case to another court. The seat of that justice has ended. Every other form now has a recorded answer in config/cga/education.php, and a test fails for a new form with no answer (2026-12-19).", "options": [{"k": "A", "t": "Leave all three open. None is clearly an act of one role. [desk rec]"}, {"k": "B", "t": "Ask for the training for the draw and the repayment of a borrowing only. Lending stays open to any person."}, {"k": "C", "t": "Ask for the training for all three. For the rooms form each filer needs the training of the filer's own role."}]},
 {"id": "practice-sample-training", "q": "In practice, a sample office holder is given a sample training record so the training gate lets the practice act through. A standing constitutional test says only the engine and one reader may name the training gate, and it fails on this file. What is the rule for practice?", "status": "open", "lane": "law", "detail": "The practice world reads the gate (it does not enforce it) and writes a sample training record inside the rehearsal. The record is rolled back with the rehearsal. A real act of the same person still needs the real training. The test (EducationNoGateTest, only the engine consults the gate) has failed since the first guided flow wave; it was outside the test sets the desk ran, so it was found on 2026-12-19. The desk did not change the test.", "options": [{"k": "A", "t": "Allow it. Add the practice world to the test's list of files that may read the gate. It may never enforce it. [desk rec]"}, {"k": "B", "t": "Practice may not write a training record. An untrained person in practice is told to take the training first."}, {"k": "C", "t": "Practice skips the gate by a rule inside the engine, with no sample record."}]},
 {"id": "self-endorsement", "q": "A candidate tries to endorse the candidate's own run for office. Today the app refuses it. May a person endorse themselves?", "status": "open", "lane": "law", "detail": "Any person or organization may endorse any candidate at any time (your ruling of 2026-12-19). One refusal was left in the app: a person and the person's own candidacy. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Yes. A person may endorse themselves."}, {"k": "B", "t": "No. Keep the refusal."}]},
 {"id": "double-jeopardy-claim", "q": "A person was tried once. On appeal, or in a new case, that person believes the same act is being tried again. How does the person raise it?", "status": "open", "lane": "courts", "detail": "The app already stops a second criminal case for the same act and limits what an appeal may do. No way exists for a person to tell the court that the rule is being broken. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "A claim to the court on the case, normally filed by the defense, decided by the judges of the case."}, {"k": "B", "t": "No claim. The app's own checks are enough."}]},
 {"id": "panel-odd", "q": "A case is heard by a group of judges. May that group ever be an even number, so that a vote can tie?", "status": "open", "lane": "courts", "detail": "The judges of a case each record a vote and the app counts them. A tie would leave the case with no result. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Never even. Always odd."}, {"k": "B", "t": "Even is allowed; a tie rule is needed."}]},
 {"id": "jury-not-agree", "q": "A jury must all agree to give a verdict. The jurors of a case do not agree and will not. Today the case waits with no end. What ends it?", "status": "open", "lane": "courts", "detail": "A juror may change the vote, so a jury can keep talking. Nothing ends a jury that stays split. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The judge decides: more time, a new jury, or an end of the case."}, {"k": "B", "t": "A fixed rule ends it (for example a time limit or a count of votes)."}]},
 {"id": "appeal-time-limit", "q": "A case closed two years ago. A party files an appeal today and the app accepts it. Is there a last day to appeal?", "status": "open", "lane": "courts", "detail": "Today a closed case can be appealed at any time. The full design of appeals is deferred by your word. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "A setting that a legislature can change; no fixed number in the app."}, {"k": "B", "t": "A fixed number of days in the app."}, {"k": "C", "t": "No limit."}]},
 {"id": "why-notes-default", "q": "A step of a guide can show a small \"Why\" note with the article of the founding text that supports it. Is the note shown on a new box, or off until the owner turns it on?", "status": "open", "lane": "ui", "detail": "The founding text has gaps that the build found and ruled on, so the notes are shown only where the text supports the step. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Off on a new box. The owner turns it on."}, {"k": "B", "t": "On for every box."}]},
 {"id": "voice-shared-display", "q": "A family TV in the living room shows a vote. A person says \"yes\" to cast it. The TV cannot tell who spoke. May the vote be confirmed by voice there?", "status": "open", "lane": "voice", "detail": "On a person's own device a spoken yes confirms an act. On a shared display the app refuses a vote by voice today, because a voice does not sign a person in. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Only when the box knows the voice (a voice print). Without that the person confirms on a screen."}, {"k": "B", "t": "Yes, by voice alone, for anyone in the room."}, {"k": "C", "t": "Never by voice on a shared display."}]},
 {"id": "assistant-opens-ballot", "q": "A person says to the assistant \"I want to vote\" or \"endorse this candidate\". Does the assistant make its own ballot card, or open the person's own ballot page?", "status": "open", "lane": "voice", "detail": "In a guided flow a ballot can be ranked and cast by voice. In free conversation the assistant makes a card that needs a screen. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The assistant opens the person's own ballot or endorsement page, the same one used by hand, and the page takes the voice."}, {"k": "B", "t": "The assistant keeps its own card."}]},
 {"id": "mesh-leave-during-election", "q": "Your box keeps the records of a community for other boxes. An election in that community is in its voting days. You choose to take your box out of the mesh. Today the box stays linked until that election is certified. Your ruling says an owner may leave at any time. Which holds during an election?", "status": "open", "lane": "mesh", "detail": "What is at stake: ballots already cast in that election. If the box leaves in the middle, the election either waits, moves or is lost. Example: voting runs Monday to Friday and you choose to leave on Wednesday. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Wait for certification. The box leaves on the day the election is certified. [desk rec]"}, {"k": "B", "t": "Leave at once. The election moves to another box that holds the records, with the ballots already cast."}, {"k": "C", "t": "Leave at once. The election is run again from the start on another box."}]},
 {"id": "mesh-handback-unreachable", "q": "Your box keeps the records of a community that another box gave it. You take your box out of the mesh, so the records must go back to that other box. That box is switched off or offline. Today your box stays linked, waits, and takes no new changes for that community. How long does it wait?", "status": "open", "lane": "mesh", "detail": "What is at stake: the owner's right to leave at any time against one safe copy of the community records. Example: the other owner is away for a month with the box unplugged. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Wait until the other box answers, however long. [desk rec]"}, {"k": "B", "t": "Wait a set time (for example 7 days), then leave. The records are saved to a file that the other owner can load later."}, {"k": "C", "t": "Leave at once. The records stay on your box as a read-only copy until the other box takes them."}]},
 {"id": "emergency-renewal-total", "q": "Emergency powers last at most 90 days. Each renewal adds at most 90 days to the end date. A renewal may now be voted on any day. Ten renewals voted in one week move the end about 900 days ahead. Is there a limit on that?", "status": "open", "lane": "law", "detail": "What is at stake: the 90 day rule is meant to make a legislature look at the emergency again every 90 days. Stacked renewals remove that look for years. Each renewal still needs its own vote. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "A renewal counts from the day of its vote, so the end is never more than 90 days ahead. [desk rec]"}, {"k": "B", "t": "One renewal at a time: the next one can be voted only after the present one has started to run."}, {"k": "C", "t": "No limit. The vote on each renewal is the control."}]},
 {"id": "order-override-meaning", "q": "You ruled that a legislature may \"strike or override\" an executive order. Strike is built: the legislature votes and the order ends. What is an override, if it is something else?", "status": "open", "lane": "law", "detail": "What is at stake: whether a legislature can only end an order, or can also change what the order says without the executive. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The same thing as a strike. Nothing more to build. [desk rec]"}, {"k": "B", "t": "The legislature votes a new text for the order. The order stays in force with that text."}, {"k": "C", "t": "The legislature suspends the order for a set time and the executive may issue a corrected one."}]},
 {"id": "order-strike-during-review", "q": "A court is reviewing an executive order. Before the court decides, the legislature strikes the order. Today the court case stays open, and the judges can do nothing more with it because the order has ended. What happens to the court case?", "status": "open", "lane": "courts", "detail": "What is at stake: an open case that nobody can finish, and whether the court still says if the order was lawful. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The case closes by itself. Its record says the legislature struck the order. [desk rec]"}, {"k": "B", "t": "The court finishes the review. Its finding is kept on the record though the order has ended."}, {"k": "C", "t": "A legislature cannot strike an order while a court reviews it."}]},
 {"id": "speaker-early-close", "q": "A vote of the whole legislature is open until tomorrow. Every member but one has voted. Today nobody can end the vote early or move its closing time; the Speaker can only close it after the time has passed. You ruled that the Speaker is a neutral referee who can move a vote forward. May the Speaker end or move an open vote?", "status": "open", "lane": "law", "detail": "What is at stake: a Speaker who closes early could shut out members who have not voted yet. A Speaker who cannot act lets one silent member hold a result for the full time. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The Speaker may close early only when every member has voted or the missing votes cannot change the result. [desk rec]"}, {"k": "B", "t": "The Speaker may move the closing time earlier or later inside the allowed range (1 hour to 7 days)."}, {"k": "C", "t": "No. A vote runs to its closing time."}]},
 {"id": "vote-closing-committee-board", "q": "A vote of the whole legislature closes at a set time: 24 hours unless the legislature chose another time between 1 hour and 7 days. A committee vote and a vote of an organization's board have no closing time. They stay open until someone closes them. Do they get a closing time?", "status": "open", "lane": "law", "detail": "What is at stake: a committee or a board where one silent member keeps a vote open with no end. If 24 hours or the range of 1 hour to 7 days is wrong for the whole legislature, write that in the notes. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "A committee vote closes when its meeting closes. A board vote closes after the hours the organization set, 24 by default. [desk rec]"}, {"k": "B", "t": "Both use the same hours as the whole legislature."}, {"k": "C", "t": "Leave them with no closing time."}]},
 {"id": "committee-no-chair", "q": "A committee vote needs an open meeting, and only the chair or the alternate chair can open one. A committee has lost both. Today it cannot meet, so it cannot vote. Who opens the meeting?", "status": "open", "lane": "law", "detail": "What is at stake: a committee that is stuck until someone outside it acts. Example: the chair resigns and the alternate seat was never filled. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The Speaker opens the meeting, as the neutral referee. [desk rec]"}, {"k": "B", "t": "Any member of the committee opens it."}, {"k": "C", "t": "Nobody. The committee waits until a chair is chosen."}]},
 {"id": "waiting-question-timer", "q": "A member moves a question in a sitting. It waits for the Speaker to put it to the vote. The Speaker never does. Today nothing happens, and when the sitting closes the question can no longer be put. Is there a time limit?", "status": "open", "lane": "law", "detail": "What is at stake: a Speaker can stop any question by not acting. You said most of the procedure of a vote should run by itself once started. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "After a set time the waiting question goes to the vote by itself. [desk rec]"}, {"k": "B", "t": "After a set time any member may put it to the vote."}, {"k": "C", "t": "No limit. The Speaker decides."}]},
 {"id": "bill-readings-block", "q": "A bill has three readings before the vote. Today, when a bill goes to the vote, any reading not yet held is recorded as passed over by itself, unless a member has objected. With no Speaker, the member who brought the bill gives the reading. Is that the rule?", "status": "open", "lane": "law", "detail": "What is at stake: whether a reading is a real step that a person must hold, skip or waive each time, or a step that only stops a bill when a member objects. If the member who brought the bill should not give the reading when there is no Speaker, write that in the notes. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. A reading stops the vote only when a member objects. [desk rec]"}, {"k": "B", "t": "The vote waits until each reading is held, passed over by the Speaker, or waived by a vote. A person acts each time."}]},
 {"id": "replacement-term", "q": "An appointed judge, a governor of a department, or a member of an organization's board leaves before the term ends. Today the replacement gets a new full term (10 years for a judge or a governor). For a legislature you ruled that a replacement serves the rest of the term. Which rule holds for these three?", "status": "open", "lane": "law", "detail": "What is at stake: with new full terms the seats of one body end on different dates over time. With the rest of the term they all end together. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The rest of the term for all three."}, {"k": "B", "t": "A new full term for judges and governors, who are appointed for 10 years. The rest of the term for board members, who are elected together. [desk rec]"}, {"k": "C", "t": "A new full term for all three, as today."}]},
 {"id": "shareholder-board-race", "q": "A person owns shares of a company. The person is not a member of it, does not work for it, and has no recorded home. In the board election the person is counted on the owners' side, but the app refuses the person's ballot and candidacy. May this person vote and stand on the owners' side?", "status": "open", "lane": "law", "detail": "What is at stake: you ruled that a board race needs no residency. A person who holds only shares is still stopped today. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Yes. Owning shares is enough to vote and stand on the owners' side. [desk rec]"}, {"k": "B", "t": "No. The person first joins the organization as a member."}]},
 {"id": "office-training-second-visit", "q": "A new office holder has not done the training. The person opens the tools page of the office and is sent to the training. The person leaves the training and opens the tools page again. Today the page opens; the acts stay locked until the training is done. Is that right?", "status": "open", "lane": "ui", "detail": "What is at stake: a person who is sent to the training on every visit cannot read the page of the office. A person who is sent once may forget the training. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it: sent once per sign-in, the page opens after that, the acts stay locked. [desk rec]"}, {"k": "B", "t": "Send the person to the training on every visit until it is finished."}]},
 {"id": "voice-mark-public", "q": "When a person confirms an act by voice, the record keeps a mark that it was confirmed by voice. Today no page shows the mark. Who may see it?", "status": "open", "lane": "voice", "detail": "What is at stake: the mark can show that a person does not use a screen, which may point to a disability. It also helps when someone doubts how an act was confirmed. A ballot carries no mark in any case. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Nobody on a page. It stays in the audit record only. [desk rec]"}, {"k": "B", "t": "Only the person, in the person's own history."}, {"k": "C", "t": "Everyone. It shows on the public record of the act."}]},
 {"id": "box-settings-constitutional", "q": "Four values decide a constitutional outcome and are set by the owner of a box with no vote: (1) how many residents a place needs before its institutions start; (2) the demo mode that shortens election periods; (3) instant residency with no waiting days; (4) the smallest election board, 3 members. You ruled on the renewal window that a value of this kind belongs in the constitutional settings. Which of the four move there?", "status": "open", "lane": "law", "detail": "What is at stake: a value in the constitutional settings changes only by a vote of the legislature. A box value changes when the owner edits it. The first value already can be set by vote for one place. Found in the list pass after the waves of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "All four move to the constitutional settings."}, {"k": "B", "t": "The two that hold on a live box move: the size at which institutions start, and the smallest election board. Demo shortening and instant residency stay with the box, as they exist for demo and beta boxes. [desk rec]"}, {"k": "C", "t": "None move."}]},
 # List pass L3 after wave N of 2026-12-19: nine questions, and one desk note recorded as resolved.
 {"id": "appeal-period-shortest", "q": "You ruled that the time to appeal a closed case is a setting. A legislature can now set it from 1 day to 3650 days, or to no limit, which is the default. Example: a legislature sets 1 day, and a person who lost a case on Monday can no longer appeal on Wednesday. Is a shortest real period wanted?", "status": "open", "lane": "courts", "detail": "What is at stake: a very short period takes the appeal away in practice. A fixed shortest value limits what a legislature may choose. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The shortest period a legislature may set is 30 days. No limit stays possible and stays the default. [desk rec]"}, {"k": "B", "t": "The shortest period is 7 days."}, {"k": "C", "t": "Keep it. 1 day is allowed."}]},
 {"id": "hung-jury-retrial", "q": "A jury does not agree. The judge ends the trial with no verdict, which is one of the three orders you ruled the judge has. Today the same person can then be charged again for the same act, because no court judged it. Example: a theft trial ends with no verdict in March, and the same charge is filed again in May. May the same act be prosecuted again?", "status": "open", "lane": "courts", "detail": "What is at stake: with a new charge allowed, a person can be tried again and again while juries do not agree. With no new charge, one juror who does not agree ends a prosecution for good. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Yes. No verdict was given, so a new charge is allowed. [desk rec]"}, {"k": "B", "t": "Yes, but only one more time for the same act."}, {"k": "C", "t": "No. A trial that ended with no verdict bars a new charge for the same act."}]},
 {"id": "juror-no-vote", "q": "The orders of the judge for a jury that does not agree work only when two jurors have voted differently. Example: 11 jurors vote guilty and the twelfth never votes. The jury then does not count as in disagreement, no verdict is reached, and the judge has no order to use. Should the orders of the judge cover a juror who does not vote?", "status": "open", "lane": "courts", "detail": "What is at stake: one silent juror can hold a trial open with no end. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Yes. After the time the judge gave, a juror who has not voted makes the jury count as not in agreement, and the judge uses the same three orders. [desk rec]"}, {"k": "B", "t": "The judge replaces the silent juror with a new juror and the jury goes on."}, {"k": "C", "t": "Keep it. Nothing ends the wait."}]},
 {"id": "jeopardy-claim-when", "q": "A person can claim to the court that a case tries the person a second time for the same act. Today the court takes the claim only on a criminal case that it has not yet decided. Example: the verdict was given yesterday; the claim is refused today and the person must appeal instead. Should the claim also be possible after a verdict, or on other kinds of case?", "status": "open", "lane": "courts", "detail": "What is at stake: after a verdict the only way left is an appeal, which has its own time limit and its own court. On a civil case no claim of this kind exists. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The claim is for a criminal case that is not yet decided. After a verdict the person appeals. [desk rec]"}, {"k": "B", "t": "Also after a verdict, until the time to appeal has ended."}, {"k": "C", "t": "Also on other kinds of case where a person can be punished a second time."}]},
 {"id": "barred-appeal-record", "q": "A case is closed and one side appeals. The panel of the appeal then upholds a claim that the appeal would try the person twice, and the appeal ends. Today the first case stays marked \"appealed\", and its record gains the line that the appeal ended and the verdict stands. An appeal that confirms a verdict leaves the same mark. Is that the right record?", "status": "open", "lane": "courts", "detail": "What is at stake: a person who reads the list of cases sees \"appealed\" on a case whose appeal is over. The full story is in the record of the case. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The mark is the same as after any appeal, and the record says that the verdict stands. [desk rec]"}, {"k": "B", "t": "The first case goes back to \"closed\", and the record keeps the line about the appeal."}, {"k": "C", "t": "The first case gets its own mark: \"appeal barred\"."}]},
 {"id": "petition-signer-order", "q": "You ruled that the list of the people who signed a petition is public. The page shows the names 50 at a time. Today the order is the order of the account numbers, which means nothing to a reader: it is not the time of signing and not the alphabet. Which order should the public see?", "status": "open", "lane": "ui", "detail": "What is at stake: the order shows who signed first, or it does not. Example: with the time of signing, the person who started the petition is at the top. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "The time of signing, first signer first. [desk rec]"}, {"k": "B", "t": "The time of signing, newest first."}, {"k": "C", "t": "By name, A to Z."}, {"k": "D", "t": "Keep the order of today."}]},
 {"id": "public-transcript-off", "q": "A public body (a legislature, a committee, a court, a board) keeps a written transcript of its meeting by itself while the room is open. The person who presides can turn it off, and the meeting then has no transcript. Example: the Speaker turns the transcript off before a debate. Is \"may turn it off\" right for a public body?", "status": "open", "lane": "law", "detail": "What is at stake: your answer on testimony named transcription \"as options\". A public body with no transcript still has its votes and acts on the record, but not the spoken words. A private room has no transcript until its owner turns one on; that is not part of this question. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Keep it. The person who presides may turn it off. [desk rec]"}, {"k": "B", "t": "It may be turned off only by a vote of the body."}, {"k": "C", "t": "It cannot be turned off for a public body."}]},
 {"id": "transcript-shared-device", "q": "For a transcript, each device sends the sound of its own microphone, and each line is written under the name that device is signed in with. Example: three members sit in one room and speak into the box of that room. All their lines are written under the name of the room, not under their own names. Accept, or ask who speaks?", "status": "open", "lane": "voice", "detail": "What is at stake: the transcript of a body that meets in one room does not say which member spoke. A member on the member's own phone or computer is named correctly. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Accept it for now. When the box can tell voices apart (the research row on voices), it names the speaker by voice. [desk rec]"}, {"k": "B", "t": "The shared device asks: a member taps the own name before speaking."}, {"k": "C", "t": "Accept it. A line from a shared device carries the name of the room."}]},
 {"id": "transcript-outside-service", "q": "The box turns speech into text and translates by itself. An owner can also connect an outside service for speech to text and one for translation. The sound and the text of a private room never go to an outside service. The sound of a public body may go to an outside service when the owner of the box connected one and the person who presides picks it. Example: the sound of a council meeting is sent to a company that returns the text. Accept?", "status": "open", "lane": "law", "detail": "What is at stake: an outside service is faster and better on a small box. The sound of a public meeting then leaves the box, and the company gets the voices of the members. The meeting is public in any case. Found in the list pass after wave N of 2026-12-19. The app works as described today. No rule was changed.", "options": [{"k": "A", "t": "Accept it. Public meetings may use an outside service. Private rooms never do. [desk rec]"}, {"k": "B", "t": "A public body may use an outside service only after a vote of that body."}, {"k": "C", "t": "No outside service for any meeting. The box does all of it."}]},
 {"id": "assistant-key-names", "q": "Desk note, not a question: which field names the assistant treats as secret when it files a form.", "status": "resolved", "lane": "voice", "detail": "DESK NOTE (technical choice of the desk, 2026-12-19). No answer is needed. The assistant never takes a password, a token, a ballot choice, a ranking or a key. To find a key it reads the name of each field: a field whose name ends in \"key\" is secret and is never filled by the assistant. Five fields have such a name and hold no secret: the name of a setting (two fields), of a setup step, of a training track and of a training module. The assistant treats these five as not secret, so it can file a bill that changes a setting and a training lesson. Every other field whose name ends in \"key\" stays secret. The list is in the code of the assistant form tool (FormFields, PUBLIC_KEYS) and a test holds that a ranking or a key never passes."},
 {"id": "mesh-ballot-copy-hour", "q": "A box copies community records to the other boxes at once. Ballots are the exception: they wait up to one hour and go in a mixed order. If the box is destroyed in that hour, the ballots of that hour are lost. Is one hour right?", "status": "open", "lane": "mesh", "detail": "You ruled that every community action is copied to the mesh at once, so a box that dies loses nothing. A ballot sent the moment it is cast can be matched to the person who voted in that moment: the other box sees one voter record and one ballot arrive together. That breaks ballot secrecy. So the code holds ballots until the hour closes, then sends all ballots of that hour in a random order. Example: 40 people vote between 2:00 and 3:00. At 3:00 the 40 ballots go to the other box, mixed. If the box burns at 2:50, those ballots are lost and those people must vote again. A handover or the end of a link sends the open hour at once.", "options": [{"k": "hour", "t": "Keep one hour. Secrecy comes first; a lost hour of ballots is voted again. [desk rec]"}, {"k": "batch", "t": "Send when a set number of ballots have come in (for example 20) or after one hour, whichever is first. Less is lost on a busy day; a quiet day still waits the hour."}, {"k": "instant", "t": "Send each ballot at once. Nothing is lost, and the other box can match a ballot to a voter by time."}]},
 {"id": "mesh-copy-holder-can-read", "q": "A box that keeps the copy of a community's records for another box can open the private part of that copy, because the copy is locked with its own key. Only its program keeps it closed. Accept this, or lock the copy so the keeper cannot open it?", "status": "open", "lane": "mesh", "detail": "Public records (laws, votes of bodies, results) are copied in plain form. Private records (residency, sealed case parts, the election key, the name and status of each person on the sending box) are copied locked. Today the lock is the key of the box that keeps the copy. That box needs to open the copy if the first box dies and the community must continue there. But its owner, with skill and bad intent, could open it before that. Example: your household box keeps the copy for a neighbour community. Your box cannot show you their private records, but the records are on your disk under your key. The other design splits the key among several boxes, so one keeper alone can never open the copy; the community can continue only when enough keepers agree.", "options": [{"k": "trust", "t": "Accept for now. A box is asked to keep a copy only by request and approval, as with every mesh link."}, {"k": "split", "t": "Split the key among several keeper boxes; a set number of them must agree to open the copy. More work, and a community with one partner box cannot be restored. [desk rec for the live mesh, built before other households join]"}, {"k": "public-only", "t": "Copy only the public records to other boxes. Private records stay on the first box and are lost if it dies."}]},
 {"id": "residency-who-verifies", "q": "You ruled that residency is instant only where it is verified. Today nothing in the program can verify a person, so after the next update every new resident waits the set number of days (30). Who may verify a resident?", "status": "open", "lane": "ui", "detail": "Before this change a box setting made every residency instant. That setting is removed, as you ruled. The program has a place to record that a person is verified and how, but no screen or act writes it. Example: you install a new box, finish first start, and state your home. Without a way to verify, you become a resident of your own place after 30 days, and the first council seat opens only then. The desk builds the first option in the next wave unless you choose another. The number of days stays a setting.", "options": [{"k": "owner", "t": "The owner of a box verifies the people of that box (the household). A resident who is already verified can vouch for a neighbour; the number of vouchers needed is a setting. [desk rec]"}, {"k": "owner-only", "t": "Only the owner of the box verifies. No vouching by other residents."}, {"k": "office", "t": "Only an office of the community verifies (the election board or an office the council names). Until a community has one, everybody waits the set days."}, {"k": "wait", "t": "Nobody verifies yet. Everybody waits the set days until an identity check is built."}]},
 {"id": "chamber-size-few-residents", "q": "The council of a place now starts with the first resident. Its number of seats comes from the population of the map (the real world count), not from the people who are on the box. A place with one resident can show a council of 37 seats. Which number sizes the council while few people are present?", "status": "open", "lane": "map", "detail": "The seat law takes the cube root of the population. The population in the program is the real population of the place from the map data. Example: a town of 50,000 people on the map gives 37 seats. On your box the town has 3 confirmed residents. Today the page shows 37 seats and 3 people. Your ruling of 2026-09-20 says a body cannot hold more seats than there are distinct people to fill them. The seat law is yours, so the desk changed nothing. Work row W-1070.", "options": [{"k": "cap", "t": "Keep the size from the map population as the full size. Open only as many seats as there are confirmed residents; the other seats show as not yet open. The full size returns when the people are there. [desk rec, follows your ruling of 2026-09-20]"}, {"k": "residents", "t": "Size the council from the confirmed residents only (the cube root of the people on the box, never under 5). The map population is not used for seats."}, {"k": "keep", "t": "Keep it as it is: the full size from the map shows, and most seats stay empty."}]},
 {"id": "real-database-tests-flows", "q": "Two rows of wave T have one sentence each that only a test on the real database can prove. Your rule is that the desk runs no such test without your word. May the desk run them on Voyager?", "status": "open", "lane": "flows", "detail": "Rows W-0850 (a guided flow in demo mode leaves with the demo session) and W-0869 (a real run of becoming a resident under the instant rule). Three test files. Each runs inside one transaction that is rolled back at its end, so it keeps nothing. Voyager has the wave T code and the database. Every other sentence of both rows is proven and the code is on all boxes.", "options": [{"k": "yes-these", "t": "Yes, run these three on Voyager. [desk rec]"}, {"k": "yes-always", "t": "Yes, and from now on the desk may run a real-database test on Voyager when it runs in one transaction that is rolled back."}, {"k": "no", "t": "No. The two rows move to wave X."}]},
 {"id": "map-bundle-host", "q": "A new box with no linked box can now download the map data as one published bundle. The bundle must be put on a web address that any new box can reach. Where does it go?", "status": "open", "lane": "install", "detail": "Row W-0779. The code is done and tested: publish, download in pieces, resume after a stop, check every file, accept the map. What is left is one real run: publish the bundle from a box that holds the map data, put it at a web address, and let a fresh box download it. The bundle is large (the map data of the planet). The desk does not choose a host or make an account for you.", "options": [{"k": "defiant", "t": "Serve it from Defiant for now, on the home network only. The public address comes later with the cloud box. [desk rec]"}, {"k": "cloud", "t": "Wait for the cloud box. The row moves to wave X."}, {"k": "other", "t": "Another place. I name it in the note."}]},
 {"id": "membership-nine-functions", "q": "The membership plug-in of your websites has nine functions the node does not have. The row says each one becomes a new row, and the list is frozen. What happens to the nine?", "status": "open", "lane": "install", "detail": "Row W-1045. Built and tested: the table that maps each membership function to the node function that does it, the import of a member list from a CSV file, and a site page shown to the members of one level only. Not built, listed at the end of docs/architecture/MEMBERSHIP_FUNCTIONS_MAP.md: group accounts, a membership card, badges per level, a lock on a level, level cost text, local or variable pricing, membership reports over time, affiliates, and a reason on leaving in the member's own words. The row stays open until you answer.", "options": [{"k": "drop", "t": "Drop the nine. The table says so and the row closes. [desk rec]"}, {"k": "some", "t": "Build some of them inside row W-1045. I name them in the note."}, {"k": "all", "t": "Build all nine inside row W-1045."}]},
 {"id": "site-operations-four-functions", "q": "Your old websites have four small functions the node does not have. The row says each one becomes a new row, and the list is frozen. What happens to the four?", "status": "open", "lane": "install", "detail": "Row W-1053. Built and tested: when a page of a site is published, the node clears the stored copies at the edge service through the owner's connection. The table is in docs/architecture/SITE_PLUGIN_FUNCTIONS_MAP.md section 2. Not built: (a) a smaller copy of a large picture at upload; (b) an account picture of a person; (c) a Discord role given and taken with a membership level; (d) the verification mark of a search service and search figures in the editor. The row stays open until you answer.", "options": [{"k": "drop", "t": "Drop the four. The table says so and the row closes. [desk rec]"}, {"k": "some", "t": "Build some of them inside row W-1053. I name them in the note."}, {"k": "all", "t": "Build all four inside row W-1053."}]},
 {"id": "audience-mail-files-room-messages", "q": "For mail, files and room messages, a person cannot choose who sees them. Each follows a fixed rule. Does that stay?", "status": "open", "lane": "household", "detail": "Row W-0504. Built and tested: every class of data starts closed to everybody except its owner, and no class opens wider than the table you approved (page 8). Today mail stays with its owner. A file belongs to a household or an organization and its members see it. A room message is read by the people in the room. The row says a person sets the audience of every class. The approved table gives mail no audience at all, and a review note of 12-18 said to open mail to circles. The two do not agree, so this is your choice. The row stays open until you answer.", "options": [{"k": "fixed", "t": "Keep the three fixed as they are. The row closes. [desk rec]"}, {"k": "files-rooms", "t": "A person can open files and room messages to a wider ring. Mail stays with its owner."}, {"k": "all", "t": "A person can open all three, mail too."}]},
 {"id": "ballot-batch-of-one", "q": "A ballot batch closes after one hour with only one ballot in it. The other box then holds one sealed ballot and one 'this person voted' record with the same batch mark. Send it anyway?", "status": "open", "lane": "mesh", "detail": "Row W-1092, built to your ruling of 12-20: copies leave at once, the key of a batch goes at 20 ballots or after one hour. In a small election a batch can close at one hour with one ballot. The other box can then tell which sealed ballot belongs to which voter. The ballot itself stays sealed under the election key, so the choice is not readable. But the link between person and sealed ballot exists on that box. The row is closed as built; your answer may change the one-hour rule.", "options": [{"k": "min-two", "t": "At one hour the batch waits until it holds at least 2 ballots, or until the election closes. [desk rec]"}, {"k": "as-built", "t": "Keep it as built: at one hour the batch goes, also with one ballot."}, {"k": "min-five", "t": "At one hour the batch waits until it holds at least 5 ballots, or until the election closes."}]},
 {"id": "zero-panel-seats-serving-members", "q": "A place votes to have no equal-seat panel members any more, while such members are serving. What happens to them?", "status": "open", "lane": "civic", "detail": "Row W-0712 (your ruling C5: a place may hold no panel seats, by the two-door amendment). Built: the amendment is accepted and nobody is removed. The code waits. It does not say when the serving panel members end, or what happens to a panel election that is open.", "options": [{"k": "serve-out", "t": "They serve to the end of their term. No new panel election is called. An open panel election is cancelled. [desk rec]"}, {"k": "end-now", "t": "Their seats end on the day the amendment passes."}, {"k": "next-election", "t": "Their seats end at the next general election of the chamber."}]},
 {"id": "go-live-by-voice-confirm", "q": "You say 'go live' in your room. Does the assistant ask 'Go live to YouTube and Facebook, yes or no?' before it starts?", "status": "open", "lane": "media", "detail": "Built for your first test: 'go live' starts the broadcast at once to every stream account you saved. One misheard phrase would start a public broadcast. The button on the page already lets you tick accounts first.", "options": [{"k": "confirm", "t": "Ask one yes or no question that names the accounts. [desk rec]"}, {"k": "at-once", "t": "Start at once, as built."}, {"k": "box-only", "t": "By voice, go live only to this box. Outside accounts need the button."}]},
 {"id": "merge-start-pages", "q": "Three pairs of pages do nearly the same job. Merge them?", "status": "open", "lane": "household", "detail": "Row W-0579 (merge pages that do one job). Left open by the builder because each pair needs your word. (1) /launchpad shows the same welcome as the front page for a visitor. (2) /node/sharing (the links of this box to other boxes) and /settings/sharing (what one person shares). (3) /civic and /display/home against the workspace start page; a test from W-0593 says these two have their own job.", "options": [{"k": "desk", "t": "/launchpad goes to the front page. The two sharing pages stay two pages, each with a link to the other. /civic and /display/home stay. The row closes. [desk rec]"}, {"k": "merge-all", "t": "Merge all three pairs."}, {"k": "keep-all", "t": "Keep all pages as they are. The row closes."}]},
 {"id": "court-map-votes", "q": "How many votes does a legislature need to adopt the map of a court's areas?", "status": "open", "lane": "civic", "detail": "Row W-0711 (courts for one subject, built in wave X). A legislature can now adopt a map that says which places belong to which area of a court. Your ruling names no number of votes. Built now: the ordinary majority of all serving members, in each chamber. To create the court itself needs two thirds.", "options": [{"k": "majority", "t": "The ordinary majority of all serving members in each chamber, as built. [desk rec]"}, {"k": "two-thirds", "t": "Two thirds of all serving members in each chamber, the same as to create the court."}]},
 {"id": "court-map-effect", "q": "What does the map of a court's areas do?", "status": "open", "lane": "civic", "detail": "Row W-0711. Built now: the map is a public record. It shows which places belong to which area of the court. It does not send a case to a judge or to a court house.", "options": [{"k": "record", "t": "A public record only, as built. [desk rec]"}, {"k": "routes", "t": "The map also decides where a new case goes: the case is sent to the area of the place it comes from."}, {"k": "later", "t": "A public record now. Decide the rest when real courts use it."}]},
 {"id": "coalition-civic-data", "q": "The Coalition site looks up a zip code and shows the real officeholders. What does Statecraft take from that?", "status": "open", "lane": "map", "detail": "Row W-1052. The comparison is written (docs/architecture/CIVIC_DATA_COMPARISON.md). No map data was changed. Zip code areas as shapes would change the map data, and that is yours alone to decide.", "options": [{"k": "A", "t": "Leave the zip code lookup and the real officeholders out. Link to the place pages. [desk rec]"}, {"k": "B", "t": "Add a list with one middle point for each zip code. The map does not change."}, {"k": "C", "t": "Add the zip code areas as shapes. This changes the map data."}, {"k": "D", "t": "B or C, and also show the officeholders of real governments, with the source named."}]},
 {"id": "wake-word-model-file", "q": "The trained sound file for the wake word 'computer': does it go into the public code, or does each box train its own?", "status": "open", "lane": "voice", "detail": "Row W-0743. The training tool works on Vinculum and the word is a setting. The code is public on GitHub. Some of the public sound sets used in training allow personal use only, so a file trained from them may not be free to publish.", "options": [{"k": "per-box", "t": "Each box trains its own file. Nothing trained goes into the public code. A new box uses the built-in word until its training is done. [desk rec]"}, {"k": "repo", "t": "Keep the file in the public code so every box has the word at once."}, {"k": "repo-clean", "t": "Publish a file only when it is trained from sound sets that allow it. Until then each box trains its own."}]},
 {"id": "call-starts-with-microphone", "q": "A person presses Start a call or Answer in a conversation. Is the microphone on at once?", "status": "open", "lane": "phone", "detail": "Row W-0548. Built now: the microphone goes on at once, as on a telephone. Before, each person joined muted. Rooms that a person opens from the room page are not changed.", "options": [{"k": "on", "t": "On at once for a call, as built. [desk rec]"}, {"k": "muted", "t": "Each person joins muted and turns the microphone on."}]},
 {"id": "desk-tool-on-locked-screen", "q": "May the desk steer a box screen that was installed with the browser lock?", "status": "open", "lane": "devices", "detail": "The desk tool that presses keys and reads pages on a box screen needs the developer tools of the browser. The default install turns those off. Discovery is such a screen, so the desk cannot open the first-start pages on it now.", "options": [{"k": "a", "t": "The install turns that one lock rule off only while the desk tool's port is set on the box, and on again when the port is removed. In that time a person with a keyboard at that screen can open the developer tools. [desk rec]"}, {"k": "b", "t": "The lock stays whole. The desk steers only screens installed without the lock."}]},
 {"id": "owner-with-no-password-confirms", "q": "An owner chose a sign-in with no password at the first start. Update, Roll back and Security ask for a password. How does that owner confirm?", "status": "open", "lane": "node", "detail": "Row W-0650 (update and roll back a node from a page, closed in wave Y). Built now: the page shows a command to run on the box, in a terminal. A person who is not technical cannot do that.", "options": [{"k": "passkey", "t": "The owner confirms with the passkey or the device that is signed in. No password is needed. [desk rec]"}, {"k": "set-password", "t": "The owner sets a first password in the app, then confirms with it."}, {"k": "both", "t": "Both: confirm with the passkey, and the app also offers to set a password."}, {"k": "as-built", "t": "Keep the command on the box, as built."}]},
 {"id": "ballot-receipt-on-card", "q": "May the assistant card show the secret number that proves how a person voted?", "status": "open", "lane": "civic", "detail": "Row W-0758. The ballot page no longer shows this number. The assistant card still does. A person who can show the number can prove a vote to a buyer.", "options": [{"k": "A", "t": "No. The card shows the fingerprint only, as the ballot page does. [desk rec]"}, {"k": "B", "t": "Yes, as built. The person keeps the check and can show the proof to another person."}, {"k": "C", "t": "Hidden. Shown one time when the person asks."}]},
 {"id": "ballot-preview-minimum", "q": "How many ballots must exist before a daily count preview shows?", "status": "open", "lane": "civic", "detail": "Row W-0759. Built now: a preview shows from one ballot. With one voter, or one new voter in a day, the preview reveals that voter's first choice. The same number is used for the new ballots since the last preview.", "options": [{"k": "A", "t": "20, the same number as the batch rule of 2026-12-20. [desk rec]"}, {"k": "B", "t": "10."}, {"k": "C", "t": "5."}, {"k": "D", "t": "No preview while voting is open."}]},
 {"id": "ballot-key-holder", "q": "Who holds the key that opens the ballots?", "status": "open", "lane": "civic", "detail": "Row W-0762. Built now: every worker of the box holds the key. The three answers need three different builds, so no build starts before the answer.", "options": [{"k": "A", "t": "The box alone. A ballot is sealed to a public key of the election. Only the count opens it. The daily preview stays. [desk rec]"}, {"k": "B", "t": "Named trustees each hold a part. Ballots open only at the close when enough trustees act. The daily preview ends."}, {"k": "C", "t": "As built. Every worker holds the key."}]},
 {"id": "console-casts-ballot", "q": "May the command line of a box cast a ballot in a person's name?", "status": "open", "lane": "civic", "detail": "Row W-0764. Built now: it can, with no mark. Your rule of 2026-12-19 says a ballot takes no mark.", "options": [{"k": "A", "t": "No. The command refuses the ranked ballot and the referendum ballot. Every other form stays. [desk rec]"}, {"k": "B", "t": "Yes, and the record says the command line made it. This puts a mark on a ballot record."}, {"k": "C", "t": "Yes, as built, with no mark."}]},
 {"id": "open-ballot-linked", "q": "The open (approval) ballot is a record with the person and the candidate. Does it stay that way?", "status": "open", "lane": "civic", "detail": "Row W-0765. The person can take the approval back, so the record must name the person. Other people cannot read it.", "options": [{"k": "A", "t": "Keep as built. The row closes."}, {"k": "B", "t": "Wait for the reviewer of the ballot scheme to propose a way with no link."}]},
 {"id": "ballot-scheme-reviewer", "q": "Rows W-0757 and W-0760 end with the agreement of a named reviewer of the ballot scheme. Does the desk build its part before a reviewer is named?", "status": "open", "lane": "civic", "detail": "Desk part of W-0757: a waiting pool and a mixer, so the order of casting does not link a voter to a ballot. Desk part of W-0760: the grouped rankings are published and anyone can recount. The reviewer is a person you name. The desk cannot be the reviewer.", "options": [{"k": "build", "t": "Build both desk parts now. The rows stay open until you name the reviewer. [desk rec]"}, {"k": "hold", "t": "Hold both until you name the reviewer."}]},
 {"id": "post-platforms-to-prove", "q": "Row W-0643 (post and upload to every platform the Coalition uses): which platforms must it prove?", "status": "open", "lane": "ui", "detail": "You do not want developer registrations now. Twelve senders are built with tests against faked services.", "options": [{"k": "A", "t": "Hold the row until you want the registrations."}, {"k": "B", "t": "Prove only the platforms that work with a pasted key and no developer app: Discord webhook, Telegram bot, Mastodon. Close the row on those. [desk rec]"}, {"k": "C", "t": "Keep the full list. You register an app at each platform."}]},
 {"id": "own-phone-exchange", "q": "Does a box run its own phone exchange?", "status": "open", "lane": "phone", "detail": "Row W-0502, held. Your ruling of 2026-12-13 says Twilio rings a person's own numbers.", "options": [{"k": "A", "t": "Reopen. The desk builds the exchange and proves calls between two software phones at home. The number waits for Twilio."}, {"k": "B", "t": "Keep it held until Twilio works."}, {"k": "C", "t": "Close it. Twilio rings a person's own numbers, as ruled. [desk rec]"}]},
 {"id": "copied-places-pass", "q": "When may the pass over map places that are copies of the place above or below run?", "status": "open", "lane": "map", "detail": "Row W-0970, deferred by your order of 2026-12-19. Map data is yours alone.", "options": [{"k": "A", "t": "Not now. The row stays deferred."}, {"k": "B", "t": "Count only. The desk runs the existing scan on the laptop and reports the number and a sample. No place changes. [desk rec]"}, {"k": "C", "t": "The desk builds the pass and proves it on a scratch copy. You start it on real data."}]},
 {"id": "one-country-reload", "q": "May the desk build a command that removes and loads again the map data of one country?", "status": "open", "lane": "map", "detail": "Row W-0713. You said not for now on 2026-12-17. Map data is yours alone.", "options": [{"k": "A", "t": "Yes. Build it and run it on a throwaway test database only."}, {"k": "B", "t": "Not now. Keep the row for later. [desk rec]"}, {"k": "C", "t": "No. Close the row. A full reset is the only way."}]},
 {"id": "old-voyager-flows", "q": "Row W-0677 (the old Voyager flows as routines): what happens with the old flows?", "status": "open", "lane": "devices", "detail": "The package that the row names is no longer in the list. The node has its own routines and a pipelines page.", "options": [{"k": "a", "t": "Drop the old flows. The row closes on the built-in routines and the pipelines page. [desk rec]"}, {"k": "b", "t": "You put the exported flow files in a folder on Voyager and name the folder."}, {"k": "c", "t": "You plug in the archive drive and allow the desk to read the flows."}]},
 {"id": "first-agent-of-carried-org", "q": "A box carries an organization that has no agent yet. Who becomes its first agent?", "status": "open", "lane": "node", "detail": "Row W-1037. The Coalition and the Foundation are preloaded on each box.", "options": [{"k": "A", "t": "The owner of the box takes it with one recorded act."}, {"k": "B", "t": "You register your own two organizations. The carried ones stay with no agent."}, {"k": "C", "t": "The first member asks and the box owner approves. [desk rec]"}]},
 {"id": "film-catalogue-clause", "q": "Row W-0727 names film details from an online catalogue under the owner's key. You refused that key on 2026-12-17. Does the film part stay?", "status": "open", "lane": "ui", "detail": "The music part needs no key and the desk can prove it on a box. The film part has a test against a faked catalogue only.", "options": [{"k": "A", "t": "Drop the film part. The row closes on the music proof and the faked film test. [desk rec]"}, {"k": "B", "t": "Keep the row open until you give a film catalogue key."}]},
 {"id": "guide-new-person", "q": "Row W-0616 (a plain guide for a new node owner) asks for a person who has not seen the project. Does a walk by the desk close it?", "status": "open", "lane": "node", "detail": "The desk can follow the guide step by step on a clean virtual machine and repair each step that fails.", "options": [{"k": "A", "t": "The desk walk on a clean virtual machine closes the row. A real new person comes with the pilots. [desk rec]"}, {"k": "B", "t": "The row waits for one new person with a fresh computer."}]},
 {"id": "bundle-public-place", "q": "Where is the community data bundle (17.9 GB) published for a new box with no linked box?", "status": "open", "lane": "node", "detail": "Row W-0779. Download, resume and acceptance are proven from a box at home. A new box of another person needs a public address.", "options": [{"k": "A", "t": "One of your own boxes serves it at your domain, when public access is set. [desk rec]"}, {"k": "B", "t": "A public file host that you name."}, {"k": "C", "t": "Parts attached to the GitHub release."}]},
 {"id": "phone-window-counts", "q": "Does a phone-size browser window with its own sign-in count as the phone?", "status": "open", "lane": "phone", "detail": "Rows W-0623 (timers), W-0628 (workout mode) and W-0548 (calls and messages) name a phone. The desk has no phone.", "options": [{"k": "A", "t": "Yes for timers and workout mode. Calls and notifications need your real phone. [desk rec]"}, {"k": "B", "t": "A real phone for all three."}, {"k": "C", "t": "The window counts for all three."}]},
 {"id": "first-release-publish", "q": "May the desk publish the first public release on GitHub when its checks pass?", "status": "open", "lane": "node", "detail": "Rows W-0816 and W-0793. A release makes the install on a small PC take minutes in place of a build of 20 to 60 minutes. Publishing is a public act.", "options": [{"k": "A", "t": "Yes. The desk publishes it as v0.1.0 when the checks pass."}, {"k": "B", "t": "Yes, with a name I give in the notes."}, {"k": "C", "t": "Not yet. [desk rec]"}]},
 {"id": "appeal-design-draft", "q": "May the desk write the draft design of the appeal system (circuits and subject courts) now?", "status": "open", "lane": "civic", "detail": "Row W-0968, deferred by your order of 2026-12-19. A draft changes no code and no rule.", "options": [{"k": "A", "t": "Yes, write the draft with options."}, {"k": "B", "t": "Keep it deferred. [desk rec]"}]},
 {"id": "simulation-on-test-node", "q": "May the desk start one small simulation on a throwaway test node?", "status": "open", "lane": "node", "detail": "Row W-0575 must show that simulation jobs start again when a simulation runs. A simulation start is your trigger by the standing rule.", "options": [{"k": "A", "t": "Yes, one small simulation on a throwaway test node, never on Defiant or a real box. [desk rec]"}, {"k": "B", "t": "No. I start it."}]},
]
# Operator answers (2026-07-29) — flip the 9 open to RESOLVED with the ruling folded in.
_ANS = {
 'voyager-os-install':('B','Moot. Voyager already runs Debian; the desk did the install.','"Who starts Debian install on Voyager? I mean, that\'s moot." (2026-12-18)'),
 'demo-home-after-defiant':('C','The public demo is backed up twice (one copy in the cloud, one on an offline drive), so its end does not matter. Defiant is wiped when Voyager, Discovery and Vinculum let him invite friends to live rooms by voice command, see each other and share screens, as his real household node. Defiant then becomes a node like any other. That point is the first live mesh; the templates are snapshotted first. He sends new invitation links then.','"Once Defiant is wiped, it\'ll become a node like any other, and I will be keen to wipe it once we get Voyager, Discovery, and Vinculum to a point where I can invite my friends to live rooms from voice command and us be able to see each other and me be able to share screens ... as my actual household node." (2026-12-18)'),
 'sf-founding-window':('A','Desk reading of his answer: a home box does its personal setup, then reaches for the standard mesh that ships with the software. It may also not connect (a school sandbox). If it reaches for a community and none exists, the owner can found one then. The default community domains he supplies are preferred; a person may start a mesh of their own with their own domains. So founding stays possible at the community part of setup.','"when they\'re setting up their home box, they would connect to the mesh. They would seek out the standard mesh that we have included. It may be that they don\'t want to connect ... if they do reach out to a community and there is no community, then they can found one ... It would be preferable if they use the default community domains ... They could choose to start a community mesh of their own with their own domains." (2026-12-18)'),
 'sf-small-box-install':('C','A small computer runs what fits. The community tools should work on it. Heavy parts (the voice loop, video calls, hosting much media) may not. The person can pick some roles and not all. Which roles and services fit which hardware is found by tests on real hardware: two desktop boxes, two kinds of Raspberry Pi, more computers later, one from the Windows XP era.','"the community tools should be operable, but I understand how like the voice loops, the ability to do video calls, the ability to host a lot of media ... wouldn\'t work. So it kind of would be like they can pick some roles, but not all ... we would have to experiment with a lot of different hardware, and that\'s what we\'re doing." (2026-12-18)'),
 'sf-fleet-update-source':('A','Desk reading: no change now; his boxes keep taking the newest work. Version rules for the community mesh are a later decision that belongs to the people who hold office through the community tools (for example a developer council appointed by community node operators). His direction for that decision: community nodes agree on and sign the code version, each record knows the version that made it, a set number of versions is supported, a node that falls too far behind cannot stay on the mesh, and a person may change their own assistant freely through some mod system while changes that would harm the mesh are not permitted.','"the powers of the community tools sit with the people who take office using the community tools ... there would need to be a consensus on versioning ... a sort of upgrade ladder system ... I can definitely see a decision needing to be made about like who controls the versions ... people can extend and modify their own personal assistants all they want, but there would need to be some sort of mod system if we were to maintain some sort of community mesh compatibility." (2026-12-18)'),
 'home-services-host':('D','None of the four boxes hosts them. Statecraft takes in the parts it needs: from Home Assistant the control of smart devices, from Zabbix network monitoring (SNMP, an agent on a firewall, a network map, device watch, system logs). A connection to a Home Assistant somewhere else may stay for compatibility. Test copies of Home Assistant, Zabbix and UniFi may go on his laptop. Not Vinculum. UniFi may be replaced by another product; not decided.','"if we can plan to incorporate those bits, then we don\'t need Home Assistant ... We don\'t need Zabbix if we can bring all of those kinds of diagramming and features in ... maybe we can put a Home Assistant Zabbix and Unify image on my laptop ... I don\'t think Vinculum is the right choice ... Unify, I might find an alternative option." (2026-12-18)'),
 'voyager-public-name':('A','statecraft.jdsileo.com. Wanted later: one name answered by more than one box, so that Defiant takes over when Voyager is down and the reverse, and the phone app sees no difference. The same for community names: a person who opens a community name reaches the nearest or best community node.','"let\'s do statecraft.jdcilio.com. But spelled SILEO." and "if Voyager went down, Defiant could take over, and if Defiant went down, Voyager could take over, but I could still have the app on my phone and not know the difference." (2026-12-18)'),
 'helper-box-sign-in':('B',"The owner decides how far the box is open, in steps: the owner only, then the family, then the community. An account on the box is for that person's own use. It gives no access to the owner's data, and it does not always mean access on the home network.",'"Once the owner of the box is linked, then the owner of the box is linked. And then if they\'ve opened it up to their family members, they\'ve opened it up to their family members. And if they\'ve opened it up to the community, they\'ve opened it up to the community. It doesn\'t necessarily give them access to that person\'s data." (2026-12-18)'),
 'helper-box-media-away':('A','The media is sent from the box where it is physically kept. Boxes reach each other through a tunnel or VPN of the mesh, or directly when the home has an open port and a dynamic name. When a client cannot reach that box, the stream is passed through a box that can.','"wherever the media is hosted is where that\'s going to happen ... it doesn\'t matter where the box is, the media is going to be piped to that person. Now, if that individual client can\'t reach that box directly, then ... that data stream needs to get routed to a box that does have access." (2026-12-18)'),
 'crawler-rules':('C','Leave it as it is for now.','"I don\'t think I mind as much. I\'m going to leave it as it is for now." (2026-12-18)'),
 'design-round-direction':('A','Frame first: one menu, the four spaces, three screen sizes, then the first-start welcome, one choice per full screen with an optional voice. The operator reviews clickable designs before the build. His first-start storyboard of 2026-12-18 is the source for the flow (docs/design/FIRST_START_FLOW.md).','"Yes, I can do design on here. Read every screen in the code. Perfect. One frame, menu bar. Yeah, you\'re getting it. Start first, welcome. Yeah, you\'re getting the idea." (2026-12-18)'),
 'closed-account-household-agent':('A','A succession mechanism exists. When the contact account closes and the person\'s own hand-over is refused, the node passes the registration to the next head and the record shows the system did it. The operator can name a head for a household that has none (household:appoint-head). Built 2026-12-12.','"if a household contact that is the account closes, then there should be some mechanism by which that can pass. So some succession plan would be in order." (2026-12-12)'),
 'community-kit-off-menu':('B','Hosting a community on a node is the optional part. Seeing communities that other nodes host is built into every node. The Community kit owns no page path. Built 2026-12-12.','"the community node definitionally acting as a community node host is the optional part, but being able to see the community stuff that\'s being hosted on other nodes, that\'s just baked right in." (2026-12-12)'),
 'node-registration-default':('B','Anybody can create their own node. A node asks to join a community mesh, and the operators of those community nodes authorize it. The same request-and-authorize step applies when a node joins a household, an organization or one person\'s own mesh. (Desk reading: account creation on a person\'s own node is open to that node\'s owner; joining is by request and approval.)','"Anybody can create their own node. They have to request to join the community mesh for common communities, and then the node operators of those communities would authorize the access. Same thing with households." (2026-12-12)'),
 'second-factor-scope':('C','No second factor is required at this stage. The requirement is considered again later in development. The built second factor stays optional.','"Is the second factor required? No, not yet. Not in this stage. We\'ll consider adding that requirement later, well into development." (2026-12-12)'),
 'org-credential-granting':('A','Granting is a permission inside the organization. It is delegated through the organization permission structure as a role or task.','"we\'re going to need that role then, I guess. You\'d have to have that as a permission of someone in the organization, like the organizational permission structures that would need to be delegated out." (2026-12-12)'),
 'node-mail-server':('A','No choice of product now. Requirement: mail servers on different nodes sync with each other, for failover and load balancing of mailbox routing across a mesh. The desk picks a server that meets this when mail is built.','"I don\'t care about the mail server right now. Something that can preferably sync with other nodes of mail servers, so that there could be like failover and load balancing for mailbox routing across multiple nodes in a mesh." (2026-12-12)'),
 'dns-name-shape':('A','Answered by the mesh diagram (docs/architecture/NODE_MESH_AND_DATA_SHARING.drawio, pages 5 and 6): the community tree is the DNS tree, each community box serves its own zone, delegation goes from parent to child, and a client reads the address from the right.','"The DNS name shape, that is already in the mesh node network diagrams on the draw.io file. You should be able to answer that question." (2026-12-12)'),
 'dns-foreign-domain-keys':('A','A domain and its certificate are managed as an owned credential, the same as any other: an owner, grants, renewal, a use record. An interface manages domains and certificate renewal in the same asset structure. No private key leaves the holder.','"the cert credential needs to be managed just like any other credential for renewing the certificates when managing domains. So I imagine the same sort of asset management structure for the DNS." (2026-12-12)'),
 'dns-home-node-reach':('B','Every node can be a community node. A family box and a community box can be the same box. A box that can be reached relays for boxes that cannot. A home may run its own internal DNS, as an organization or a community may.','"a family node and a community node can be the same box ... every node can be a community node ... a home can have an internal DNS just as much as an organization can, just as much as a community can." (2026-12-12)'),
 'display-pin-scope':('A','Not necessary at this time. No second factor on a PIN take-over.','"Again, not necessary at this time." (2026-12-12)'),
 'household-decision-rule':('B','There is no default rule. Each household chooses, setting by setting, whether one person or two people are needed. How simple or how detailed is the household\'s choice. Child accounts can be added.','"Some settings can require two people ... they can sort of choose that level of administrative distribution. It\'s kind of up to them how basic or advanced they want to be with their granular permissions." (2026-12-12)'),
 'household-as-organization':('A','A household is an informal organization. When it becomes a full organization it has whatever relationships are defined. Left there for now.','"a household is an informal organization, but when it becomes a full organization, it\'s just whatever the defined relationships are that are there. We\'ll leave it there for now." (2026-12-12)'),
 'household-visibility':('A','A household is private by default: no public record entry, no registry row, members-only page. It may choose to register with its community. Registration is what makes an informal organization a formal one, with a public record in that jurisdiction.','"a household can be private, but they can also become like a full-fledged legal organization through registration if they so desire. So that\'s kind of the difference between like an informal organization and a formal one, is the choice to be registered with their community, that public record of being associated with ... whatever jurisdiction or community they\'re operating in." (2026-12-12)'),
 'credential-key-custody':('A','The node holds the keys, one per owner, wrapped by the node key. Background use works. Built 2026-12-12 (CredentialVault).','"Correct." (2026-12-12, to the report that the build follows node-held keys as n8n does)'),
 'serving-boot-prewarm':('A','On the serving profile cap the boot prewarm at zoom 6 and skip it while any run is active; keep the 6 + GiB rule on the other profiles.',''),
 'serving-scheduler-cap':('A','Raise the scheduler floor and its aux share; the reconciliation still fits the host.','"Raise to something the box can handle per resize rules. not a hard number."'),
 'sim-roster-vs-real-population':('C','Ceiling at the real population, and zero is zero. A place never holds more simulated people than it has real residents. A place with zero population mints nobody and closes done with no election. A place with fewer residents than its election needs cannot be contested: it closes as a counted, visible result, not an error. Option C as the desk wrote it contradicted itself for places with 1 or more residents; the operator settled it the same day: ceiling at real population. Built 2026-09-19 (W-0458).','"C - B, plus zero is zero." Clarification, same day, to the desk question on places with fewer residents than the election needs: "Ceiling at real population".'),
 'horizon-idle-throttle':('C','Floor fix now: the Horizon floor derives from the supervisor tree and survives the scaler. The idle throttle and the wider prewarm follow after Krakow with a live check.','"thats fine. However keep this in the back of your head because if we run into issues scaling the Demo at any step then this may come into play anyway. Example: geodata ingestion us es a different stack then the rest."'),
 'beta-instance-class':('A','Add an operator console act that flips a founded box to scale_demo with an audit entry; the beta flips before Krakow.',''),
 'video-publication-form':('A','Keep the tool with the audit entry; an operator tool for now, temporary during development.',"'it's an operator thing. this is temporary during development.'"),
 'video-library-size':('A','All 61 films (54.8 GB). The picker and resume make a full pull safe; a partial pull can follow later without rework.','"if the question is, are you sure you want to include all videos, the answer is yes"'),
 'languages-to-enable':('A','Enable all 75 now; the switcher states machine draft and the queue settles them over time.','"activate all languages in the app. since they are part of code they will be turned on by default."'),
 'boardroom-page-access':('B','Render the room page read-only for any signed-in resident (call transcript or a no-access notice inside the page), join and floor actions still gated; then sweep it. Public bodies read for everyone; private organizations stay private.','"Private organizations NO, Public organizations YES. Electon Boards are public by nature"'),
 'step5-readiness-guard':('A','Block completion by default while any verify scope is in review; force=true records the outstanding list into setup_completion_notes; a done run with zero verify items is verification pending until the bounded verify phase runs; no new table or column.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'sim-resume-cursor':('A','Keyset walk returning scanned and inserted together; durable enum_cursor jsonb on sim_runs (additive migration); a resume reads adm_max and limit from the stored run options; the chunk size is derived from the host through HostCapacity (env-overridable) and the two sibling constants are retrofitted in the same build.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'progress-polling-bounds':('A','World totals from a pump-tick rollup, O(1) counters replace the email LIKE scan, every poll aggregate behind the scheduler-warmed snapshot with no inline cold scan; the co-determination backstop reads the demo/dev clock; the ordering-key derive chunks only its geometry scan by keyset under a resumable phase marker.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'join-rerun-identity':('A','Scripts self-detect a rerun; federation:init never rotates on --join; an explicit --clone-rekey / -CloneRekey flag is the only rotate; a departed membership or exhausted key fails loud with the instruction to mint a fresh key on the host.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'bootstrap-project-and-failures':('A','bootstrap.sh uses the project deploy.sh pinned into .env everywhere; federation:init and transport:register fatal; directory:publish informational only for the genuine no-authority state; a final fatal mesh:gates; the Windows pair fixed in the same build.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'join-async-dispatch':('A','cluster:join defaults to async with --sync opt-in and resumes an existing membership without re-admitting; deploy.sh dispatches after app, horizon, scheduler restart and nginx up.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'import-finalization-bounds':('A','The authority stamp rides each drained page; the tarball path is legacy with a chunked keyset stamp; completion = page ledger plus one index-assisted exists() probe; denominator from pg_class.reltuples; geodata counts behind the existing 8-second cache.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'interjurisdictional-doors-s2':('A','Constituent consent reuses the generic constituent_consent chamber-vote arm with union_processes and disintermediation_processes branches; the border settlement opens from the Between Governments page; restoration gains declare, confirm, tier and complete doors; each history is a bounded 25-row cursor page with its own scoped token. OPERATOR NOTE folded in: this world is built pre-unioned (Earth is the root jurisdiction), so union formation is a door for future worlds and sub-unions, not a demo path; build it lawful, do not stage it for the demo.','"TECHNICALLY THIS WORLD IS BUILD PREUNIONED SINCE EARTH JURISDICTION IS A THING. Otherwise I have no formal opinion and defer to the desk." (2026-09-13)'),
 'lesson-publication-shape':('A','Structural publish: the handler writes the module row (title, surface, status, revision_number, published_by, published_at via one additive migration) through EducationCatalogService; prose stays in the K-2 source and generator; an R-23 editor page lists modules and files F-EDU-002; under a demo session the write is captured and reversed at session end like any other demo write.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'lesson-video-association':('A','The association is authored in the K-2 source and emitted by the generator (no DB, no form); the player renders on the lesson page and the Learn flyout deep-links the assigned video. OPERATOR NOTE folded in: for the demo he records ONE video and reuses it across the slots, with the promise of future videos for the other slots; so the K-2 source carries a default demo video every surface falls back to, per-surface overrides replace it as videos arrive, and the copy says so honestly.','"I have no formal opinion and defer to the desk. For the Demo itself I will record one video to reuse with the promis of future videos for other slots." (2026-09-13)'),
 'achievement-wiring-scope':('A','Personal ACH-* keys only this pass: subject awards at their action sites and an idempotent sweep command for state awards from the fact tables plus write-site calls where the seat is minted; demo awards are captured and voided like any other demo write; the jurisdiction/system milestone plane is a tracked follow-up.','"I have no formal opinion and defer to the desk." (2026-09-13)'),
 'org-membership-agent-rules':('A','Keep the built engine behaviour: any registered user may be named agent; declined is terminal for that row and a fresh application is allowed; the agent transfer is unilateral (no consent step).','A, no note (2026-09-13)'),
 'cgc-governor-removal-shape':('A','One owner-neutral service path: requestRemoval / resolveRemovalVote resolve the consenting body from the board owner; F-EXE-003 reused with dual-owner handler routing like F-EXE-001; the overseeing executive initiates, the creating legislature consents by ordinary majority; the board composition refresh runs on adoption.','A, no note (2026-09-13)'),
 'org-staff-delegation-model':('A','New form F-ORG-011 Staff Delegation: grant and revoke are audited acts (the exact form-count pin rises deliberately); coarse task buckets profile, membership, contracts, documents, hiring, shares; grants persist across an agent reassignment and the new agent sees and can revoke them; reassign_agent and grant/revoke are never delegable.','A, no note (2026-09-13)'),
 'challenge-tracker-controls':('A','POST routes and controls for all four existing handlers on the tracker (finding F-JDG-004, recommendation F-JDG-005, override F-LEG-035, direct remedy F-JDG-006), each enabled only in its lawful state, the remedy button only once both windows closed; a Propose amendment bill link prefills targets_challenge_id; EMERGENCY_PROTECTED_FORMS unchanged.','A, no note (2026-09-13)'),
 'appeals-workflow-rules':('B','Criminal verdicts ARE appealable on error, but the appeal may only VACATE or ACQUIT, never order a new trial (double jeopardy stands: no re-prosecution, the lock never lifts). Otherwise as A: the appeal is a new case row linked by appeal_of_case_id, heard by the parent judiciary (same court en banc when there is none), outcome recorded as the appeal case opinion (affirm / reverse / remand for civil; affirm / vacate for criminal), filed by a party to the original case.','B, no note (2026-09-13)'),
 'case-lifecycle-controls-shape':('A','Hearing, deliberation, dismissal and motion/evidence rulings become F-JDG-011..014 forms (engine, catalog, training gate, surfaces, Learn copy; the exact form-count pin rises deliberately); the verdict stays a CaseService transition behind a judge-only route; the verdict actor must sit on the case panel; a panel verdict records for+against equal to the panel size and the outcome must be carried by the majority; a jury verdict records unanimity; the case row is locked for the write.','A, no note (2026-09-13)'),
 'individual-endorsement-rules':('none of A/B/C: his note is the ruling','NO TIME WINDOW AT ALL. Endorsements can be made, withdrawn, remade and re-withdrawn at ANY time, by individuals AND by organizations. Build consequence: the individual path (F-IND-025/026) carries no election-phase gate; the organization path gains a withdrawal and re-endorsement act with the same freedom; the only gates left are Art. I footprint (a resident of the election jurisdiction), a STANDING candidacy (registered, validated, in pool or finalist: a state gate, never a time gate; the same list the organization grant already used), and not endorsing yourself; private by default for individuals stands (schema default), org endorsements stay public; organizations withdraw and re-endorse through F-ORG-002 actions (no new form).','"Endorsements can be made and withdrawn and remade and rewithdrawn at ANY time by both indiviudals and organizations." (2026-09-13)'),
 'jurisdiction-nav-flush-tools':('A (selected by accident; NO ACTION)','Operator instruction: take no action on this question. Recorded so it is never re-asked; the tool pages keep their own sidebars as they are today.','"I dont know what this question is about. Given the date, Im not sure I care. It may be moot. Take no action on this question. I cant unselect my answer." (2026-09-13)'),
 'conference-navigation-iteration':('A','Implement the approved navigation, role exploration, and physical room presentation; repair broken workflow connections before adding more front-door explanation.','"I agree with your assessment and approve your plan"; entire jurisdiction tree reachable, Legislative Maps visible and walkable, live rooms arranged by civic roles, display names, instant beta residency and open role observation. Claude paused during this iteration (2026-09-12).'),
 'demo-mode-write-isolation':('C (real writes, compensating void)',"Demo actions enter the real tables AND the permanent audit chain, tagged with the demo session; at session end a compensating void entry is appended per action, so the chain stays valid and the permanent record carries every demo action. Chosen for multi-user interaction: during the session other users see the demo actions as real. Build: demo mode bypasses role gates (engine authorize + the controller POST role gates; owner-privacy, operator and auth gates stay), the audit entry carries demo_session_id, logout/expiry appends the void entries and reverts the session's data effects.",'"I like this because this will allow multiuser interaction." (2026-09-10)'),
 'demo-mode-identity':('A (box-level: instance_class scale_demo)',"Demo mode is the instance's class, set at setup: instance_class = scale_demo. Every action on that box is a demo action; the beta box (production class) writes for real. The desk should not have asked: the class is tagged at setup and was already known.",'"This is tagged to the instance on setup as is already known. This isnt new. Im not sure why its a question other than a failure by the subagent to know this" (2026-09-10)'),
 'demo-residency-window':('A (instant, 0 days on the beta box)','Confirmation is instant on the beta box: CGA_RESIDENCY_INSTANT=true makes ResidencyService::thresholdDays resolve 0 (the single owner every reader uses); the constitutional residency_confirmation_days setting stays 30 and rules again when the flag is off. Two further rulings in the same message: read access everywhere regardless of residency or role (a role gates actions, never the page), and demo mode where a user goes through the motions but the actions do not persist beyond the session.','"I think the 30 days on residency verification is gating far too much. Since this is Beta lets make it instant. Also you should be able to navigate through ALL jurisdictions regardless of your residency anyway. ... I want users to be able to go anywhere and see the current actions happening. It seems a lot of pages are gates on permissions they ought not to be. Even if someone doesn\'t have a given role that doesn\'t mean the user shouldn\'t be able to see the page. In non Demo mode they should still be able to see everything even if they cant affect the outcome for roles they don\'t have. In demo mode they should be able to go through the motions. The impact is the actions shouldn\'t persist beyond their session." (2026-09-10)'),
 'bench-scaling-law':('B','THE BENCH LAW. F = the jurisdiction\'s judiciary_min_judges_per_race setting (the floor; default 5; a new instance may move it). S = the legislature\'s Type A seats (the population chamber; Earth 1,999). Leaf court: bench = max(F, the next odd number at or above S / 10). Court with n constituents: the same value is the minimum; judges per constituent = ceil(minimum / n); bench = judges per constituent x n (equal per constituent, Art. IV §2; oddness is enforced on case panels, not on the bench). Examples: a 10-seat council with F = 5 gives 5; Earth with 1,999 Type A seats gives 201. The three population bands (5/7/9) and the hard-coded GREATEST(5, ...) in the provisioning SQL are replaced by this law on every path. Step 4 writes min_judges from it. B and C are the same shape because the seat law is a cube root of population; B reuses the stored seat count.','"a court with constituents grows past that as judges per constituent - This implies the formula only applies to leaves then. The floor isnt actually 5. The floor is the floor. In constitution settings in the setup the floor is defaulted to 5. new instances can move the floor. B and C seem similar since the legislature is also tiesd to the cube root." (2026-09-05)'),
 'europe-node-identity':('B','Mirror join. The Azure (US East) box stays authoritative and online 21 to 23 September; the Europe node mirrors it. More mirrors (Africa, Asia, South America) if affordable.','"Once I havegood US East Boxes I will mirror join them in Europe. I may even spin up another mirror in Africa and Asia and South America if I can afford it." (2026-09-05)'),
 'bench-and-quorum-law':('A','One rule everywhere. The court bench follows THE BENCH LAW (question bench-scaling-law, ruled B the same day): bench = max(judiciary_min_judges_per_race, next odd at or above Type A seats / 10), applied as the minimum multiple for courts with constituents. The stored quorum number is capped at the seat count. The seat floor comes from the jurisdiction\'s own settings row. Meaning recorded for the operator: 5/7/9 is the number of judicial SEATS on the jurisdiction\'s one court (the bench), not the judges on a case. A case panel is 3 judges (minor, moderate), 5 (serious) or the whole court (major constitutional, forced odd), clamped to the seated pool. A court with constituents grows past the floor: bench = judges per constituent x constituents. Rooms are infrastructure (ruling q4a-rooms); appeal tiers follow the jurisdiction tree (settled). The constitution binds only the floor of 5 per race; the 7 and 9 are a config dial. The dial is replaced by the bench law of question bench-scaling-law (ruled B).','"I think I get why this question seems not to make sense. Is this for Scaling purposes? I would imagine that there would be pools of judges being appointed or elected. When I see 5/7/9 I think this is in reference to the number of judges on a given case, not total members of the circuit. The analogy is Court Rooms vs Court Houses vs Court Circuits/Systems. IF this is for scaling puropses in Step 4 it shoudl scale with the population appropriately per the constitution. I dont think that is bound to 5 7 or 9 in the ceneral. If I have this wrong though let me know." (2026-09-05)'),
 'dup-legislatures':('A (by the operator\'s rule)','Two jurisdictions of 940,327 are affected: Githunguri and Kalmar. The cause is in code: the parent seeding reads the row then inserts, and legislatures(jurisdiction_id) has no unique index; the retired parallel sizing job of 2026-08-29 hit that window twice. The operator\'s rule: a fluke is deleted, a code problem is fixed. Both apply: soft-delete the later row of each pair and its map; add the live-unique index so the window is closed for the fresh cloud run.','"Wait you mean like two jurisdictions total have this problem? Out of the whole million? Like a bug introduced during testing or a problem with the code? If a fluke delete the flukes, if a problem with the code where many if not all jurisdictions have extraneous rows then a code fix is in order to unify that." (selected B; resolved A by the stated rule, 2026-09-05)'),
 'seat-mint-owner':('A','A Step 4 lane calls ElectionLifecycleService::scheduleGeneral per legislature after the boards land. It works in every game mode. The same lane serves the live mesh later.','"A" (2026-09-05)'),
 'zero-seat-chambers':('A','The seat-minting lane skips every zero-seat chamber and writes no election row. Box read 2026-09-05: 17,250 zero-seat chambers, of which 17,233 are leaves; a fresh run seeds leaf legislatures only where population > 0, so the leaf chambers are a box artifact and do not recur; the 17 zero-seat parents are empty subtrees, recur, and the skip rule covers them. The nine zero-seat DISTRICTS are engine behaviour (a zero-population bin under the sub-2 rule writes seats = 0) and recur on a fresh run: fix the rule so a zero-population bin gets no district of its own, then redraw the nine.','"The probably are empty but were created due to some lack of skipping. This is a box issue. Unless you are suggesting these would show back up in a Fresh Cloud Run (Which is slated for after this next build and refinment phase) then its a non issue." (2026-09-05)'),
 'sub-institutions-path':('B','A Step 4 lane files F-LEG-009 (committees to K(S)) and F-LEG-016 (departments to D(P)) as system acts without a chamber vote. Needs an engine change: a system-actor filing path that records the act and skips the vote. Step 4 sculpts the world on the geography of Steps 2 and 3; Step 5 simulates what people do in it. A setup that reaches Step 5 is the vision for the conference; a setup that stops at Step 4 is the attendee\'s chance to build that vision.','"committees and departments would exist in Step 4 insititution scaling on a scaled live box. Its like a game of Sim City where the entire map with all the infrastructure buildings are there and done and the roads and electricity are in and water pipes etc. all the zones are made and all the player decisions have effectivly been made. Step 5 is the point in sim sicty after the play button has been turned on and the world has filled with sims who have built their homes and businesses and industries already as they do and the load is now on the infrastructure grid (traffic, water usage, electric usage, etc). Step 4 Sculpts the world that sits on the geographic reality built in Steps 2 and 3. Step 5 simulates what people would do in that world. A game setup including Step 5 is a vision for the conference to see. A game setup going to step 4 is hteir oppurtunity to build that vision for themselves" (2026-09-05)'),
 'sim-scope-for-demo':('B','Full planet, all stages. Order: optimise Step 4 to the ETL paradigm; run it multilane on box E in iterations with halt, resume and rollback; gun for the full planet; lock the Step 4 result; then the same iterative build, test and rollback procedure for Step 5. Duration is measured on box E, never assumed.','"Both Step 2 and Step 3 have finely tuned Geodata and LEgislative Map engines that are designed to process at scaling speeds on the scaling hardware they find themself on. The ETL paradigm is what guided that development. Once we optimize Step 4 for this Paradigm we will see how fast it can really run on this PC. I for one dont think it wil ltake that long. Unlike Steps 2 and 3 there is no GIS data to process. With Step 3 now locked in on E box we will iteratively do Step 4 multilane runs. Then let it go depending on the actual time we observe. We will gun for Full Planet. Once we do that We will lock in Step 4 results and then perform the same iterative build test and roll back procedure for Step 5." (2026-09-05)'),
 'sim-revert-scope':('B','The full app-level population teardown, matching how Steps 2/3/4 roll back: each step deletes its own produced output and keeps the layers beneath. Step 5 deletes the sim POPULATION layer in FK-safe bounded chunks scoped by the sim provenance (sim-%@demo.invalid users, jurisdiction_cohorts, this run\'s rows) — the Step 2 map-fresh template — namely people, cohorts, candidacies, ballots/vote-casts, tabulations, seated legislature_members, and the sim civic records (organizations, bills), then un-certifies the elections seating advanced (back to their post-Step-4 scheduled state), and stops before Step 4\'s institutions and every map. The bookkeeping reset already built (sim_items + leases + run row) is its first step.','"How does Step 4 3 and 2 handle their roll back procedures if any?" then, after the 2/3/4 pattern was shown, selected B. (2026-09-06)'),
 'read-only-lock':('A','A new instance flag, toggled by the operator. Reads and walking stay open. A visitor can assume a role and act through the UI; the engine and every write endpoint discard the change and say so; registration closes; the sim and clock pumps pause.','"We will arrive at a steady state where they will be able toassume roles and do what they want. The changes just wont actualyl write to anything." (2026-09-05)'),
 'public-walk':('A','Every read surface is public, including the sim console as a read-only view. All writes refuse under the lock.','"A" (2026-09-05)'),
 'demo-mesh-host':('plan','The Azure cloud box builds the world fresh through the setup wizard: scale it up to 96 cores for the build, then scale it down and mesh it to a node hosted in Europe. demo.worldofstatecraft.org = the read-only simulation; beta.worldofstatecraft.org = the joinable, writable instance. More nodes if time allows. The fresh cloud run follows the Step 4 and Step 5 build-and-refine phase on box E. The identity of the Europe node (mirror or sovereign restore) is the question europe-node-identity.','"I have a cloud Box on Microsoft Azure ready to scale up for fast setup build (on my 12 core Alienware m17r3 I was able to do geodata injestion in hours, and while not benchmarked end to end I think I was able to do maps in 24 hours. I will have access to temporarily scale up a 96 core machine that I will scale down then mesh to a node that will be hosted in Europe. If I have ample time I might add more. The idea is demo.worldofstatecraft.org will be the simulation and beta.worldofstatecraft.org will be the player joinable and writable version)" (2026-09-05)'),
 'wizard-ladder':('A','Steps 0 to 6 as the diagram. The route range and the stepper extend; the counter convention stays. The scale choice and the simulate choice made earlier decide whether Steps 4 and 5 open; otherwise the wizard skips to Step 6. Unify one step at a time.','"We will be unifying the setup and doing it one step at a time. The autoscale choice made with the demo simulated choice will dictate if Steps 4 and 5 open up. If those options werent selected then it would skip to step 6." (2026-09-05)'),
 'done-flip-vs-pages':('A','The pages trigger. Step 4 shows bars per the ETL paradigm with halt and resume, and the operator improves Step 4 in iterations the way geodata ingestion and map drawing were improved. The done flip only refreshes the map quality statistics. Eager acceptance ends at maps.','"When I got to Step 4 I should see the UI I would review and bars following the ETL paradigm and choose to halt and resume the scale up. This is how we iteratively improves geodata ingestions and map drawing." (2026-09-05)'),
 'boot-prewarm':('C','Keep as is. The warm builds the raster tiles and the boundary caches the map viewer needs; it stays. The failed rows are redelivery ghosts of jobs that completed. Measure the restart cost on the fresh cloud box; follow up only if it competes with Step 4 or Step 5.','"I believe the prewarming was needed to view the district/panel maps and the rasters. If they arent needed after setup though I guess they dont need to be? I am not sure what the impact these failed jobs would have on a fresh box in the cloud. You may be paying attention to a non issue on thsi question." (2026-09-05)'),
 'default-queue-sweeps':('C','Keep as is. Recorded: the timer half matches the cron analogy (one clock job each minute reads the timer registry and fires due timers, 500 per minute at most); the three sweeps it also starts scan jurisdiction-scale tables each minute and grow with rows, not with timers. Measure them on the fresh cloud run; follow up only on evidence.','"I think you are paying attention to errors made in development that may be non issues. Alternatively there may be something with the clock sweeps that scale with the jursidcitions or insitutions that I need to pay attention to. I am imagining a cronjob like system. In that world there is one clock and all the time based things are registered and fire ass appropriate. Explain to me what the clock sweeps are. Analgoy: I can have thousands if not millions of crton jobs on a linux server but not each of them need to be called. Only the main clock which scans the registry of objects that have filed for cron jobs and fires using some compact logic mechanism. Is that what this is or am I off base" (2026-09-05)'),
 'host-memory-budget':('deferred','Deferred to the fresh cloud run. Follow up only if resource issues appear there.','"This might be moot as implemented already. unsure. If we run into resource issues on the fresh run in the cloud we can follow up." (2026-09-05)'),
 'founding-map-mint-phase':('B (already shipped)','RESOLVED as moot by the ledger single-home build (2026-08-31): the world build (phase 2) mints and stamps founding-map containers at the ingest tail beside the ledgers — option B is what shipped. The benchmark reset spares the containers (active flips to draft, never deleted); adoption keys on districts-present.','"irrelevant and solved in another chat" (2026-09-01)'),
 'wos-vcpu-quota':('C','STAY at 10 vCPUs. The WoS box caps at D8als_v7. Quota expansions are the operator\'s manual act only — the box and its sessions never request them.','"stay. I will call for expansions manually only." (2026-09-01)'),
 'subtree-activation-shape':('B+','MULTI-LANE PER-PLACE BOOT, structure only, never one opaque transaction. The standing paradigms dictate the shape: lanes sized to the machine, one committed chunk per place, resumable, visible per-lane progress. Elections fire where voters exist: real mode has no voters at boot (residents arriving trigger each founding election later, per the population-mode ruling); simulation mode elects through the sim itself. Setup exits when everything completable-now is done; remaining boots continue in background. NEW BUILD ITEMS queued: an app-wide background job monitor (floating indicator + drill-in list with live bars) and demand priority (opening a pending place promotes its boot to the queue front, the streaming-install model). Duration gets a measured baseline, not an assumption.','"Always using multi lane up to whatever the system resources can handle... always making it visible. I believe there is a paradigm in the documentation somewhere that should dictate this. ... stay in the setup process until everything is done that can be done ... some sort of background job monitor system needs to be in the app ... similar to how games like World of Warcraft did it ... anything else the player happened to stumble upon, it would bring those things to the front of the work queue to minimize the gap." (2026-08-29)'),
 'ingest-tail-apportionment':('A','PINNED for the next fresh box: the ingestion run itself finishes with apportionment (sizing) and the border precompute, before activation and before map acceptance — acceptance is not a precondition because unaccepted data makes the precomputation moot, not wrong. The Philippines race that made mid-ingest synthesis dangerous is dead (the positional resume class was removed), so the tree at the finalize barrier is trustworthy. One rider ships with it: a lawful repair that changes parentage (a collapse ruling, a manual re-parent) re-queues just the touched parents\' borders. Tested on the next fresh run.','"The Philippines issue was a bug in the code during this development. That wouldn\'t occur in reality... we can get the apportionments and the geometry precomputed as part of the ingestion phase. Pin that for the next fresh box... you wouldn\'t even need acceptance of the map data yet, because if the map data wasn\'t accepted, it wouldn\'t even matter." (2026-08-29)'),
 'box-vm-memory':('C+','LEAVE MEMORY ALONE — the paradigm is the fix. Raising the VM share is ruled impossible (other processes on the machine and in the application own their memory). Every kill class this box saw traces to unbounded single-process work; the remedy is ETL-paradigm shape (bounded units, fresh processes, host-derived lanes) — already proven by the per-scope map sweep (Earth in 9 minutes, zero deaths, through the scope that killed the monolith twice). Engine items A1-A4 sanctioned 2026-08-29 to finish the job.','"Leave it alone... increasing memory is impossible because there are other processes on this machine, and there are other processes in this application that have memory of their own. But what will work is following the ETL paradigm." (2026-08-29)'),
 'population-mode-autoboot':('A','CLOSE THE LOOP. Plain statement of what was asked: in population mode (a REAL game mode for live worlds, not only dev/demo — a place turns on when enough verified residents live there), the code recorded the crossing but never booted the place; an operator had to run a command per place by hand. Ruling A: the crossing now triggers the full boot automatically — seats sized, board seated, founding election opened, because the residents are real. Applies the same in dev and live. Build queued post-certification, lane 3.','"If this only matters in dev mode (which simulates data for demo purposes) closing the loop seems fine. I am not sure what this means. I think this question predates our new communication menthod of using technical english. I have ADHD." (2026-08-29 — the question also triggered the standing order: rubric entries use plain technical English per the communication guidelines.)'),
 'protomaps-online-fallback':('D+','BLANK UNTIL THE FILE ARRIVES stays the behaviour NOW (option D). Future build: a SETUP OPTION where each instance operator sets the standard — three choices at setup: (1) install protomaps locally, (2) use the web-hosted tile service, (3) install locally AND use the web-hosted service while the download runs. Queued as setup-wizard work post-certification.','"I believe there is a web serving method. What we can do is offer it as an option at setup. The user can choose to install protomaps, use the web hosted version, install and use webhosted. To this end the operator sets the standard." (2026-08-29)'),
 'cloud-geodata-source':('C (staged)','Build and test the REMOTE DOWNLOAD path with visible progress, pinned for equivalence with the D: archive. Verified upstream equivalents: geoBoundaries = public repo commit 78a697d23 (clone-at-commit = byte-identical; upstream HEAD has moved, so the downloader must pin the commit) · WorldPop = frozen release R2025A v1, 2023, 100m constrained (exact archive filenames exist at data.worldpop.org/GIS/Population/Global_2015_2030/R2025A/2023/<ISO>/v1/100m/constrained/) · protomaps pmtiles = display-only, not a math input. First run: fresh E: box, remote pull, expect the eleven base maps to land the same mathematical conclusions, then the full planet with desk watch.','"look at what is in the d drive and then go look at the online sources to see if you can find their absolute equivalence, and then we can test pulling that data. I would need to see progress bars and or something that indicates that it is pulling that data properly and downloading." (2026-08-28)'),
 'cloud-burst-architecture':('C (wiring, staged)','Container worker jobs next to an on/off VM. Ruled FEASIBLE by code read 2026-08-29: the mapping plane is fully queue-shaped (AutoscaleWorkerJob + MapScopeLaneJob on the autoscale queue) and all run state is database-backed (leases, heartbeats, halt/resume on the run row; population math reads worldpop_rasters in postgres; no local control files in the worker path). External worker containers pointed at the box\'s redis + postgres therefore consume mapping work with NO engine rebuild. Wiring needed: app image in a registry, Container Apps Job with a KEDA redis scaler on the autoscale queue, private network to the VM, and a plain queue:work command override (never the horizon entrypoint, which auto-dispatches a planet prewarm on every boot). Two bounds: the geodata INGEST phase is not queue-shaped (python lanes on the VM, local archive), and postgres anchors everything (connection budget caps all lanes at 56 total; at full burst postgres itself needs about 17 cores, so the VM resizes up during a build regardless). NO separate always-on VM is needed: the one game box turns on and off, workers burst around it.','"I would like to do the container worker apps jobs next to a VM that can turn on and off. I\'m not sure if that\'s possible based on the way the code is written. Effectively if I can have workers spin up as needed to scale, that\'s fine. If we need an always-on VM that\'s separate, then let me know. But it doesn\'t seem like I would need that." (2026-08-29)'),
 'cloud-idle-posture':('A','Deallocate between sessions before launch. About $45/mo idle (disk + IP), start on demand in about 2 minutes. The VM is on only while people play or a build runs; workers alone cannot serve the game (no UDP ingress on serverless, and postgres + redis live on the box).','"Minimum workers. The whole point of using workers I thought was so that you only had up the ones you needed when you needed them, and then it could spin up more as necessary. So always on is no. We are definitely going to deallocate." (2026-08-29)'),
 'cloud-region':('A (staged multibox)','First box in US East. Then a second box in Europe, transferred or cloned, for access from Poland. The Europe box\'s identity gets decided when it is planned: a JOIN makes a read-only mirror with no accounts; a clone-restore must mint its own identity (the import path filters instance_settings).','"We are doing Azure. I am going to build the first one in US East, and then I am going to transfer or clone one to Europe so that I can access it from Poland." (2026-08-29)'),
 'era1-retest-maps':('A','The three era champions drawn on the block engine (6f4ee42) as auto standards for his walk: Maldives 199e55ac · Malaysia 2b559c81 · Bangladesh a876aca1. His tweaks join the tweak-potentials pile (ALGORITHM.md §10c). If the walk clears them, the next phase begins.','"If you are identifying these candidates to walk, make their maps form the current standard and I will walk them. We can add any tweaks I make to the pile of tweak potentials. If there are no new candidates to walk we can prepare for the next phase." (2026-08-28)'),
 'gate-expansion-maps':('B+','ALL SIX join the gate (the B five + Chile): India, Philippines, Canada, Egypt, Chile, San Marino — the test block of eight. Auto baselines regenerated per engine change; his manual clones become the standards as he blesses them (the USA method).','"go ahead and provide me the links to all the examples and I will auto map via stepper then manual map and tweak to add to the non regression panel … This way, I should be able to have nonregression gates across the entire test block of eight maps." (2026-08-26/27)'),
 'good-maps-adopt':('A','ADOPTED at iteration 19 (engine 42495b5) after the Class-1 round: rewalk verdict accepts the set; next phase = the planet-wide Type A sweep on this engine. STANDING REGRESSION GATE: any algorithm tweak requires a fresh Earth+USA iteration scored against the standards before shipping (database/good_maps/ALGORITHM.md §11).','"With very little exception I would say this is the best map set you have ever created. … Next phase will be to fully map all jurisdictions making sure they stay legal and optimize their statistics like these maps are optimized. Any tweaks made to the algorithm would necessitate an iteration of Earth and USA map to make sure the logic isn\'t being compromised." (2026-08-25)'),
 'sim-org-bill-rates':('B','Census-flavored: per-capita org rates (parties, nonprofits, businesses) + bills per session — realistic even though it mints millions of org rows planet-wide (implemented with a representative sample dial + true-density aggregates so an 8 GB box still runs).','"For the Purposes of Demo simulation and development purposes We want census flavored." (2026-08-08)'),
 'sim-leaf-courts':('A','Next sim round, BEFORE the demo — full courts everywhere, committee-slate nomination for leaves.','"What you and I are inching toward is full scale deployment simulation. So I will cotest the manual Map and the Simulation of that specific jurisdiction in the same go. Therefore it is imperative that we have this ready." (2026-08-08 — see the GOAL PATH: narrow sim → tour/refine → local multibox mesh (2 Linux PCs + Pi 5 + Pi 3B+ + this Windows box) → cloud instances Azure→GCP→AWS + instant-deploy templates → smaller providers. Close dev with THREE meshes: Demo Simulation, Real-World High-Acceleration prebuilt, Real-World Real-Time. Then lanes 9-12 marketing. Deadline: Labor Day weekend; hard stop Sept 19 Poland flight.)'),
 'edu-arming':('A','Pre-train demo members (seeders file F-EDU-001) — the walk shows a trained fleet.',''),
 'mass-pass':('A','After the race fix, pull lane 1\'s commits to the game box and run the ~9,708 mass pass now (ETL-chunked).',''),
 'lane3-compact':('A','Compact lane 3 now — it resumes into seating a committee + the exit walk.','Operator will NOT manually walk anything until we are all GREEN and ready.'),
 'ranked-live':('A','Build the secrecy-safe live aggregate, DAILY-BATCHED (results are invisible-until-count today, so daily provisional standings — no in-request decrypt).',''),
 'secondary-trade':('A','Pull into Wave 4 — lane 13 builds share resale on the exchange (needs schema).',''),
 'handshake-4xx':('A','Fix in Wave 4 — catch the cross-class refusal, return 409/422 gracefully.',''),
 'b2-pairing':('A','Keep compact-first (Type B clumping; matches intent).',''),
 'oversight-live':('B','GOVERNMENT IS PUBLIC BY DEFAULT — the live console of in-progress proceedings too. Organizations decide their own visibility. ⚑ SETTLED LAW, never re-ask.','"I dont know how many times I need to reanswer this question."'),
 'orphans':('A','Delete the orphan surfaces (CandidateProfile.vue etc.). ⚑ SETTLED, never re-ask.','"I already answered this many times as well."'),
 'q4a-rooms':('A',"courtTiers = a jurisdiction's tree-DEPTH. Live Rooms / public squares / chats are INFRASTRUCTURE — NOT constitutionally the same as a court-as-jurisdiction. A COURTHOUSE has many COURT ROOMS. Reframe the formula (doc amendment); no schema.",'"LIVE ROOMS AND PUBLIC SQUARES ARE INFRASTRUCTURE AND NOT CONSTITUTIONALLY THE SAME AS A COURT AS A JURISDICTION. Court House DOES NOT EQUAL Court Room." ⚑ SETTLED, never re-ask.'),
 'advocate-gate':('A','Advocate stays an INSTANT competence REGISTER — no merits gate, no approval lifecycle, no qualification catalog. Same as every role: WANT THE ROLE → DO THE (K-2) TRAINING.','"We settled this with the other roles. You want the role, you do the training. To do the role you do the training." ⚑ SETTLED, never re-ask.'),
 'scale-committees':('B','EAGER — provision committees up front in STEPS alongside executives/judiciaries; an accepted planet already has them. Doctrine: ALL sub-institutions build eagerly, scaled to the recorded population of the jurisdiction.','"All things should be eagerly built up front up to the recorded population of that jurisdiction in the data. This should properly scale the map."'),
 'scale-record-disposition':('A','MIRROR ACTS — copy-per-constituent WITH history for every non-Act record family; the two hard cases (open cases, sitting judges) ruled separately below. Symmetric with union by construction.','"Mirror"'),
 'scale-case-venue':('B',"Case-by-case re-venue: the case's JUSTICES direct each open case to the appropriate constituent jurisdiction, within the bounds of their court-system rules.",'"Open cases would be directed by the justices of the cases to approparite jurisdictions wihtin the bounds of their court system rules."'),
 'scale-judge-tenure':('B','CLOSE AT DISSOLUTION — the court ceases with its jurisdiction; appointments end and the successor court re-nominates.','"It all closes together."'),
 # ── Round 1 of the Setup + Viewer walkthrough (operator, 2026-08-04) ──
 'map-adopt-scope':('C','Planetary now, scoped-READY later — ship planetary but carry the scope column so scoped is additive.','Each PARENT jurisdiction controls its own internal subdivisions for jurisdictional purposes. The global layer locks in by the EARTH election board; national election boards subdivide within, and so on down the tree. Once that cascade is complete it becomes a DRAFT CANDIDATE.'),
 'map-select-authority':('D','Selection is automatic from the standing census RULE (census year -> derived map -> next term); a legislative act only OVERRIDES it.','Operator/admin by default, then whoever is the current keeper of the rule.'),
 'merge-bulk':('B','Collapse same-space chains at INGEST so the queue never fills with them.','⚑ Three constraints on the collapse, operator: (1) POPULATION CHECK — geometry alone is not enough. Jurisdictions that MOSTLY overlap but do not are the tricky case, and any populated lack of overlap must not get locked out; same space + same population confirms same PLACE. (2) NEVER ORPHAN anything below the stack — no jurisdiction or cluster beneath a collapsed chain may lose its lineage. (3) Real players snap to the nearest appropriate ADM level at GROUND level and chain up from there. "Overall im fine with doing it at ingestion."'),
 'adm-empty-walk':('A','Fix both now — skip levels the metadata says are absent AND memoise the directory walk.','For testing; another fresh run is coming to make sure we stay on track.'),
 'list-stats-columns':('B','Own-row + direct children only — no recursion, no new recursive-CTE endpoint.',''),
 'setup-shell-menus':('A','Lock everything except Setup, Jurisdictions and Learn until setup completes.','Plus the OPERATOR CONTROLS — everything is locked except operator controls, setup controls, and the three in A.'),
 'guest-banner':('B','Collapse into the header bar as a small badge beside Log in / Register.',''),
 'about-surface':('A','Move the content into the Learn tab; remove the block from the viewer.','⚑ CHECK LEARN FIRST — do not duplicate or override what is already there. And a STANDING instruction for the whole walkthrough: much of the UI is explanatory text that previous design/developer AIs generated. Expect to be cleaning a lot of that out as we go.'),
 'disposable-pg-on-box-e':('A','Review lanes create and drop nonce-guarded disposable cga_* / codex_* databases on the existing postgres of box E; the world database is never a fixture; every database is dropped at the end of its run.','"1: A" (2026-09-14)'),
 'second-compose-project-box-e':('B','Deferred: the two-node mesh join and TLS reviews run on a Linux host or the restored cloud box; no second Compose project on box E; both register rows stay BLOCKED with their harnesses prepared.','"2 and 3 Sounds like this is just testing that isn\'t blocking building. if so defer. if not let me know." (2026-09-14; desk assessment: both rows are verification only, no build item depends on them, so both are deferred)'),
 'benchmark-go-scope':('B','Deferred: no simulation or setup run starts on box E for the review campaign; the Setup worlds and Scale rows keep their written fixtures and harness and wait for a dedicated benchmark window.','"2 and 3 Sounds like this is just testing that isn\'t blocking building. if so defer. if not let me know." (2026-09-14; desk assessment: both rows are verification only, no build item depends on them, so both are deferred)'),
 'video-a11y-tooling':('A','Playwright and axe-core added as dev dependencies with a Chromium download inside the Vite container; unblocks the video decoding review, accessibility pass 2 and the D1 rehearsal runner.','"4: A" (2026-09-14)'),
 'translation-first-pass-provider':('A','Local model on box E for the machine first pass, started on GO; plus a master export of the missing strings as JSON with a per-surface context header that any AI can translate, and a validating importer for the returned file (build item LG-0).','"I need a master string file (probably JSON?) I can drop in any competant AI that will then translate an equivilent. Include some header block for the surface the string belongs to for proper context to help the translation mechanism. By exporting this I should be able to scale up fast. If you have a reccomended local AI give me more detail so I can look it up. I am totally fine with using a local AI if it is accurate enough. I would prefer it even." (2026-09-14)'),
 'windows-public-deploy-policy':('B','deploy.ps1 gains the public-Matrix configuration-generation gate mirroring deploy.sh, plus the Windows configuration-failure harness case (DP-1 confirmed). Any volunteer hardware may host a public deployment.','"Any volunteer hardware can be a public deployment by anyone. THIS deployment you are developing on should be capable of it but I dont intend to make it public as the demo and beta will be on linux boxes in the cloud." (2026-09-14)'),
 'learn-disclosure-auth-pages':('B','Mount the Learn-only command bar on Login, OperatorLogin, Register and the bare Operator console (build item LE-5).','"Education is important. If there are front door pages that need education surfaces add them." (2026-09-14)'),
 'node-types-default':('A','Individual node is the default, and every person starts in a household of one. The Community node is an optional add-on: the World of Statecraft simulation, or a real community. Either can connect to another node and sync. No fresh-node front door is built now. Setup work targets managing this running development instance, which keeps its demo data and its maps (no re-import). A public household node later starts from scratch.','"Every individual is in a household. The household is going to be a household of one." · "the individual node is a default" · "World of Statecraft is ultimately going to be the simulation community node that they can run kind of like as an add-on, or they can choose to host a real community node."'),
 'node-scope-vocabulary':('C','Free-form rules inside four contexts (individual, household, organization, community), built on the civic roles. Reuse the system roles (R-xx) for organizational roles. Add individual and relationship roles on top, with user-defined labels (a CRM label such as friend, family, coworker). A node operator onboards each person by the relationship they define, for example by an invite sent over an external channel. Household and Organization are the same tool: a household is an organization type. A person opens data to individuals, to user-defined groups by membership, or to the community data of the places they occupy.','"free form rules within individual, family, organizational, and community contexts" · "reusing them when it comes to organizational roles" · "adding more individual roles for forming relationships" · "an organization is an organization is an organization. household is just a type"'),
 'assistant-confidential-memory':('D','Handled by permissions, not by a single sealing rule. The assistant datastore receives read, quote, write and other permissions according to the civic role of the user and the post-relationship data-handling policies. Community representatives and community nodes set those policies for their own data. Households set them when they establish shared ownership of a datastore. The same holds for organizations and other owners.','"This is a permission to give the datastore assistant read, quote, write, etc permissions depending on civic role and post relationship data handling policies. These would be set by the community representatives and community nodes for their data, households when establishing shared ownership of datastores, and so forth." (2026-11-03)'),
 'assistant-community-key-fair-use':('D','A per household, organization and community interface for sharing compute. Keys propagate as subkeys: a holder issues subkeys that may relay requests to models through the internal keys of the holder. Node operators who keep keys share their layer securely between them. The quota belongs to each subkey relationship, not to a person.','"This would be a per household/organization/community interface for this type of sharing. Or subkey propagating (issue keys that have access to relay things to models with these internal keys. The node operator keepers of keys would share exit their layer securely between them. The quota is per subkey relationship." (2026-11-03)'),
 'gp-order':('A','One interface and the assistant first. The second-node proof follows at once.','"one interface, we\'ll do the interface over the combination first." (2026-12-13)'),
 'gp-sim-data':('A','Keep all of it on the demo box and accept the limit. The map data is real, not simulated: geography, generated district maps, the first election boards and legislatures all stay and belong to every community node. The setup wizard is the tool set that makes the map data: geography is agreed and locked first, then districts generate from it. Map data is served self-hosted first, then from a node in the mesh, then from the official public sources when a host cannot store it. The simulated acts stay on the demo box. The live pilot is a separate box.','"the map data is not simulated. It is the culmination of years of work ... self-hosted first, then local in the net mesh next ... We\'re going to accept the limit there." (2026-12-13)'),
 'gp-small-node':('B','Start everything on every node. Every node is a community node. The community part may be dormant where the hardware cannot carry it. The pilot includes the community tools.','"we are starting from the perspective of this is a community node. You exist in a community ... the community node can be dormant, but we\'re not going to be operating with the dormant one." (2026-12-13)'),
 'gp-space-word':('NONE','No new named container is built. The system starts with the individual. A person separates their life with what exists: projects, labels, tags, households and organizations.','"That\'s kind of like was me talking about my life. That\'s kind of irrelevant ... They can do that in their project plans. They can do that in their labels or their tags." (2026-12-13)'),
 'gp-lock-unlock':('ALL','A person may choose any unlock method their device supports.','"they should be able to choose any and all options depending on what their device can support." (2026-12-13)'),
 'gp-pillar-groups':('NONE','Not a separate concept. An organization or a sub-organization owns calendars and other items as assets.','"an organization can own a calendar. Like that\'s no problem ... these are just like object assets inside." (2026-12-13)'),
 'gp-ballot-assistant':('B',"The assistant may carry the ranking. The assistant's reach never exceeds the user's. The assistant records nothing about the person outside the person's own space.",'"the assistant\'s knowledge and capabilities should not exceed that of the users ... the assistant should not be designed in such a way as to record information away from the user outside of the user space. It\'s as if the user is talking to themselves in their own mind." (2026-12-13)'),
 'gp-handshake':('A',"Approve each new node first; the owners can change this setting. A node that joins a household, an organization or a community is accepted by that body's decision mechanism across its governing nodes, the same as joining a computer to a directory domain. Every individual is a household of one, and a household can join a larger household.",'"it\'s the household decision mechanism that chooses that first. So I say approve each node first, but they can easily change the setting as well ... every individual is in a household. They\'re just in a household of one." (2026-12-13)'),
 'gp-workout-generator':('A','Programs that a person writes or imports. No automatic builder.','"programs that a person writes or imports. It\'s going to be that." (2026-12-13)'),
 'gp-dub-voice':('B','Each owner chooses and brings their own voice key. Translation and dubbing are out of scope for now; the operator works on the personal side first.','"I\'m going to answer B on that, but ... that\'s kind of too far in the weeds at this point ... we can drop it. And I will do some more work on the personal side before we add in the translation part." (2026-12-13)'),
 'gp-post-platforms':('ALL-COALITION','All the platforms the Cosmopolitan Coalition uses today, as listed on the Coalition website.','"all the ones that the Cosmopolitan Coalition currently has, which should be knowable if you check the Cosmopolitan Coalition website." (2026-12-13)'),
 'atproto-depth':('NONE','No connection to the Bluesky network as an application. The question was about the shape of the node\'s own social feed. Posting out to outside platforms stays as ruled in gp-post-platforms.','"I have no interest in actually connecting to the Blue Sky network as an application. I was just exploring that." (2026-12-13)'),
 'site-paid-how':('OWN-PROVIDERS','Statecraft takes no money. It is open source. A person, household, organization or community connects its own payment providers (Stripe, PayPal and the like) in the same place as its other outside connections, and may show payment handles such as Zelle or Cash App. Sites are built with the page builder on nodes the owner controls, with the owner\'s own domain and DNS and the owner\'s own analytics.','"this application is an open source application. This does not take money ... I see no reason why we can\'t include their financial institutions, whether they\'re taking payments like Stripe, PayPal ... link or show their Zelle or Cash App ... only on nodes they control for their own stuff." (2026-12-13)'),
 'gp-calls':('A','Through a provider account. The provider is Twilio. A person can route calls to their numbers, a personal phone system or a PBX.','"that is the Twilio connection ... people could set up their personal phone system or their PBX." (2026-12-13)'),
 'gp-old-rows':('A','Close the four rows as no longer needed.','"Yeah, close them. They\'re no longer needed." (2026-12-13)'),
 'gp-instructions-file':('A','Yes. Wider order: every document points to the latest documentation; older documents are archived in date order, not pruned.','"shouldn\'t we just be unifying, pointing all documentation to look at the latest documentation ... not pruning it, but archiving it and keeping it in an order." (2026-12-13)'),
 'gp-merge-pages':('A','Merge every page that can be merged. Explanation is built into the page that does the work. Longer teaching goes in the Learn menu. No separate explanation-only pages.','"merge all those pages that can be merged and really simplify it out. The education should be baked into the functional pages ... that was the point of the learn flyout menu." (2026-12-13)'),
 'age-majority-bound':('C','No fixed bound. The default is 18. The seated governments change it by a valid act. Desk reading: the code keeps only the technical check that the value is a whole number of years; the 16 to 21 bound the desk had set is removed.','"I just set it to 18. It is up to the seated governments to change it." (2026-12-14). Added the same day: the setting exists in the template only to state the contrast that voting, civic duty and standing for office are NOT age-gated. Nothing in the application is adult content and nothing gates on this age. "So it\'s kind of a non-question." No feature is to be built on this age.'),
 'policy-endorse':('A','Yes. People and organizations may publicly endorse a bill, a law, and any vote or decision of the civic process, the way they endorse a candidate.','"Yeah, absolutely. Yeah, it\'s an endorsement of any given vote or decision or proposed law, the whole civic process. Absolutely." (2026-12-14) Corrected 2026-12-14 evening: an organization endorses through a person it has authorized, not only its agent. A person who works for it still endorses in their own name. "An endorsement is public by nature. That\'s why it\'s an endorsement."'),
 'committee-split-law':('B','The seat law covers committees. A committee holds district members and panel members in the same proportion as the two chambers hold them. A chamber ratio of 2 to 1 gives a committee ratio of 2 to 1. The dual agreement of the two chambers in a vote is unchanged.','"any committee created would have the whatever the proportion is of panel members to district members. That is the same proportions that would be represented on the committees ... if it was 2-to-1 district members to panel members. Then I would expect committees to be 2-to-1 in the same way." (2026-12-14)'),
 'subject-courts':('A','Keep the ruling. Subject courts with their own maps are built after the single-node and family work. A map is a general feature: a legislature, a court, a municipal area that has no neat boundary, and an organization (its area of business across several places) may each hold one. Row W-0711 stays open and waits.','"I\'m going to switch to A. I\'m going to keep the ruling because that can exist ... we should be having a map tool for lots of different things ... organizations could use it to define their business area." He first said one court per place for now, then changed to A. (2026-12-14)'),
 'article-community':('B','Allow it. A person chooses the audience of an article, a community included. Desk reading, because he picked no option: an article published to a community follows the public square rule there and cannot be edited or unpublished after.','"Yeah, I don\'t see why not. I mean, and then you decide your communities, of course. I don\'t see why anyone can\'t decide the privacy levels for their stuff." He also said he did not see the point of the question. (2026-12-14) Corrected 2026-12-14 evening: the desk reading that an article of an organization cannot go to a community was wrong. "No, I didn\'t say that at all." An organization article may go to a community too.'),
 'sf-join-residency':('own answer','The box is where it physically is: by geolocation where possible, by a declared address otherwise. The person is a separate matter: a person may live elsewhere than the box and declares residency through the residency system that exists in the community tools. The usual case is the physical location.','"The box is physically located where it is. So we\'ll use geolocation if possible. We\'ll have the user declare their address if they must ... they may not necessarily live where their box lives. Their residency may be elsewhere, which they can then declare, but generally they should use their physical location." (2026-12-14)'),
 'sf-first-resident-wake':('A','The place activates at once, with a minimum government: a council of the people of the community. The full institutions, the elections and the automatic clocks start as the population passes thresholds that scale. The desk checks the code for the small-population form before it builds.','"the government immediately activates. It\'s just you don\'t have enough people to create the large elaborate legislatures and courts ... You just basically have a council of people for the community. Once the population hits certain scalable thresholds, then the election systems should start engaging, and the automatic clocks and processes should start kicking in." (2026-12-14)'),
 'sf-account-default':('own answer','The owner of the box chooses at setup. A box that hosts a community agrees to the rules of that community, or sets the defaults where none exist. With or without a community, the owner may let other people register a household or a user name, or connect to sync when their own box is out of reach or they have none. The owner chooses what the box offers to others.','"that will be the choice of the node operator ... they can choose to allow others to register their own households or their own usernames or connect for the purposes of syncing to a node when they can\'t connect to their home node ... There\'s different options of donation they can offer." (2026-12-14)'),
 'sf-home-confirm':('own answer','A household on a box is that household at once: the local form. The formal form in a community exists when the household is linked to an organization the community recognizes. Local user and federated user; local household and federated household.','"your household is your household. If your question is, does the formal version of it exist in a community, that would depend if that household has been linked to an organization that is recognized by the community ... you have your local user, but then you have your federated user kind of idea. Same thing with a household." (2026-12-14)'),
 'sf-guest-speak':('own answer','The question misread the order. The order is: a person who opens an invite link joins the call with no registration. No rule on guest speech was asked for. A guest in a call takes part as an invited person does.','"you\'re misunderstanding. My point was, when I send out invite links, it has them register before they can join the call. I don\'t want them to have to do that. I want them to be able to join the call without having to register." (2026-12-14)'),
 'sf-guest-stranger':('own answer','Civic meetings are public: yes, by the constitution, already settled. For other meetings the one who holds the meeting decides, and a community may set its own rule.','"that is up to the community. I would argue for yes, personally ... in the civic sense, then that would be a yes ... anyone can make their meetings public, but if you\'re asking should civic meetings be public, then yes, they should be. But that\'s already settled." (2026-12-14)'),
 'sf-home-connection-owner':('own answer','A setting, not a ruling. The person who made the connection owns it and chooses how to share it. The household sets its own rules for shared connections. The same permission model serves every level, from a family to the Earth chamber.','"It would depend on how the home chooses to set themselves up in their rules and how they choose to share the connection and the person who created it. This isn\'t rocket science here. We have LDAP, user permission systems, group policy type objects, DNS structures ... It\'s just labeled networks and graphs." (2026-12-14)'),
 'committee-zero-side':('A','No. Each chamber with serving members holds at least one seat on a committee of 2 or more seats. The larger chamber gives up one seat. The build is not done yet.','"the answer there is no." (2026-12-14)'),
 'travel-box-shape':('B','A node of its own, of a light kind: a satellite node. It signs in, holds the communication tools, some media streaming, and the voice assistant (or sends the voice to a main node when it cannot process it). It does not run the community tools or the heavy organization tools. Defiant and Voyager are full nodes. Vinculum (Raspberry Pi 5, the car) and Discovery (the balcony TV) are satellite nodes. Defiant runs the bedroom TV, Voyager the living room TV. All four are nodes of one mesh, one household, one person.','"All devices technically are nodes ... I expect the Vinculum to be a satellite node running in my car ... Discovery to be a satellite node that runs on my balcony ... all of them will be nodes in a statecraft mesh, same household assignment. same individual assignment." (2026-12-14) Clarified 2026-12-14 evening: "same person" means the box has one registered owner. In a family, one box may belong to one member and another box to another member, both in one household. His boxes all belong to him. The kind of a box is decided at setup; no switch on a page.'),
 'flow-practice-training':('own','The training for a role is the guided tutorial of its tools followed by its check questions. A wrong answer is asked again until it is right. Passing the questions unlocks the acts of the role. Its purpose is that every member of a body has the basic training for the job.','"they just need to go through what is effectively the tutorial ... Let\'s quiz your knowledge ... If you fail, it\'ll have you try the question again until you get it right ... once you get through those simple questions, you now have that role." (2026-12-19, spoken)'),
 'flow-voice-only-acts':('own','Any act may be done by voice. A confirmation, also for an important act, may be given by voice. The reason is access.','"confirmations can have a voice only mode because this is supposed to be accessible. So anything ... confirmations can be confirmed vocally." (2026-12-19, spoken)'),
 'flow-office-offer':('own','A person who gains an office gets a notification in the notifications area to complete the training. If the person opens the tools of the office first, the training starts there at once.','"a notification, like in their notifications area, so they can complete the training. And if they attempt to go into the module and do the things, it\'ll just start the initial training there right away." (2026-12-19, spoken)'),
 'flow-witness':('own','A witness is an ad hoc part, not a role like the Speaker. The guide is for any person who uses a live room for the first time.','"anyone using a live room for the first time might need their flow ... it\'s not like a role like a Speaker of the House type of thing. It\'s like an ad hoc." (2026-12-19, spoken)'),
 'voice-ballot-kinds':('own','The assistant may carry a referendum ballot as it carries an election ballot. A person who uses an assistant empowers it to act for them in any act, once the person confirms. The assistant reads only the data the person may read.','"any user using an assistant is empowering that assistant to act on their behalf for any action once confirmed. Similarly, the context the assistant has is limited to the data the user has access to." (2026-12-19, spoken)'),
 'term-early-end-date':('own','Yes. The term record keeps its planned end date. A replacement serves the remainder of the term, and the term then resets with the other terms, which run in lockstep.','"Yes, it is for the remainder of the term. And then that term would reset with the rest of the terms, because all of the terms, I think, work in lockstep." (2026-12-19, spoken)'),
 'one-constituent-conversion':('own','A member place that is a copy of the place above or below it is treated as one community with it. Existing code turns such copies off. Desk reading: where the one member place is such a copy, there is one community and one decision. A cleaner pass over the map data is a later task, not now.','"there\'s some thing that occurs that basically deactivates a community that is a copy of a community that is a layer above it or below it, and treats them as one community." (2026-12-19, spoken)'),
 'fingerprint-election-lifecycle':('own','Add it. The box is in development, so the changed mark harms nothing.','"this is all in development, so it\'s not like you\'re damaging anything ... you can go ahead and add that." (2026-12-19, spoken)'),
 'vote-counts-as-present':('own','Yes. A member who votes is present by definition, and the vote counts toward the quorum.','"if they are voting, then they are definitionally present." (2026-12-19, spoken)'),
 'floor-vote-closing':('own','Yes. A floor vote closes at a set time. The time is reasonable and is set by the Speaker, or by the legislature in its rules if it votes on that.','"closing times would be necessary. Something reasonable that could be set by the speaker or the legislature as a whole ... in the rules package" (2026-12-19, spoken)'),
 'court-order-panel-seat':('own','Only a judge on the case may file a hearing order, a ruling or a deliberation order for it. Starting or calling a case is a separate path through the clerk.','"only judges related to the case can do that" (2026-12-19, spoken)'),
 'panel-votes-per-judge':('own','Each judge on the panel records an individual vote. The app counts them.','"Each judge on the panel records their individual votes and the app counts them." (2026-12-19, spoken)'),
 'speaker-puts-question':('own','The Speaker is the neutral referee of procedure and may move a vote forward. Most of the procedure of a vote runs by itself once started. The Speaker may put a question as an ordinary member (he was not sure on this last point).','"The speaker is kind of responsible for the procedure, but really a lot of that should be automatic ... neutral referee type powers. So they can further it ... the speaker may be able to pose a question just as a regular member, perhaps. I\'m not sure." (2026-12-19, spoken)'),
 'committee-vote-needs-meeting':('own','Yes. A committee vote needs an open meeting, even one opened only for that vote.','"a meeting must be open if you\'re recording votes. Even if you\'re just opening a meeting quickly." (2026-12-19, spoken)'),
 'petition-signature-public':('own','Yes. The list of signers is public.','"Yes, it is public." (2026-12-19, spoken)'),
 'advocate-files-on-any-case':('own','An advocate files on a case only when joined to it. An advocate may still file what opens a new case, may ask to join a case, and may be invited to join one.','"an advocate would need to be on the case, unless ... they want to request to join the case ... or they want to invite someone to join the case." (2026-12-19, spoken)'),
 'residency-consent-under-instant':('own','Location check-ins are the last line of verification where no outside identity system exists. A person who verifies by check-ins keeps them until the person verifies another way. After consent they run in the background and are not noticed.','"the pings are kind of the last line ... that would continue until such time as they verify with something else ... once they consent to it, it shouldn\'t really be noticeable." (2026-12-19, spoken)'),
 'voice-real-civic-act':('own','Yes. A real civic act may be done by voice alone with no screen, as a person who cannot see must be able to do it.','"I also imagine that I could do the same if I was blind, thus not needing a screen technically at all." (2026-12-19, spoken)'),
 'witness-testimony-record':('own','Testimony is recorded and kept with the record of the body that heard it: the legislative record or the court record. New work named with this answer: transcription and translation of meetings as options, with outside accounts and built-in means where possible, so notes can be given to an assistant for summaries and records.','"witness testimony should be kept. It should be recorded ... in the legislature, it goes with the legislative record ... in a court, it goes with the court testimony ... we do want to add transcription and translation as options" (2026-12-19, spoken)'),
 'juror-after-screening':('own','Build the rest of jury service.','"Yes, please do." (2026-12-19, spoken)'),
 'appeal-window-and-opinion':('own','An appeal system must exist: a closed case can be appealed. The full design (circuits, subject courts) is deferred. It needs research and a person who knows the judicial branch.','"there should be an appeal system ... that would require a lot of research and probably work with someone who has a better understanding of the third branch than I do." (2026-12-19, spoken)'),
 'legislature-answers-order':('own','A legislature also has the power to strike or override an executive order.','"No, I\'d say a legislature should have that power too." (2026-12-19, spoken)'),
 'bill-readings':('own','Add readings to the flow of a bill. Those who run a meeting may skip a step, and members may move to waive a reading.','"add that ... the speakers or the powers that be running a meeting ... can move past steps or skip steps, or people could move to have their readings waived" (2026-12-19, spoken)'),
 'first-start-who-may-begin':('own','No action now. The first device to reach the setup wins. A fault is handled if one is seen.','"one eventually reaches it first, and the first one to the thing wins ... doesn\'t really need action at this time." (2026-12-19, spoken)'),
 'referendum-non-voter':('own','No. A non-vote is neither yes nor no. It is not counted.','"A non-vote is a non-vote. It is neither a yes nor no." (2026-12-19, spoken)'),
 'emergency-renewal-window':('own','The window is removed: emergency powers may be renewed at any time while in force, unless the constitution text says otherwise. A value of this kind belongs in the constitutional settings, not in the box configuration.','"that should be a constitutional setting ... they can be renewed at any time. I wouldn\'t say there\'s anything restricting the renewal, unless there\'s specific cosmopolitan template or fair constitution text to refute that." (2026-12-19, spoken)'),
 'referendum-residency-level':('own',"A resident of any place inside the referendum's place may vote.",'"you can vote in any referendum to which you are part of that chain." (2026-12-19, spoken)'),
 'org-board-ten-seats':('own','One at-large ranked proportional race for each side of the board, whatever the number of seats, with the same open period as a legislature election. Two sides give two races.','"one at-large race for whatever the side ... it\'s an STV race ... with the same open period for elections, just like legislature elections." (2026-12-19, spoken)'),
 'member-wins-second-seat':('own','The first seat ends at the moment the member wins the special seat.','"a sitting member would lose their other seat the moment they win the special seat." (2026-12-19, spoken)'),
 'two-proposals-one-office':('own','Both proposals may stand. The second fails at the point where it would break the unique identifier, with an error that says so. The proposer then changes the name or other identifier.','"the moment the second one attempts to pass, there would be some sort of error where they\'d have to change the name or something." (2026-12-19, spoken)'),
 'org-race-needs-residency':('own','No. A board race of an organization needs no residency. An organization may set such a rule for itself in later work.','"Members of boards and organizations are not geographically tied unless they have that setting in their own rules somewhere" (2026-12-19, spoken)'),
 'org-endorses-unchecked':('own','Any person or organization may endorse any candidate, and any policy, at any time. The election board does not decide who may run.','"the election board doesn\'t get to decide who can vote or run for office ... Any person or any organization can endorse any candidate at any time and any policy at any time." (2026-12-19, spoken)'),
 'agreement-change-accept':('own','Keep it. Nothing binds until all parties have signed again after a change.','"keep it. Nothing binds until all parties decide again. Anytime there\'s a change, we must make sure that everyone has consented to the change." (2026-12-19, spoken)'),
 'endorsement-withdraw-late':('own','An endorsement may be withdrawn at any time.','"anyone can withdraw their endorsements of someone at any time, just like they can make them at any time." (2026-12-19, spoken)'),
 'acquittal-appeal':('own','An acquittal can be appealed. Double jeopardy limits what an appeal may impose. Whether the code holds that limit or the people in the roles do is not decided. Desk: the appeal form stays as it is and the case page text is corrected.','"The rules of double jeopardy apply. So you can appeal ... But the consequences that could be applied on appeal are different. But I don\'t know if that\'s really a code thing" (2026-12-19, spoken)'),
 'end-box-link':('own','An owner may withdraw a box from the mesh at any time. The box then loses the authority it held through the link. There is a transition, as when a computer leaves a domain.','"anyone can self-remove from the node network if they so desire ... they are losing that authority ... There would just need to be a transition. Just like ... join an Active Directory domain and then leave a domain" (2026-12-19, spoken)'),
 'spoken-ballot-readback':('own','Yes. A choice may be read back aloud, because some people cannot read a screen.','"Yes, of course, because we have to deal with people who can\'t read screens." (2026-12-19, spoken)'),
 'training-gate-doubtful-forms':('own','No ruling given: he did not see the point of the question. The desk default stands: the three forms stay open to all who file them, with no training gate.','"I don\'t know what exactly you\'re trying to get at with that last one." (2026-12-19, spoken)'),
 'practice-sample-training':('own',"The gate has one purpose: a person who is about to take a civic role learns the tools, confirms it by the questions, and is then unlocked. Practice is that learning. Desk reading, a technical choice under this purpose: practice may read the gate and may never enforce it; the test's list of readers gains the practice world.",'"the only thing I wanted to gate was that we made sure that the person who was about to assume a new civic role understood how to use the tools and then could confirm their knowledge of that. And then with that confirmation, they are then unlocked ... It\'s not that complicated." (2026-12-19, spoken)'),
 'flow-founding-text':('own','Yes, where there is a reason for it. The founding text may be shown beside a step where it supports that step. It is not shown everywhere. The text has gaps that the build found and ruled on (open ballots, polymorphic voting, district drawing), so the code and the rulings stay the authority.','"there\'s a whole lot of gaps in the constitutional text that were found when trying to build the simulated government ... I wouldn\'t worry too much about it ... you could include it where there\'s justification for it. Yeah, that\'s fine." (2026-12-19, spoken)'),
 # Operator answers of the evening of 2026-12-19, given in chat.
 'self-endorsement':('own','A person can endorse themselves. The refusal is removed (row W-0978).','"A person can endorse themselves. Why not?" (2026-12-19, typed)'),
 'double-jeopardy-claim':('own','A person can claim to the court that double jeopardy is breached, like a petition on the case. The defense normally files it. The mechanism is to be built (row W-0979).','"there could be a mechanism where someone could claim that double jeopardy is breached for this reason, and then that could be activated like a petition to the court kind of thing ... I imagine the defense would be the one to normally do that, and so that mechanism would need to exist." (2026-12-19, typed)'),
 'panel-odd':('own','A panel is never even. He was not sure of the numbers and pointed to the founding text. The code: a panel is always odd and at least 3 (3 for minor and moderate cases, 5 for serious cases, the whole court made odd for major constitutional questions), and every judge of the panel must vote. The founding text: "The number of Judges sat to a case should be at least three (3), Odd in number, and scale with the severity". So the smallest panel is 3, not 1. The rule of at least 5 judges is for a court, not for a panel. A test over every way a panel forms and changes is row W-0980.','"it should never be even, I believe. I believe it\'s always 1, 3, 5, 7. Like, I think there\'s something in there about it being odd in number. I\'m not sure." (2026-12-19, typed)'),
 'jury-not-agree':('own','A jury that does not agree is handled by the judge with the judge tools: the judge chooses how to go on (row W-0981).','"I think that would be part of the judge tools about how they wish to approach that." (2026-12-19, typed)'),
 'appeal-time-limit':('own','The time to appeal is a setting in the appeal rules, not a fixed number in the app (row W-0982).','"the appeals rules would be something to have a setting about instead of an arbitrary number." (2026-12-19, typed)'),
 'why-notes-default':('own','Off by default is fine.','"that\'s fine if that wants to be off, I guess." (2026-12-19, typed)'),
 'voice-shared-display':('own','With a working voice print a vote on a shared display may be confirmed by voice alone. Without it an elevated act needs more than a voice, and the screen is the fallback. Research rows: W-0976 (telling voices apart at low compute cost) and W-0977 (a second biometric option).','"If we get voice print working, then it can do it just by that alone. But without voice print, I understand how there might be elevated things." (2026-12-19, typed)'),
 'assistant-opens-ballot':('own','A ballot or endorsement page exists for the person whether or not the assistant is used. The assistant opens that same page when the person means to vote, endorse or approve, and every screen has the context for voice commands (rows W-0962 and W-0973).','"there should be an interface for your ballot anyway. So I imagine the assistant would just be able to bring up your ballot ... I would hope it exists and it\'s integrated and the assistant knows to call it when you mean that." and "making sure that all the screens have the context for voice command." (2026-12-19, typed)'),
 'mesh-leave-during-election':('own','No wait. Community records copy to the mesh at once, so a box that leaves or dies changes nothing for the election.','"Shouldn\'t make a difference because any action taken on a community for a community node operation on someone\'s node should sync to the mesh as instantly as humanly possible and be recorded so that even if the node were to explode, it wouldn\'t be a problem." (2026-12-19, spoken, night)'),
 'mesh-handback-unreachable':('own','A resync with re-authentication, as when trust in a domain relationship is lost. A wait period is a mesh-level setting of the node operators; a standing government of the community can override it.','"it\'s just like any other relationship where you lose trust in the domain relationship ... there are procedures for this, for having to like re-authenticate to like sync everything back up ... If you\'re asking for a wait period, sure, set something that seems reasonable. And then that\'s also a setting that the mesh would have to agree on ... controlled by the node operators writ large, but can be overridden by the standing governments in those communities." (2026-12-19, spoken, night)'),
 'emergency-renewal-total':('own','A renewal reaches at most 90 days into the future from the day of the vote. No other limit.','"You can only renew up to 90 days into the future. So if you\'re 15 days in, you can renew it for another 15 days, which would take you up to 90 days from that point." (2026-12-19, spoken, night)'),
 'order-override-meaning':('own','Override is the same procedure as strike. Nothing more to build.','"No, I was just saying it a different way. It\'s the same type of procedure." (2026-12-19, spoken, night)'),
 'order-strike-during-review':('own',"Whoever acts first, acts. The case may become moot; what the court then does is the court's question.",'"there are cases where things become moot. So yeah, if someone gets to it first, they get to it first ... That\'s the judicial question. That\'s not for me." (2026-12-19, spoken, night)'),
 'speaker-early-close':('own','Either the Speaker or a vote of the legislature may end or move an open vote. A legislature may vote to change that power.','"I think a speaker could have that power. I also think that could be a vote of the legislature. I would say that we would start by making it an either power ... And then if a legislature would like to vote to alter that power, they may do so." (2026-12-19, spoken, night)'),
 'vote-closing-committee-board':('own','Every vote of every body has an eventual end, committee and board votes included.','"closing times would be built into votes generally ... you have to eventually end the vote at some point. You have to like say, this is when the non-votes have decided not to vote." (2026-12-19, spoken, night)'),
 'committee-no-chair':('own','A quorum of the members can meet. The next member in rank order is the chair for the day. Vacancies follow the procedures of the founding text.','"If there is a quoruming number of members present, they should be able to meet ... the one in the rank order for this, the chair for the day or whatever would make that happen." (2026-12-19, spoken, night)'),
 'waiting-question-timer':('own','A question stays on the pile for a set number of days. A significant minority of members can require that it be put. Otherwise it expires. The referee may queue by priority and consolidate similar questions.','"it can remain on the pile for so many days ... some small group of people who represent a significant minority can ask the question be asked anyway ... Otherwise ... it could expire, or questions could be asked in a priority queue anyway, or they could be consolidated." (2026-12-19, spoken, night)'),
 'bill-readings-block':('own','Keep it as built. It may be simplified later.','"I don\'t care. That seems like a minutia thing. I would say keep it. This might be simplified later." (2026-12-19, spoken, night)'),
 'replacement-term':('own','The replacement serves the rest of the term, never a new full term. Uniform for judges, governors and boards. A partial term counts toward a term limit only when more than half of a regular term was served.','"No, the term should go to the end of the expiration. They do not get a full new term ... the rest of the term is what holds. That has to be uniform. What counts as a term would be, I\'d say, more than half the length of a term." (2026-12-19, spoken, night)'),
 'shareholder-board-race':('own','Holding shares is membership in a share organization. No work role and no residency are needed; location is not relevant.','"if it\'s a share-based company, by way of owning shares, they\'re a member in their shares ... they don\'t need to work for it ... Their physical location when it comes to organizational stuff is not actually relevant." (2026-12-19, spoken, night)'),
 'office-training-second-visit':('own','Correct as built. The acts stay locked until the training is done, and the training continues where the person stopped.','"Correct, yeah ... it\'ll pick up where they left off until they finish it, and then they will be able to continue to do what they need to do." (2026-12-19, spoken, night)'),
 'voice-mark-public':('own','Yes. Each record keeps and shows how it was confirmed: the level of authentication used.','"what levels of authentication were used at the time of record. So like voice print, thumbprint, eye scan, some biometric unknown. Yeah, sure. That\'s fine." (2026-12-19, spoken, night)'),
 'box-settings-constitutional':('own','All four are constitutional questions. Institutions start at once and scale with the real population; branches come online at population breakpoints (to research). The demo mode that shortens election periods is removed. Instant residency holds where residency is verified. Demo data shows only inside the tours; every built flow gets a voice and text tour, lined up end to end.','"the institutions should start immediately ... the scale of that institution should match the real world population ... it should always scale with the population and come online automatically as the number of literal users in that community increases." "we can get rid of the demo mode that shortens the election periods." "I would say all of these are constitutional questions." "I expect you to have all those tours lined up end to end. And you can literally voice walk me through with text on the screen every single aspect of every single flow that is built when we\'re saying we\'re ready ... that\'s where the demo data will be active. Outside of that, there wouldn\'t be demo to show. It would just be live." (2026-12-19, spoken, night)'),
 'appeal-period-shortest':('own','Desk sets a sensible value: the default stays no limit; the shortest period a legislature can set is 7 days.','"I\'m not going to say what is the shortest or longest, but just set something sensible ... These are constitutional questions. These are beyond me." (2026-12-19, spoken, night)'),
 'hung-jury-retrial':('own','Case by case. The judges have the option and the appellate courts settle it. No rule is built.','"that\'s going to be on a case-by-case basis ... the judges will have to have the option, and then they will have to go through that system of appellate." (2026-12-19, spoken, night)'),
 'juror-no-vote':('own','Desk choice: the three orders of the judge also cover a juror who does not vote.','"Again, it\'s case by case how that\'s going to go down. Make your best judgment recommendation on that one." (2026-12-19, spoken, night)'),
 'jeopardy-claim-when':('own','Desk choice: a claim may be filed at any time before the case closes. No outcome is fixed in code; the panel decides.','"go with your recommendation on those ones ... It depends on the circumstance. Don\'t build with that in mind." (2026-12-19, spoken, night)'),
 'barred-appeal-record':('own','Desk choice: the first case shows that the verdict stands.','"the ones dealing with the core cases 17, 18, 19, 20. That\'s desk recommendation." (2026-12-19, spoken, night)'),
 'petition-signer-order':('own','Any order. Tables sort by any column, here and everywhere.','"who cares? ... do people not sort by other columns generally? I mean, is that not how tables work?" (2026-12-19, spoken, night)'),
 'public-transcript-off':('own','The presiding person cannot turn off the transcript of a public body, unless the body gave that power, and then the reason is entered in the record. Private and organization rooms set their own rule.','"there would have to be a reason for why it was turned off, and that would have to be entered in the record ... I don\'t even think that should be removable, except if empowered by the legislature or whatever the public body is ... for private and organizational, again, it\'s just whatever they decide to do." (2026-12-19, spoken, night)'),
 'transcript-shared-device':('own','Accept for now. Deduplication and voice recognition come later, with voice print.','"you\'ll have to have some deduplication stuff, I guess ... we\'ll just accept it as for now." (2026-12-19, spoken, night)'),
 'transcript-outside-service':('own',"Each level chooses its own means: the community chooses the community's service, a household its own, a person their own. A private room may use an outside service if it chooses.",'"the community chooses the community translation mechanisms. The households choose their household translation mechanisms ... their own internal services or external services if they choose ... someone\'s like, oh, I want to translate all incoming texts for me. I mean, that\'s up to them." (2026-12-19, spoken, night)'),
 'mesh-ballot-copy-hour':('own','A ballot goes to the other boxes at once, sealed. The copies of one batch need one common key to open. That key goes out when the batch holds a set number of ballots (example 20) or after one hour, whichever is first. The fact that a person voted goes at once, so the people of a lost batch can be found and asked to vote again; asking a person again is the last resort. If a sealed copy at once is not possible with secrecy, the batch of 20 or one hour stands.','"batching with an instant sync if possible. Otherwise, something that allows us to know who voted so we can go back to those people ... all of them are missing some common piece of information that they all depend on to unlock ... you\'re just getting the one key at the end of a batch or at the end of the hour" (2026-12-20, spoken)'),
 'mesh-copy-holder-can-read':('own','Public community records copy to every box, open. For the private records of a person or an organization, the owner chooses to keep them sealed or not, and the box that receives chooses what it accepts: sealed records it cannot open, records it could open, or public records only. This is part of the permission system. A warrant key is a matter for a jurisdiction, not for him.','"a user should be able to choose if they wish to keep it on a box encrypted or unencrypted, and a receiver should have the option to say if they will accept encrypted stuff they can\'t see or encrypted stuff they could open ... or ... public only ... a negotiation between the two sides" (2026-12-20, spoken)'),
 'residency-who-verifies':('own','Residency is instant where a person declares their address, for now. Nobody verifies yet. The 30 days and the identity check come back when outside identity services of a jurisdiction are connected.','"we\'re just going to assume instant residency wherever people declare their address ... once we have the external connections to identity services ... then we can start ... as long as it\'s instant for now." (2026-12-20, spoken)'),
 'chamber-size-few-residents':('own','Desk reading: the maps made from the real-world population stay; they are the ideal maps and the founding maps. A place whose government is not active shows them as a simulation. The number of people on the mesh in a place is a separate number, shown beside the map population. A government that forms gets its tools as it needs them: when its people reach a number that needs more seats, districts or a panel, the place is told, a suggested founding map from the real-world map and the declared homes is shown, and the place accepts it or makes its own through an election board.','"we\'re going to show the populations of everything as the data shows it now ... on mesh population of that location, that would be a separate number ... these are the ideal maps ... and the founding maps ... your population is of such a number that you should have 10 representatives ... Here is the suggested district." (2026-12-20, spoken)'),
 'real-database-tests-flows':('yes-always','Yes, on all five boxes. Time rule: a box that takes more than double the average of the others is a problem; past about an hour and a half, look for signs of motion (progress that can be seen); do not wait where no progress shows.','"you can test on all of the boxes ... if a box is more than double the average of the 5, then we got a problem ... I don\'t mind waiting for a reason, but I don\'t want to wait if there\'s no progress" (2026-12-20, spoken)'),
 'map-bundle-host':('own','Every box that can hold the map data serves it itself. A box that lacks a resource takes it from the nearest box in the mesh that serves it. Outside map libraries are a fallback the node operator can turn on. The same rule holds for every resource, not only map data (a video on a drive of Voyager plays on Discovery from Voyager).','"all of these boxes can serve the map data locally, so therefore they should just serve the map data locally ... if it can\'t, it should look for something as local as possible in the mesh ... externally accessible, which should be enableable fallbacks in the node operator settings ... that\'s not only for map data, that\'s for all of it." (2026-12-20, spoken)'),
 'membership-nine-functions':('own','New rows are allowed for these. What the desk can build without him goes at the end of wave W. What needs him or an outside account goes after wave X.','"You are welcome to put those things after wave X ... Unless it\'s something that you can actually build without me. Then you can put it at the end of W" (2026-12-20, spoken)'),
 'site-operations-four-functions':('own','Desk reading: his rule for new work of this kind, given in the same answer, covers these four: buildable without him at the end of wave W, the rest after wave X.','"Anything new that you want to add has to happen at wave X when it comes to this kind of stuff. Unless it\'s something that you can actually build without me." (2026-12-20, spoken)'),
 'audience-mail-files-room-messages':('own','Room messages follow the standard rules of messaging: the admins of a room set who sees the history (the earlier history, or only from the time a person joined), and the room decides who its admins are (everybody, one person, or a few). This holds in the whole messaging system: the Matrix rooms, live chat and live rooms. A person who opens their own mail or file while others are in the room chose that. Desk reading for the part he did not name: mail stays with its owner and a file stays with its household or organization.','"standard messaging rules apply ... different choices about if you want to see like prior history or this history going forward or not. And the rules about who gets to set that setting are decided by the admin, and some rooms have decisions where everyone\'s an admin, and some rooms decide where only one person\'s an admin ... all of those systems should be existing in the entire messaging system: matrix protocol, live chat, live rooms" (2026-12-20, spoken)'),
 'ballot-batch-of-one':('as-built','Keep it as built. At one hour the batch goes, also with one ballot.','"keep as built. The ballot is the ballot. It\'s gonna send what it\'s gonna send." (2026-12-20, spoken)'),
 'zero-panel-seats-serving-members':('next-election','The seats of the serving panel members end at the next general election of the chamber. Until then they serve.','"I would imagine they would serve out until their next election ... I would say their seats end at the next general election" (2026-12-20, spoken)'),
 'go-live-by-voice-confirm':('confirm','After "go live" the assistant asks the person to confirm which accounts go live, then starts.','"That is a confirm which accounts you would like to go live on" (2026-12-20, spoken)'),
 'merge-start-pages':('merge-all','Merge the pairs. Where two pages do the same things, compare their features and make one page. Make it more simple.','"Yes, please merge ... If things are doing the same things, cross-reference their features, merge them together. Please make it more simple." (2026-12-20, spoken)'),
 'court-map-votes':('two-thirds',"Two thirds of all serving members in each chamber adopt the map of a court's areas, the same as to create the court. The built ordinary majority changes to this.",'Option picked, no note. (2026-12-23, answers block)'),
 'court-map-effect':('later','The map is a public record now. What else it does is decided when real courts use it.','Option picked, no note. (2026-12-23, answers block)'),
 'coalition-civic-data':('A','The zip code lookup and the real officeholders stay out of Statecraft. Link to the place pages. No map data changes. His note says what the Coalition lookup is: a list of offices to reach out to, designed to work with the supplier of the USB drives.','"that is a list of potential offices to reach out to it was designed to interface with who we order USB drives from" (2026-12-23, answers block)'),
 'wake-word-model-file':('repo','The trained file for the wake word goes into the public code, so every box has the word at once.','"I would imagine this is a common thing people on the internet have done considering Amazon has it and it\'s in star grek" (2026-12-23, answers block)'),
 'call-starts-with-microphone':('on','The microphone is on at once for a call, as built.','Option picked, no note. (2026-12-23, answers block)'),
 'desk-tool-on-locked-screen':('a',"The install turns the one lock rule off only while the desk tool's port is set on the box, and on again when the port is removed.",'Option picked, no note. (2026-12-23, answers block)'),
 'owner-with-no-password-confirms':('as-built','An owner with no password confirms Update, Roll back and Security with the command on the box, as built.','Option picked, no note. (2026-12-23, answers block)'),
}
for _q in QUESTIONS:
    a = _ANS.get(_q['id'])
    if a:
        k, txt, note = a
        _q['status'] = 'resolved'
        _q['detail'] = 'RULED = %s. %s%s · %s' % (k, txt, (' [operator: '+note+']') if note else '', _q['detail'])
        _q.pop('options', None)


# ---------------------------------------------------------------------------
# work.json load and validation
# ---------------------------------------------------------------------------
ACTIONABLE = ('open', 'blocked', 'awaiting_go', 'deferred')
# What an open row waits on. One real outside part, or none (desk or build work).
BLOCKERS = ('none', 'second_node', 'provider_account', 'device', 'operator_run')
# Operator order 2026-12-20: a row whose remaining part is only a look by the operator at a thing the
# desk built is a quality check. It carries wave 'QA', shows on the QA tab, and is not open work.
QA_WAVE = 'QA'
# The groups of the "For you" tab, in the order of ease for the operator (row field `op_group`).
OP_GROUPS = [['first', 'First: the live room'], ['chair', 'From your chair'],
             ['signin', 'Needs a sign-in at a provider'], ['getup', 'Needs you to get up'], ['later', 'Later']]
DEFAULT_BOX = 'http://192.168.1.210:8080'


def is_open_work(it):
    """An open row of the list of work. A quality check (wave QA) is not open work."""
    return it.get('status') in ACTIONABLE and it.get('wave') != QA_WAVE


def check_work(work):
    """Return a list of fault strings. Empty list means valid."""
    faults = []
    items = work.get('items', [])
    ids = [it.get('id') for it in items]
    seen = set()
    dup = set()
    for i in ids:
        if i in seen:
            dup.add(i)
        seen.add(i)
    if dup:
        faults.append('duplicate ids: ' + ', '.join(sorted(str(x) for x in dup)))
    phase_ids = {p.get('id') for p in work.get('phases', [])}
    order_seen = {}
    for it in items:
        if it.get('phase') not in phase_ids:
            faults.append('%s: unknown phase %r' % (it.get('id'), it.get('phase')))
        st = it.get('status')
        if st in ACTIONABLE:
            o = it.get('order')
            if not isinstance(o, int):
                faults.append('%s: open item has no integer order' % it.get('id'))
            else:
                if o in order_seen:
                    faults.append('duplicate order %s among open items (%s, %s)' % (o, order_seen[o], it.get('id')))
                order_seen[o] = it.get('id')
            if not (it.get('done_when') or '').strip():
                faults.append('%s: open item has no done_when' % it.get('id'))
            if it.get('blocker') not in BLOCKERS:
                faults.append('%s: open item has blocker %r; use one of %s'
                              % (it.get('id'), it.get('blocker'), ', '.join(BLOCKERS)))
    idset = set(ids)
    status_of = {it.get('id'): it.get('status') for it in items}
    for it in items:
        for d in it.get('depends_on', []):
            if d not in idset:
                faults.append('%s: depends_on %s does not resolve' % (it.get('id'), d))
            elif it.get('status') in ACTIONABLE and status_of.get(d) == 'moot':
                faults.append('%s: open item depends on moot row %s' % (it.get('id'), d))
    # The grand plan: every stage names known fleet phases, every fleet phase names a
    # known stage, and every lane of a fleet has at least one row that exists.
    stages = work.get('stages', [])
    stage_ids = {s.get('id') for s in stages}
    for s in stages:
        for fid in s.get('fleets', []):
            if fid not in phase_ids:
                faults.append('stage %s: fleet %s is not a phase' % (s.get('id'), fid))
    for p in work.get('phases', []):
        if 'stage' in p and p.get('stage') not in stage_ids:
            faults.append('phase %s: unknown stage %r' % (p.get('id'), p.get('stage')))
        for ln in p.get('lanes', []):
            rows = ln.get('rows', [])
            if not rows:
                faults.append('phase %s lane %s has no row' % (p.get('id'), ln.get('n')))
            for r in rows:
                if r not in idset:
                    faults.append('phase %s lane %s: row %s does not resolve' % (p.get('id'), ln.get('n'), r))
    # The page maps over these fields; a string there throws before any row renders
    # (2026-09-15: three desk-created items carried evidence as a string, Work tab empty).
    for it in items:
        for key in ('evidence', 'depends_on', 'sources', 'history'):
            if not isinstance(it.get(key), list):
                faults.append('%s: %s must be a list' % (it.get('id'), key))
    return faults


def check_questions(questions=None, answers=None, html=None):
    """Return a list of fault strings for the question list. Empty list means valid.

    The Questions tab shows a question in exactly two cases: status 'open' (the
    default view, with its options to pick from) or status 'resolved' (behind
    "Show resolved"). A question in any other state is on no view, so the
    operator never sees it. This check holds every question to one of the two:

      answered   the id is in _ANS, so the fold above made it 'resolved' with
                 the ruling in its detail and no options; or it was written
                 'resolved' with the ruling already in its detail.
      open       status 'open', a lane, and two or more options with a key and
                 a text, which is what the page draws and exports.

    An answer in _ANS for an id that is no question is also a fault (a ruling
    that the page shows nowhere). With html given, each question id must be in
    the page data and the page stamp must give the same open count.

    The literal "status":"open" on a question that _ANS answers is history and
    is left as written; the fold decides what the page shows.
    """
    questions = QUESTIONS if questions is None else questions
    answers = _ANS if answers is None else answers
    faults = []
    seen = set()
    for x in questions:
        qid = x.get('id')
        if not qid:
            faults.append('a question has no id: %r' % (x.get('q') or '')[:60])
            continue
        if qid in seen:
            faults.append('question %s: duplicate id' % qid)
        seen.add(qid)
        st = x.get('status')
        if not (x.get('q') or '').strip():
            faults.append('question %s: no question text' % qid)
        if qid in answers:
            if st != 'resolved':
                faults.append('question %s: answered in _ANS but status is %r' % (qid, st))
            if not str(x.get('detail') or '').startswith('RULED = '):
                faults.append('question %s: answered in _ANS but the ruling is not in its detail' % qid)
            if x.get('options'):
                faults.append('question %s: answered in _ANS but still carries options' % qid)
        elif st == 'resolved':
            if not (x.get('detail') or '').strip():
                faults.append('question %s: resolved with no ruling text' % qid)
        elif st == 'open':
            opts = x.get('options')
            if not isinstance(opts, list) or len(opts) < 2:
                faults.append('question %s: open with fewer than two options' % qid)
            else:
                keys = [o.get('k') for o in opts if isinstance(o, dict)]
                if len(keys) != len(opts) or any(not k for k in keys) or len(set(keys)) != len(keys):
                    faults.append('question %s: open with a missing or repeated option key' % qid)
                if any(not (o.get('t') or '').strip() for o in opts if isinstance(o, dict)):
                    faults.append('question %s: open with an option that has no text' % qid)
            if x.get('lane') in (None, ''):
                faults.append('question %s: open with no lane' % qid)
        else:
            faults.append('question %s: status %r is neither answered nor open, so the page shows it nowhere' % (qid, st))
    for qid in answers:
        if qid not in seen:
            faults.append('_ANS %s: answer for a question that does not exist' % qid)
    if html is not None:
        for x in questions:
            if x.get('id') and ('"id":%s' % json.dumps(x['id'])) not in html:
                faults.append('question %s: not in the page data' % x['id'])
        nopen = len([x for x in questions if x.get('status') == 'open'])
        if ('%d open questions' % nopen) not in html:
            faults.append('the page stamp does not show %d open questions' % nopen)
    return faults


def load_work():
    return json.load(open(os.path.join(_HERE, 'work.json'), encoding='utf-8'))


# NEEDS YOU: needs.json holds, for each open row that waits for the operator, the group
# (account, device, other), the specific thing, and the step he does. The fleets below are the
# ones that have not started; every other fleet has built code. Move a fleet out of this list
# when its work starts.
FUTURE_FLEETS = ['F17', 'F21', 'F22', 'F23', 'F24', 'F25', 'F26', 'F27']


# The accounts sheet (operator order 2026-12-18): the exact items he collects for each outside account,
# the help page of the provider, and the page of the box where he enters them himself.
ACCOUNT_SHEET = json.loads(r'''[
 {
  "n": "1. Your own account on Voyager",
  "why": "You become the owner of the box. Every other item is entered under this account.",
  "items": [
   "Your name",
   "Your e-mail address",
   "A password that your password manager makes and keeps"
  ],
  "get": [],
  "enter": "http://192.168.1.210:8080/register",
  "note": "Tell the desk when it is made. The desk then gives it the owner rights."
 },
 {
  "n": "2. Cloudflare tunnel for statecraft.jdsileo.com (household Cloudflare account)",
  "why": "Voyager gets its web name. Outside sign-ins and the phone away from home need it.",
  "items": [
   "Tunnel token: one long text that the Cloudflare page shows after you create the tunnel"
  ],
  "how": [
   "In Cloudflare Zero Trust open Networks, then Tunnels, then Create a tunnel, type Cloudflared.",
   "Name it statecraft.",
   "Add a public hostname: statecraft.jdsileo.com. Service type HTTP, address nginx:80.",
   "Copy the token. Do not run the install command that the page shows."
  ],
  "get": [
   [
    "Cloudflare help: create a tunnel in the dashboard",
    "https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/"
   ]
  ],
  "enter": "http://192.168.1.210:8080/node/reach",
  "note": "The desk starts the tunnel on Voyager after you save the token."
 },
 {
  "n": "3. Cloudflare API token for jdsileo.com (household Cloudflare account)",
  "why": "The box reads the domain and writes its name records.",
  "items": [
   "API token, made from the template Edit zone DNS, limited to the zone jdsileo.com",
   "The domain name: jdsileo.com"
  ],
  "get": [
   [
    "Cloudflare help: create an API token",
    "https://developers.cloudflare.com/fundamentals/api/get-started/create-token/"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/cloudflare/setup",
  "note": "Card: Cloudflare. If a permission is missing, the Test button on the card names it."
 },
 {
  "n": "4. Google sign-in (your existing app)",
  "why": "Calendar, contacts and the Gmail inbox, read only.",
  "items": [
   "Client ID of the OAuth client",
   "Client secret of the OAuth client"
  ],
  "how": [
   "Open the OAuth client of the existing app in the Google Cloud console.",
   "Add this authorized redirect URI: https://statecraft.jdsileo.com/connections/services/google/oauth/callback",
   "Make sure these are enabled for the project: Google Calendar API, People API, Gmail API."
  ],
  "get": [
   [
    "Google Cloud console: Credentials",
    "https://console.cloud.google.com/apis/credentials"
   ],
   [
    "Google help: setting up OAuth 2.0",
    "https://support.google.com/cloud/answer/6158849"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/google/setup",
  "note": "Card: Google account. Needs item 2 first. Permissions asked: calendar read, contacts read, Gmail read."
 },
 {
  "n": "5. Microsoft sign-in (an app registration)",
  "why": "Microsoft 365 or Outlook calendar, contacts and inbox, read only.",
  "items": [
   "Application (client) ID",
   "Directory (tenant) ID, or leave empty for any Microsoft account",
   "Client secret value (optional; leave empty for a public client)"
  ],
  "how": [
   "In the app registration add a redirect URI of type Web: https://statecraft.jdsileo.com/connections/services/microsoft/oauth/callback",
   "API permissions (delegated): User.Read, Calendars.Read, Contacts.Read, Mail.Read, offline_access."
  ],
  "get": [
   [
    "Microsoft help: register an application",
    "https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-register-app"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/microsoft/setup",
  "note": "Card: Microsoft account. Needs item 2 first."
 },
 {
  "n": "6. Text messages (Twilio)",
  "why": "The assistant reads and sends texts on your Twilio number.",
  "items": [
   "Account SID",
   "Auth token",
   "Your Twilio number in the form +15555550100"
  ],
  "get": [
   [
    "Twilio console (SID and token are on the first page)",
    "https://console.twilio.com/"
   ],
   [
    "Twilio help: API keys and tokens",
    "https://www.twilio.com/docs/iam/api"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/texts/setup",
  "note": "Card: Text messages (Twilio)."
 },
 {
  "n": "7. Assistant model key (optional now)",
  "why": "Voyager already answers through the Claude program you signed in to. A key is needed only for a second model.",
  "items": [
   "Endpoint address, for example https://api.anthropic.com/v1",
   "Model name",
   "API key"
  ],
  "get": [
   [
    "Anthropic help: get an API key",
    "https://docs.anthropic.com/en/api/getting-started"
   ],
   [
    "OpenAI help: quickstart and keys",
    "https://platform.openai.com/docs/quickstart"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/model/setup",
  "note": "Card: Assistant model."
 },
 {
  "n": "8. Speech to text account (optional; work row W-0990)",
  "why": "Turns the audio of a public meeting into text when you turn its transcript on and pick this account. With no account the box uses its built-in speech to text. The audio of a private room is never sent to it.",
  "items": [
   "Endpoint, for example https://api.openai.com/v1",
   "Model name, for example whisper-1",
   "Speech service API key"
  ],
  "get": [
   [
    "OpenAI reference: the speech to text request this account must answer",
    "https://platform.openai.com/docs/api-reference/audio/createTranscription"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/speech_to_text/setup",
  "note": "Card: Speech to text account. Any service that answers in the same form can be entered."
 },
 {
  "n": "9. Translation account, DeepL (optional; work row W-0991)",
  "why": "Translates the captions and the transcript of a public meeting into the language a person picks. The text of a private room is translated only on the box.",
  "items": [
   "Address: https://api-free.deepl.com or https://api.deepl.com",
   "DeepL API key"
  ],
  "get": [
   [
    "DeepL developer documents",
    "https://developers.deepl.com/docs"
   ]
  ],
  "enter": "http://192.168.1.210:8080/connections/services/translation/setup",
  "note": "Card: Translation account (DeepL)."
 }
]''')


ACCOUNT_LATER = json.loads(r'''[
 {
  "n": "Later, not now",
  "why": "These wait for later fleets. Do not collect them yet.",
  "items": [
   "Second Cloudflare account and worldofstatecraft.org token (community names)",
   "Stripe test key (payments)",
   "A domain for node mail",
   "Amazon developer account (Alexa skill)"
  ],
  "get": [
   [
    "Stripe help: API keys",
    "https://docs.stripe.com/keys"
   ]
  ],
  "enter": "",
  "note": ""
 }
]''')
# One row for each outside service the code can connect (operator order 2026-12-18: each service on its own,
# never a lumped row). Read from resources/connectors/*.json, so the items are the fields the page asks for.
NODE_URL = 'http://192.168.1.210:8080'
PUBLIC_URL = 'https://statecraft.jdsileo.com'
CONSOLES = {
 'discord': ['Discord developer portal', 'https://discord.com/developers/applications'],
 'discord_bot': ['Discord developer portal', 'https://discord.com/developers/applications'],
 'facebook': ['Meta for Developers: your apps', 'https://developers.facebook.com/apps'],
 'instagram': ['Meta for Developers: your apps', 'https://developers.facebook.com/apps'],
 'threads': ['Meta for Developers: your apps', 'https://developers.facebook.com/apps'],
 'whatsapp': ['Meta for Developers: your apps', 'https://developers.facebook.com/apps'],
 'linkedin': ['LinkedIn developers: your apps', 'https://www.linkedin.com/developers/apps'],
 'twitch': ['Twitch developer console', 'https://dev.twitch.tv/console/apps'],
 'tiktok': ['TikTok for Developers', 'https://developers.tiktok.com/'],
 'x': ['X developer portal', 'https://developer.x.com/en/portal/dashboard'],
 'pinterest': ['Pinterest developers: your apps', 'https://developers.pinterest.com/apps/'],
 'restream': ['Restream developers: your apps', 'https://developers.restream.io/apps'],
 'youtube': ['Google Cloud console: Credentials', 'https://console.cloud.google.com/apis/credentials'],
 'bluesky': ['Bluesky: app passwords', 'https://bsky.app/settings/app-passwords'],
 'telegram': ['Telegram help: make a bot with BotFather', 'https://core.telegram.org/bots#how-do-i-create-a-bot'],
}
SERVICE_ORDER = ['youtube_key', 'twitch_key', 'facebook_key', 'rtmp', 'restream', 'youtube', 'twitch', 'facebook', 'instagram', 'threads',
                 'x', 'linkedin', 'tiktok', 'reddit', 'bluesky', 'mastodon', 'pinterest', 'discord', 'discord_hook', 'discord_bot',
                 'telegram', 'whatsapp', 'obs']


def service_rows():
    import glob
    root = os.path.normpath(os.path.join(_HERE, '..', '..', '..', '..', 'resources', 'connectors'))
    found = {}
    for f in glob.glob(os.path.join(root, '*.json')):
        t = json.load(open(f, encoding='utf-8'))
        if t.get('group') in ('social', 'messaging') or t.get('id') in SERVICE_ORDER:
            found[t['id']] = t
    ids = [i for i in SERVICE_ORDER if i in found] + sorted(i for i in found if i not in SERVICE_ORDER)
    rows = []
    for sid in ids:
        t = found[sid]
        items = [f.get('label', f['key']) + ('' if f.get('required') else ' (optional)') for f in t.get('fields', [])]
        if t.get('secret'):
            items.append(t['secret'])
        how = []
        if t.get('oauth'):
            how.append('In the app at the provider add this return address (redirect URI): ' + PUBLIC_URL + '/connections/services/' + sid + '/oauth/callback')
            sc = (t['oauth'].get('scopes') or '').replace(',', ' ').split()
            if sc:
                how.append('Permissions the app asks for: ' + ', '.join(sc))
            how.append('Enter the items on the page, then click Sign in on that page.')
        get = []
        if sid in CONSOLES:
            get.append(CONSOLES[sid])
        if t.get('docs'):
            get.append(['Provider help page', t['docs']])
        kind = 'Messaging' if t.get('group') == 'messaging' else 'Streaming and social'
        rows.append({'n': t['name'], 'why': kind + '. ' + (t.get('does') or ''), 'items': items, 'how': how, 'get': get,
                     'enter': NODE_URL + '/connections/services/' + sid + '/setup',
                     'note': 'Needs the web name (item 2) first.' if t.get('oauth') else 'Needs no web name. It can be entered now.'})
    return rows


PAYMENT_ROWS = [
 {'n': 'Stripe', 'why': 'Payments. Take card payments and recurring payments. Start with a test account.',
  'items': ['Secret key (test mode: it starts with sk_test_)', 'Webhook signing secret (it starts with whsec_), when you add a webhook'],
  'how': [], 'get': [['Stripe dashboard: test API keys', 'https://dashboard.stripe.com/test/apikeys'], ['Stripe help: API keys', 'https://docs.stripe.com/keys'], ['Stripe help: webhooks and the signing secret', 'https://docs.stripe.com/webhooks']],
  'enter': NODE_URL + '/connections/payments', 'note': 'Needs no web name for the key. A webhook needs the web name (item 2).'},
 {'n': 'PayPal', 'why': 'Payments. Take PayPal payments. Start in sandbox mode.',
  'items': ['Client ID of your PayPal app', 'Client secret of your PayPal app', 'Mode: sandbox or live'],
  'how': [], 'get': [['PayPal developer dashboard: sandbox apps', 'https://developer.paypal.com/dashboard/applications/sandbox'], ['PayPal help: REST API', 'https://developer.paypal.com/api/rest/']],
  'enter': NODE_URL + '/connections/payments', 'note': 'Needs no web name.'},
 {'n': 'Payment handles (Zelle, Cash App, Venmo, PayPal.Me, a payment link, a bank note)', 'why': 'Payments. Text that people see so they can pay you. The box never calls these services.',
  'items': ['The handle or link for each one you use'], 'how': [], 'get': [],
  'enter': NODE_URL + '/connections/payments', 'note': 'No key. Only you see a handle until you open it to others.'},
]
for _r in ACCOUNT_LATER:
    _r['items'] = [x for x in _r['items'] if not x.startswith('Stripe')]
    _r['get'] = []
ACCOUNT_SHEET = ACCOUNT_SHEET + service_rows() + PAYMENT_ROWS + ACCOUNT_LATER


def load_status():
    p = os.path.join(_HERE, 'status.json')
    if not os.path.exists(p):
        return {}
    with io.open(p, encoding='utf-8') as f:
        return json.load(f)


def fleet_of_rows(work):
    """The fleet of every row, closed rows included (a closed row has phase 'done';
    its fleet is kept by the lane lists, else by the source wave)."""
    m = {}
    for it in work.get('items', []):
        for sc in it.get('sources') or []:
            if not isinstance(sc, dict):
                continue
            wv = str(sc.get('wave') or '')
            if re.match(r'^F\d+$', wv):
                m[it['id']] = wv
    for ph in work.get('phases', []):
        for ln in ph.get('lanes') or []:
            if isinstance(ln, dict):
                for rid in ln.get('rows') or []:
                    m[rid] = ph['id']
    for it in work.get('items', []):
        if it.get('phase') and it['phase'] != 'done':
            m[it['id']] = it['phase']
    return m


def load_needs():
    path = os.path.join(_HERE, 'needs.json')
    if not os.path.exists(path):
        return {}
    return json.load(open(path, encoding='utf-8'))


TEMPLATE = r"""<meta charset="utf-8"><title>App Progress Rubric — CGA</title>
<style>
:root{--bg:#F6F6F3;--surface:#FFFFFF;--ink:#1B1E28;--muted:#5C6070;--faint:#8B8F9E;--line:rgba(27,30,40,.12);--line-strong:rgba(27,30,40,.22);--accent:#3B4A8C;--accent-soft:rgba(59,74,140,.08);--good:#1D8A47;--warn:#C98500;--bad:#C4553B;--block:#7A46B8;--good-s:rgba(29,138,71,.12);--warn-s:rgba(201,133,0,.14);--bad-s:rgba(196,85,59,.13);--block-s:rgba(122,70,184,.14);--mono:"Cascadia Code",Consolas,ui-monospace,monospace;--sans:"Segoe UI Variable Text","Segoe UI",system-ui,sans-serif;}
@media (prefers-color-scheme:dark){:root{--bg:#14161D;--surface:#1C1F29;--ink:#ECEDF2;--muted:#9BA0B0;--faint:#6E7385;--line:rgba(236,237,242,.12);--line-strong:rgba(236,237,242,.25);--accent:#8C9AD9;--accent-soft:rgba(140,154,217,.12);--good:#3FBF74;--warn:#E8A23D;--bad:#E07856;--block:#B189E0;--good-s:rgba(63,191,116,.14);--warn-s:rgba(232,162,61,.15);--bad-s:rgba(224,120,86,.15);--block-s:rgba(177,137,224,.16);}}
:root[data-theme="dark"]{--bg:#14161D;--surface:#1C1F29;--ink:#ECEDF2;--muted:#9BA0B0;--faint:#6E7385;--line:rgba(236,237,242,.12);--line-strong:rgba(236,237,242,.25);--accent:#8C9AD9;--accent-soft:rgba(140,154,217,.12);--good:#3FBF74;--warn:#E8A23D;--bad:#E07856;--block:#B189E0;--good-s:rgba(63,191,116,.14);--warn-s:rgba(232,162,61,.15);--bad-s:rgba(224,120,86,.15);--block-s:rgba(177,137,224,.16);}
:root[data-theme="light"]{--bg:#F6F6F3;--surface:#FFFFFF;--ink:#1B1E28;--muted:#5C6070;--faint:#8B8F9E;--line:rgba(27,30,40,.12);--line-strong:rgba(27,30,40,.22);--accent:#3B4A8C;--accent-soft:rgba(59,74,140,.08);--good:#1D8A47;--warn:#C98500;--bad:#C4553B;--block:#7A46B8;--good-s:rgba(29,138,71,.12);--warn-s:rgba(201,133,0,.14);--bad-s:rgba(196,85,59,.13);--block-s:rgba(122,70,184,.14);}
*{box-sizing:border-box}body{background:var(--bg);color:var(--ink);font-family:var(--sans);margin:0;line-height:1.5}
.wrap{max-width:70rem;margin:0 auto;padding:2rem 1.1rem 4rem}
.eyebrow{font-size:.72rem;letter-spacing:.14em;text-transform:uppercase;color:var(--faint);margin:0 0 .4rem}
h1{font-size:1.55rem;font-weight:600;margin:0 0 .3rem}
.stamp{font-size:.82rem;color:var(--muted);margin:0 0 1.3rem}
.stamp code{font-family:var(--mono);font-size:.78rem;background:var(--accent-soft);padding:.08em .4em;border-radius:4px}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:.7rem;margin:0 0 1rem}
.tile{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:.8rem .95rem}
.tile .lbl{font-size:.72rem;letter-spacing:.09em;text-transform:uppercase;color:var(--muted);margin:0 0 .25rem}
.tile .num{font-size:1.6rem;font-weight:650;font-variant-numeric:tabular-nums;line-height:1.1}
.tile .sub{font-size:.77rem;color:var(--faint)}
.tile .meter{display:flex;block-size:.5rem;border-radius:4px;overflow:hidden;margin-top:.45rem;background:var(--line)}
.tile .meter span{block-size:100%}
.dot{inline-size:.55rem;block-size:.55rem;border-radius:50%;display:inline-block;flex:none;vertical-align:middle}
.d-good{background:var(--good)}.d-warn{background:var(--warn)}.d-bad{background:var(--bad)}.d-block{background:var(--block)}.d-low{background:var(--faint)}
.s-good{background:var(--good)}.s-warn{background:var(--warn)}.s-bad{background:var(--bad)}.s-block{background:var(--block)}
.note{background:var(--surface);border:1px solid var(--line);border-inline-start:4px solid var(--bad);border-radius:9px;padding:.75rem .9rem;font-size:.85rem;margin:.2rem 0 1.4rem}.note b{color:var(--ink)}
.views{display:flex;gap:.35rem;border-bottom:2px solid var(--line);margin:0 0 1rem;flex-wrap:wrap}
.view-btn{padding:.5rem .8rem;font:inherit;font-size:.9rem;font-weight:600;color:var(--muted);background:none;border:0;border-bottom:2px solid transparent;margin-bottom:-2px;cursor:pointer}
.view-btn[aria-selected=true]{color:var(--ink);border-bottom-color:var(--accent)}
.view-btn:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.controls{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin:0 0 1rem}
.controls input[type=search]{flex:1 1 13rem;background:var(--surface);border:1px solid var(--line-strong);border-radius:8px;color:var(--ink);font:inherit;font-size:.88rem;padding:.42rem .7rem}
.controls input[type=search]:focus{outline:2px solid var(--accent);outline-offset:1px}
.chip{background:var(--surface);border:1px solid var(--line-strong);border-radius:999px;color:var(--muted);font:inherit;font-size:.8rem;padding:.28rem .75rem;cursor:pointer}
.chip[aria-pressed=true]{background:var(--accent);border-color:var(--accent);color:var(--bg)}
.chip:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.expanders{margin-inline-start:auto;display:flex;gap:.5rem}
.area{background:var(--surface);border:1px solid var(--line);border-radius:12px;margin:0 0 .6rem;overflow:hidden}
.area-head{display:grid;grid-template-columns:16rem 1fr 9rem 1.2rem;gap:.9rem;align-items:center;inline-size:100%;background:none;border:0;color:inherit;font:inherit;text-align:start;padding:.7rem .95rem;cursor:pointer}
.area-head:hover{background:var(--accent-soft)}.area-head:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
.area-name{font-weight:600;font-size:.93rem}
.bar{display:flex;block-size:.8rem;border-radius:5px;overflow:hidden;background:var(--line)}.bar span{block-size:100%}
.counts{font-family:var(--mono);font-size:.75rem;color:var(--muted);text-align:end;white-space:nowrap}
.chev{color:var(--faint);transition:transform .15s}.area-head[aria-expanded=true] .chev{transform:rotate(90deg)}
.rows{border-top:1px solid var(--line)}
.scr{border-top:1px solid var(--line)}.scr:first-child{border-top:0}
.scr-head{display:grid;grid-template-columns:auto 1fr auto auto auto;gap:.6rem;align-items:baseline;inline-size:100%;background:none;border:0;color:inherit;font:inherit;text-align:start;padding:.55rem .95rem .55rem 1.2rem;cursor:pointer}
.scr-head:hover{background:var(--accent-soft)}.scr-head:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
.scr-title{font-size:.88rem}.scr-file{font-family:var(--mono);font-size:.75rem;color:var(--faint);display:block;margin-top:.1rem}
.pill{font-size:.68rem;font-weight:600;letter-spacing:.03em;border-radius:999px;padding:.14em .6em;white-space:nowrap}
.p-built,.p-working,.p-done,.p-resolved{background:var(--good-s);color:var(--good)}
.p-partial,.p-next,.p-medium,.p-active{background:var(--warn-s);color:var(--warn)}
.p-absent,.p-high,.p-open{background:var(--bad-s);color:var(--bad)}
.p-blocked,.p-held{background:var(--block-s);color:var(--block)}
.p-low,.p-deferred{background:var(--accent-soft);color:var(--muted)}
.eff{font-family:var(--mono);font-size:.72rem;color:var(--faint);white-space:nowrap}
.lwbadge{font-family:var(--mono);font-size:.66rem;font-weight:700;background:var(--accent-soft);color:var(--accent);padding:.14em .45em;border-radius:4px;white-space:nowrap;letter-spacing:.02em}
.qbar{display:flex;gap:.8rem;align-items:center;margin:0 0 1rem;flex-wrap:wrap}
.qhint{font-size:.78rem;color:var(--faint);flex:1;min-width:14rem}
#qexport,#wexport{font-weight:700;color:var(--accent);border-color:var(--accent)}
.wovr{display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-start;margin-top:.8rem;padding-top:.7rem;border-top:1px dashed var(--line)}.wovr .wnotes{flex:1 1 18rem;min-height:3.2rem;font:inherit;font-size:.82rem;padding:.4rem .55rem;border:1px solid var(--line);border-radius:6px;background:var(--surface);color:var(--ink)}.wovr .wsel{font:inherit;font-size:.82rem}.wovr .qhint{flex-basis:100%}tr.wrow.chg td.c-id{font-weight:700;color:var(--accent)}
.qexport-wrap{position:relative;margin:0 0 1rem}.qexport-wrap.hidden{display:none}.qcopy{position:absolute;top:.45rem;right:.45rem;z-index:2;cursor:pointer;font:600 .72rem/1 var(--mono);padding:.35rem .6rem;border-radius:6px;background:var(--surface2,#1b1f27);color:var(--accent);border:1px solid var(--accent);opacity:.85}.qcopy:hover{opacity:1}.qcopy.ok{color:var(--good);border-color:var(--good)}.qexport{background:var(--surface);border:1px solid var(--accent);border-radius:8px;padding:.7rem .9rem;font-family:var(--mono);font-size:.76rem;white-space:pre-wrap;color:var(--ink);margin:0;padding-top:1.9rem;user-select:all}
.qcard{background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:.9rem 1rem;margin:0 0 .7rem}
.qcard.resolved{opacity:.65}
.qcard{scroll-margin-top:1rem}
.qcard.qhit{outline:3px solid var(--good);opacity:1}
.qlink{margin-inline-end:.4rem;text-decoration:none;font-weight:700}
.qnum{font-weight:700;min-width:2.2em;font-variant-numeric:tabular-nums}
.qhead{display:flex;align-items:baseline;gap:.6rem;flex-wrap:wrap}
.qtext{font-weight:600;font-size:.95rem;flex:1;min-width:12rem}
.qdetail{font-size:.82rem;color:var(--muted);margin:.4rem 0 .7rem}
.qopts{display:flex;flex-direction:column;gap:.4rem;margin:0 0 .7rem}
.qopt{display:flex;gap:.55rem;align-items:flex-start;padding:.5rem .7rem;border:1px solid var(--line);border-radius:8px;cursor:pointer;font-size:.86rem}
.qopt:hover{background:var(--accent-soft)}
.qopt.on{border-color:var(--accent);background:var(--accent-soft);box-shadow:inset 0 0 0 1px var(--accent)}
.qopt input{margin-top:.15rem;accent-color:var(--accent)}
.qk{font-family:var(--mono);font-weight:700;color:var(--accent);flex:none}
.qnotes{width:100%;min-height:2.4rem;background:var(--bg);border:1px solid var(--line-strong);border-radius:8px;color:var(--ink);font:inherit;font-size:.85rem;padding:.45rem .6rem;resize:vertical}
.qnotes:focus{outline:2px solid var(--accent);outline-offset:1px}
.wavesline{font-size:.82rem;color:var(--muted);margin:0 0 1rem;background:var(--surface);border:1px solid var(--line);border-radius:8px;padding:.6rem .9rem}
.lanecard{background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:.9rem 1rem;margin:0 0 .7rem}
.lanehd{display:flex;align-items:center;gap:.6rem;margin:0 0 .5rem;flex-wrap:wrap}
.lanenm{font-weight:650;font-size:.98rem}
.laneorder{font-size:.87rem;line-height:1.55}
.lanehist{margin-top:.6rem;font-size:.8rem}
.lanehist summary{color:var(--faint);cursor:pointer;user-select:none}
.donerow{color:var(--muted);font-size:.8rem;margin:.4rem 0;padding-inline-start:.6rem;border-inline-start:2px solid var(--line)}
.wv{font-family:var(--mono);font-size:.72rem;font-weight:700;color:var(--accent);white-space:nowrap}
.detail{padding:.35rem 1.2rem 1rem 2.15rem;font-size:.85rem;border-top:1px dashed var(--line)}
.detail dl{margin:0}.detail dt{font-size:.7rem;letter-spacing:.09em;text-transform:uppercase;color:var(--faint);margin:.7rem 0 .2rem}
.detail dt.blk{color:var(--bad)}.detail dd{margin:0}.detail ul{margin:.1rem 0 0;padding-inline-start:1.1rem}.detail li{margin:.15rem 0}
.detail p{margin:.1rem 0 0}.detail .meta{font-family:var(--mono);font-size:.76rem;color:var(--muted)}
.ok{color:var(--good)}.hidden{display:none}mark{background:var(--warn-s);color:inherit;border-radius:3px}
.foot{font-size:.76rem;color:var(--faint);margin-top:2rem;border-top:1px solid var(--line);padding-top:.8rem}
@media (max-width:46rem){.area-head{grid-template-columns:1fr 6rem 1rem;grid-template-rows:auto auto}.area-head .bar{grid-column:1/-1;grid-row:2}.scr-head{grid-template-columns:auto 1fr auto}}
.wtable{width:100%;border-collapse:collapse;font-size:.85rem}
.wtable th{text-align:start;background:var(--surface);border-bottom:2px solid var(--line-strong);padding:.45rem .5rem;cursor:pointer;white-space:nowrap;font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);position:sticky;top:0;z-index:1}
.wtable th:hover{color:var(--ink)}.wtable th .ar{color:var(--accent);font-weight:700}
.wtable td{padding:.45rem .5rem;border-bottom:1px solid var(--line);vertical-align:top}
.wtable tr.wrow{cursor:pointer}.wtable tr.wrow:hover td{background:var(--accent-soft)}
.wtable .c-order{font-family:var(--mono);color:var(--faint);text-align:end;width:2.6rem}
.wtable .c-id{font-family:var(--mono);font-size:.74rem;color:var(--accent);white-space:nowrap}
.wtable .c-title{min-width:13rem}
.srcbadge{font-family:var(--mono);font-size:.64rem;background:var(--accent-soft);color:var(--accent);padding:.1em .4em;border-radius:4px;margin-inline-end:.25rem;white-space:nowrap}
.kindb{font-family:var(--mono);font-size:.68rem;color:var(--muted)}
.drow>td{background:var(--bg);padding:.2rem 1rem 1rem 1rem}
.p-awaiting_go{background:var(--warn-s);color:var(--warn)}
.p-moot{background:var(--accent-soft);color:var(--muted)}
.flab{font-size:.8rem;color:var(--muted);display:inline-flex;gap:.3rem;align-items:center}
.flab select{background:var(--surface);border:1px solid var(--line-strong);border-radius:8px;color:var(--ink);font:inherit;font-size:.82rem;padding:.3rem .5rem}
.wgrp-h{font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;color:var(--faint);padding:.4rem .95rem;background:var(--accent-soft);border-top:1px solid var(--line)}
.tblwrap{overflow-x:auto;background:var(--surface);border:1px solid var(--line);border-radius:12px}
.stage-h{font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);margin:1.1rem 0 .4rem}
.lane{padding:.55rem .95rem;border-top:1px solid var(--line)}
.lane-t{font-weight:600}
.lane-r{display:flex;gap:.5rem;align-items:baseline;flex-wrap:wrap;padding:.15rem 0 0 1.2rem;font-size:.9rem}
.lane-need{padding:.55rem .95rem;border-top:1px solid var(--line);color:var(--muted);font-size:.9rem}
</style>
<div class="wrap">
<p class="eyebrow">Fair Constitution App · Consolidated Work</p>
<h1>One list of work. One list of questions.</h1>
<p style="margin:.2rem 0 .8rem">Pages kept with this list: <a href="rubric/setup_flow">Fresh node setup flow</a> · <a href="rubric/walk_list">Defiant walk list</a> · <a href="rubric/grand_plan">Grand plan</a></p>
<p class="stamp">%%STAMP%% · click a column to sort · click a row for the detail · done and moot are hidden until you toggle them</p>
<div class="tiles" id="tiles"></div>
<div class="note" style="border-inline-start-color:var(--good)"><b>One file to pay attention to.</b> The Work tab is the whole list in one sortable table. Open items carry the order of operations, which is what the desk does next: first the fleets whose open rows need nothing from the operator, then the other fleets; inside a fleet the rows that need nothing come first. The blocker column names the outside part a row waits on: a second node, a provider account, a device or an operator run. The Plan tab shows the grand plan: the stages in order, the fleets of each stage, the lanes of each fleet and the rows that cover each lane. The Open Questions tab is the operator's decision channel, unchanged. The Archive tab holds every done and moot item, grouped by its original list and wave. Source of the rows is <code>work.json</code>.</div>
<div class="views" role="tablist">
  <button class="view-btn" role="tab" data-v="status" aria-selected="true">Status</button>
  <button class="view-btn" role="tab" data-v="foryou" aria-selected="false">For you</button>
  <button class="view-btn" role="tab" data-v="work" aria-selected="false">Work</button>
  <button class="view-btn" role="tab" data-v="plan" aria-selected="false">Plan</button>
  <button class="view-btn" role="tab" data-v="questions" aria-selected="false">Open Questions</button>
  <button class="view-btn" role="tab" data-v="need_account" aria-selected="false">Needs you: accounts</button>
  <button class="view-btn" role="tab" data-v="qa" aria-selected="false">QA</button>
  <button class="view-btn" role="tab" data-v="archive" aria-selected="false">Archive</button>
</div>
<div class="controls">
  <input type="search" id="q" placeholder="Search…" aria-label="Search">
  <span id="filters"></span>
</div>
<div id="body"></div>
<p class="foot">Generated from <code>work.json</code> and the QUESTIONS list in this generator. The grand plan is applied from <code>work_plan.json</code> by <code>apply_work_plan.py</code>. Status changes are applied from <code>work_overrides.json</code> by <code>apply_work_changes.py</code>. The fleets after F14 and the desk order are applied by <code>apply_work_plan.py --fleets</code>. Desk reviews against the code are applied from <code>desk_review.json</code> by <code>apply_desk_review.py</code>. New rows are applied from <code>work_rows.json</code> by <code>apply_work_rows.py</code>. Validate with <code>--check</code>.</p>
</div>
<script>
const D=%%DATA%%;
const esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const ACT=['open','blocked','awaiting_go','deferred'];
const SCO={open:'bad',blocked:'block',awaiting_go:'warn',deferred:'low',done:'good',moot:'low'};
const BLB={built_operator:'built · waits for your check',built_outside:'built · waits for an outside part',partly:'partly built',none:'not built yet'};
const BCL={built_operator:'partial',built_outside:'partial',partly:'open',none:'open'};
const bpill=it=>(isActS(it.status)&&it.build)?`<span class="pill p-${BCL[it.build]}">${BLB[it.build]}</span>`:`<span class="pill p-${it.status}">${SLB[it.status]||it.status}</span>`;
const isActS=st=>['open','blocked','awaiting_go','deferred'].indexOf(st)>=0;
const SLB={open:'open',blocked:'blocked',awaiting_go:'awaiting GO',deferred:'deferred',done:'done',moot:'moot'};
const items=D.items;
const phaseName={};D.phases.forEach(p=>phaseName[p.id]=p.name);
// A quality check (wave QA) is not open work: it shows on the QA tab only.
const isQA=it=>it.wave==='QA';
const isAct=it=>ACT.indexOf(it.status)>=0&&!isQA(it);
let view='status',q='',showDone=false,sortKey='order',sortDir=1,qShowResolved=false;
let flt={phase:'all',kind:'all',status:'all',blocker:'all',build:'all'};
const tilesEl=document.getElementById('tiles');
function hi(t){if(!q)return esc(t);const s=String(t==null?'':t);const i=s.toLowerCase().indexOf(q);if(i<0)return esc(s);return esc(s.slice(0,i))+'<mark>'+esc(s.slice(i,i+q.length))+'</mark>'+esc(s.slice(i+q.length));}
// open-question answers persist in the page, unchanged from prior versions.
let ANS={};try{for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.indexOf('cga4qs_')===0){const id=k.slice(7);ANS[id]=ANS[id]||{};ANS[id].sel=localStorage.getItem(k);}if(k&&k.indexOf('cga4qn_')===0){const id=k.slice(7);ANS[id]=ANS[id]||{};ANS[id].notes=localStorage.getItem(k);}}}catch(e){}
function saveAns(id,f,v){ANS[id]=ANS[id]||{};ANS[id][f]=v;try{localStorage.setItem('cga4q'+(f==='sel'?'s':'n')+'_'+id,v);}catch(e){}}
// operator status changes on work items persist in the page the same way (cga4ws_<id> status, cga4wn_<id> notes) until exported and folded in by the desk.
const STATUSES=['open','blocked','awaiting_go','deferred','done','moot'];
let OVR={};try{for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.indexOf('cga4ws_')===0){const id=k.slice(7);OVR[id]=OVR[id]||{};OVR[id].sel=localStorage.getItem(k);}if(k&&k.indexOf('cga4wn_')===0){const id=k.slice(7);OVR[id]=OVR[id]||{};OVR[id].notes=localStorage.getItem(k);}}}catch(e){}
function saveOvr(id,f,v){OVR[id]=OVR[id]||{};if(v){OVR[id][f]=v;}else{delete OVR[id][f];}try{if(v)localStorage.setItem('cga4w'+(f==='sel'?'s':'n')+'_'+id,v);else localStorage.removeItem('cga4w'+(f==='sel'?'s':'n')+'_'+id);}catch(e){}if(!OVR[id].sel&&!OVR[id].notes)delete OVR[id];}
const changed=id=>!!(OVR[id]&&(OVR[id].sel||OVR[id].notes));
let showChanged=false;
// A change the desk has already folded into the list clears itself: the item now carries that status
// and the note is in its history, so the next export holds only what is still pending.
(function reconcileFolded(){const byId={};D.items.forEach(it=>byId[it.id]=it);
  Object.keys(OVR).forEach(id=>{const o=OVR[id],it=byId[id];if(!it)return;
    const statusIn=!o.sel||it.status===o.sel;
    const noteIn=!o.notes||(it.history||[]).some(h=>String(h.note||'').indexOf(o.notes.trim())>=0);
    if(statusIn&&noteIn){saveOvr(id,'sel','');saveOvr(id,'notes','');}});})();
// tiles: open items per phase, awaiting-GO, blocked, open questions
function tile(lbl,num,sub){return `<div class="tile"><p class="lbl">${esc(lbl)}</p><div class="num">${num}</div><div class="sub">${esc(sub)}</div></div>`;}
function renderTiles(){
  const acts=items.filter(isAct);
  let h='';
  const staged={};
  (D.stages||[]).forEach(s=>{const n=acts.filter(it=>s.fleets.indexOf(it.phase)>=0).length;s.fleets.forEach(f=>staged[f]=1);const sb=acts.filter(it=>s.fleets.indexOf(it.phase)>=0&&(it.build==='built_operator'||it.build==='built_outside')).length;h+=tile(s.name,n,(sb?sb+' built and waiting · '+(n-sb)+' to build · ':'open items · ')+s.fleets[0]+(s.fleets.length>1?' to '+s.fleets[s.fleets.length-1]:''));});
  const rest=acts.filter(it=>!staged[it.phase]).length;
  if(D.stages&&D.stages.length){if(rest)h+=tile('No fleet yet',rest,'open items in older phases');}
  else D.phases.filter(p=>p.id!=='done').forEach(p=>{const n=acts.filter(it=>it.phase===p.id).length;h+=tile(p.name,n,'open items');});
  const waits=acts.filter(it=>it.blocker&&it.blocker!=='none').length;
  h+=tile('Waiting on an outside part',waits,'second node, account, device or operator run');
  h+=tile('Awaiting GO',acts.filter(it=>it.status==='awaiting_go').length,'operator go');
  h+=tile('Blocked',acts.filter(it=>it.status==='blocked').length,'host or ruling');
  h+=tile('Open questions',D.questions.filter(x=>x.status==='open').length,'decisions');
  tilesEl.innerHTML=h;
}
function ctrlHTML(){
  if(view==='status')return '';
  if(view==='work'){
    const sel=(id,cur,vals,lab)=>`<label class="flab">${id[0].toUpperCase()+id.slice(1)} <select id="f_${id}">`+vals.map(v=>`<option value="${esc(v)}"${v===cur?' selected':''}>${esc(v==='all'?'all':(lab?lab(v):v))}</option>`).join('')+`</select></label>`;
    const phs=['all'].concat(D.phases.filter(p=>p.id!=='done'&&(p.stage||items.some(it=>it.phase===p.id&&isAct(it)))).map(p=>p.id));
    const kinds=['all'].concat([...new Set(items.map(i=>i.kind))].sort());
    const stats=['all'].concat([...new Set(items.map(i=>i.status))].sort());
    const blks=['all'].concat([...new Set(items.filter(i=>showDone||isAct(i)).map(i=>i.blocker||''))].sort());
    return sel('wave',flt.wave||'all',['all','X','Y','Z'],v=>'Wave '+v)+sel('phase',flt.phase,phs,v=>phaseName[v]||v)+sel('kind',flt.kind,kinds)+sel('status',flt.status,stats,v=>SLB[v]||v)+sel('blocker',flt.blocker,blks)+sel('build',flt.build,['all','built_operator','built_outside','partly','none'],v=>BLB[v]||v)+`<button class="chip" id="showdone" aria-pressed="${showDone}">Show done and moot</button><button class="chip" id="showchanged" aria-pressed="${showChanged}">Changed only</button>`;
  }
  if(view==='questions'){return `<button class="chip" id="qres" aria-pressed="${qShowResolved}">Show resolved</button>`;}
  return '';
}
const COLS=[['order','#'],['id','id'],['wave','wave'],['title','title'],['phase','phase'],['kind','kind'],['status','status'],['blocker','blocker'],['sources','sources']];
function cmp(a,b){
  let x,y;
  if(sortKey==='sources'){x=(a.sources[0]||{}).list||'';y=(b.sources[0]||{}).list||'';}
  else if(sortKey==='order'){x=a.order==null?1e9:a.order;y=b.order==null?1e9:b.order;}
  else{x=(a[sortKey]==null?'':a[sortKey]);y=(b[sortKey]==null?'':b[sortKey]);}
  if(x<y)return -sortDir;if(x>y)return sortDir;
  const ao=a.order==null?1e9:a.order,bo=b.order==null?1e9:b.order;
  if(ao!==bo)return ao-bo;return a.id<b.id?-1:1;
}
function workRows(){
  const wantSt=flt.status!=='all';
  return items.filter(it=>{
    if(isQA(it))return false;
    if(!showDone&&!isAct(it)&&!(wantSt&&flt.status===it.status))return false;
    if((flt.wave||'all')!=='all'&&it.wave!==flt.wave)return false;
    if(flt.phase!=='all'&&it.phase!==flt.phase)return false;
    if(flt.kind!=='all'&&it.kind!==flt.kind)return false;
    if(flt.status!=='all'&&it.status!==flt.status)return false;
    if(flt.blocker!=='all'&&(it.blocker||'')!==flt.blocker)return false;
    if(flt.build!=='all'&&(it.build||'none')!==flt.build)return false;
    if(showChanged&&!changed(it.id))return false;
    if(q){const hay=(it.id+' '+it.title+' '+it.detail+' '+it.done_when+' '+it.sources.map(s=>s.list+' '+s.ref).join(' ')).toLowerCase();if(hay.indexOf(q)<0)return false;}
    return true;
  }).sort(cmp);
}
function ovrHTML(it){
  const o=OVR[it.id]||{};const sel=o.sel||'';const nt=o.notes||'';
  const opts=['<option value="">(keep: '+esc(SLB[it.status]||it.status)+')</option>'].concat(STATUSES.filter(s=>s!==it.status).map(s=>`<option value="${s}"${sel===s?' selected':''}>${esc(SLB[s]||s)}</option>`)).join('');
  return `<div class="wovr"><label class="flab">Set status <select class="wsel" data-id="${esc(it.id)}">${opts}</select></label><textarea class="wnotes" data-id="${esc(it.id)}" placeholder="Why, or what to do instead…">${esc(nt)}</textarea><button class="chip wreset" data-id="${esc(it.id)}"${changed(it.id)?'':' disabled'}>Reset</button><span class="qhint">Your change saves in this page. Click Export changes above, then paste the block to the desk.</span></div>`;
}
function exportChanges(){
  const L=['CGA WORK — operator changes'];
  items.slice().sort(cmp).forEach(it=>{const o=OVR[it.id];if(!o||(!o.sel&&!o.notes))return;L.push('\n['+it.id+'] '+it.title+'\n  = '+(o.sel||'(no status change)')+(o.notes?'\n  notes: '+o.notes:''));});
  if(L.length===1)L.push('\n(no changes)');
  return L.join('\n');
}
// An evidence entry is {label, href} on migrated rows and a plain path on desk-created rows.
function evHTML(e){return typeof e==='string'?`<span class="meta">${esc(e)}</span>`:`<a href="${esc(e.href)}">${esc(e.label)}</a>`;}
function detailHTML(it){
  const idmap={};items.forEach(x=>idmap[x.id]=x.title);
  let h='<dl>';
  h+=`<dt>Done when</dt><dd>${hi(it.done_when)||'<em>-</em>'}</dd>`;
  if(it.build&&it.built_text)h+=`<dt>Built</dt><dd>${hi(it.built_text)}</dd>`;
  if(it.remains)h+=`<dt>What remains</dt><dd>${hi(it.remains)}</dd>`;
  if(it.operator_step)h+=`<dt>To close it</dt><dd>${hi(it.operator_step)}</dd>`;
  if(it.detail)h+=`<dt>Detail</dt><dd>${hi(it.detail)}</dd>`;
  if(it.depends_on&&it.depends_on.length)h+=`<dt>Depends on</dt><dd>${it.depends_on.map(d=>`<span class="srcbadge">${esc(d)}</span>${esc(idmap[d]||'')}`).join(' · ')}</dd>`;
  if(it.sources&&it.sources.length)h+=`<dt>Sources</dt><dd>${it.sources.map(s=>`<span class="srcbadge">${esc(s.list)}${s.wave?' '+esc(s.wave):''}</span>${esc(s.ref)}`).join('<br>')}</dd>`;
  if(it.evidence&&it.evidence.length)h+=`<dt>Evidence</dt><dd>${it.evidence.map(evHTML).join(' · ')}</dd>`;
  if(it.history&&it.history.length)h+=`<dt>History</dt><dd><ul>${it.history.map(x=>`<li><span class="meta">${esc(x.date)}</span> ${hi(x.note)}</li>`).join('')}</ul></dd>`;
  return h+'</dl>'+ovrHTML(it);
}
// What the desk does next (work_plan.json desk_order, applied by apply_work_plan.py --fleets): the rule,
// the count of open rows that need nothing from the operator, and the snapshot order he gave on 2026-12-19.
function deskNextHTML(){
  const o=D.deskOrder||{};if(!o.rule)return '';
  const free=items.filter(it=>isAct(it)&&it.status!=='deferred'&&((D.needs||{})[it.id]||{group:'none'}).group==='none').length;
  const open=items.filter(isAct).length;
  let h=`<div class="note" id="desknext"><b>What the desk does next.</b> ${esc(String(o.rule).replace(/^What the desk does next:\s*/,'').replace(/^./,c=>c.toUpperCase()))} Open rows: ${open}. Rows that need nothing from the operator: ${free}.`;
  const sn=o.snapshot;
  if(sn){h+=`<br><b>${esc(sn.title)}.</b> ${esc(sn.when)}<ol style="margin:.3rem 0 .2rem;padding-left:1.4rem">`+(sn.steps||[]).map(x=>`<li>${esc(x.t)} <span class="mono">${(x.rows||[]).map(esc).join(', ')}</span></li>`).join('')+`</ol>${esc(sn.after||'')}`;}
  return h+'</div>';
}
// Status tab (operator order 2026-12-19, night): what runs now, what is next, what to expect, and every
// fleet with its closed and open rows. status.json is written by the desk; the row states come from the list.
function statusView(){
  const S=D.status||{},F=D.fleetOf||{},byId={};items.forEach(x=>byId[x.id]=x);
  const pill=id=>{const it=byId[id];if(!it)return `<span class="srcbadge">${esc(id)}</span>`;return `<span class="srcbadge" title="${esc(it.title)}">${esc(id)}</span><span class="pill p-${it.status}">${SLB[it.status]||it.status}</span>`;};
  const rowsLine=a=>(a&&a.length)?`<div style="margin:.25rem 0">${a.map(pill).join(' ')}</div>`:'';
  const need=id=>((D.needs||{})[id]||{group:'none'}).group;
  const fl=id=>{const a=items.filter(x=>x.phase===id&&isAct(x)&&x.status!=='deferred');return a.length+' open, '+a.filter(x=>need(x.id)==='none').length+' need nothing from the operator';};
  let h=`<div class="note" style="border-inline-start-color:var(--good)"><b>Last updated: ${esc(S.updated_at||'not set')}.</b> ${esc(S.rule||'')}</div>`;
  const n=S.now;
  if(n){h+=`<h3>Running now: ${esc(n.name)}</h3><div class="tblwrap"><table class="wtable"><thead><tr><th>Lane</th><th>Branch</th><th>State</th><th>Rows and their state in the list</th></tr></thead><tbody>`;
    (n.lanes||[]).forEach(l=>{h+=`<tr><td>${esc(l.name)}</td><td class="mono">${esc(l.branch||'')}</td><td><b>${esc(l.state||'')}</b></td><td>${(l.rows||[]).map(pill).join(' ')}</td></tr>`;});
    h+=`</tbody></table></div><p class="stamp">${esc(n.close||'')}</p>`;}
  const lc=S.last_closed;if(lc)h+=`<h3>Last closed: ${esc(lc.name)} (${esc(lc.when||'')})</h3><p>${esc(lc.result||'')}</p>`;
  if(S.next&&S.next.length){h+='<h3>Next, in this order</h3><ol style="padding-left:1.4rem">';
    S.next.forEach(w=>{h+=`<li style="margin:.4rem 0"><b>${esc(w.name)}.</b> ${esc(w.what||'')}${rowsLine(w.rows)}${(w.fleets||[]).map(f=>`<div class="meta">${esc(phaseName[f]||f)}: ${fl(f)}</div>`).join('')}</li>`;});
    h+='</ol>';}
  if(S.expect&&S.expect.length)h+='<h3>What to expect</h3><ul>'+S.expect.map(x=>`<li>${esc(x)}</li>`).join('')+'</ul>';
  if(S.boxes&&S.boxes.length){h+='<h3>The boxes</h3><div class="tblwrap"><table class="wtable"><thead><tr><th>Box</th><th>Role</th><th>Code</th></tr></thead><tbody>'+S.boxes.map(b=>`<tr><td>${esc(b.name)}</td><td>${esc(b.role||'')}</td><td class="mono">${esc(b.code||'')}</td></tr>`).join('')+'</tbody></table></div>';}
  const T=S.timeline;if(T&&T.waves){h+='<h3>Timeline of the recent waves</h3><div class="tblwrap"><table class="wtable"><thead><tr><th>Wave</th><th>Lanes</th><th>Start</th><th>End</th></tr></thead><tbody>'+T.waves.map(w=>`<tr><td>${esc(w.name)}</td><td>${esc(String(w.lanes))}</td><td class="mono">${esc(w.start)}</td><td class="mono">${esc(w.end)}</td></tr>`).join('')+`</tbody></table></div><p class="stamp">${esc(T.note||'')}</p>`;}
  const run={};((n||{}).lanes||[]).forEach(l=>{if(l.state!=='done')(l.rows||[]).forEach(r=>{if(F[r])run[F[r]]=1;});});
  const order=[];(D.stages||[]).forEach(s=>s.fleets.forEach(f=>order.push([f,s.name])));
  h+='<h3>Every fleet, in the order of the stages</h3><div class="tblwrap"><table class="wtable"><thead><tr><th>Fleet</th><th>Stage</th><th>State</th><th>Closed</th><th>Open</th><th>Need nothing</th><th>Wait for the operator</th><th>Deferred</th></tr></thead><tbody>';
  order.forEach(([f,sn])=>{
    const mine=items.filter(x=>F[x.id]===f);const cl=mine.filter(x=>x.status==='done'||x.status==='moot').length;
    const op=mine.filter(x=>isAct(x)&&x.status!=='deferred');const df=mine.filter(x=>x.status==='deferred').length;
    const free=op.filter(x=>need(x.id)==='none').length;
    const stt=run[f]?'running now':(!op.length?(cl?'complete':'empty'):(cl?'worked on, rows remain':'not started'));
    h+=`<tr><td>${esc(phaseName[f]||f)}</td><td>${esc(sn)}</td><td><b>${stt}</b></td><td>${cl}</td><td>${op.length}</td><td>${free}</td><td>${op.length-free}</td><td>${df}</td></tr>`;});
  const old=items.filter(x=>!F[x.id]&&(x.status==='done'||x.status==='moot')).length;
  h+=`</tbody></table></div><p class="stamp">Closed rows from the time before the fleets: ${old} (Archive tab). A closed row keeps its fleet in this table.</p>`;
  return h;
}
function workView(){
  const rows=workRows();
  const th=COLS.map(([k,l])=>`<th data-k="${k}">${esc(l)}${sortKey===k?` <span class="ar">${sortDir>0?'▲':'▼'}</span>`:''}</th>`).join('');
  const nchg=Object.keys(OVR).filter(changed).length;
  let h=`<div class="qbar"><button class="chip" id="wexport">⭳ Export changes${nchg?' ('+nchg+')':''}</button><span class="qhint">Open a row, set a status and add notes; changes save in this page. Export copies a block of the changes still pending; a change the desk has folded in clears itself on the next reload.</span></div><div id="wexport-wrap" class="qexport-wrap hidden"><button class="qcopy" id="wexport-copy" title="Copy changes to clipboard">⧉ Copy</button><pre id="wexport-out" class="qexport"></pre></div>`;
  h+=deskNextHTML();
  h+=`<p class="stamp">${rows.length} of ${items.length} items shown</p><div class="tblwrap"><table class="wtable"><thead><tr>${th}</tr></thead><tbody>`;
  rows.forEach(it=>{
    const src=it.sources.map(s=>`<span class="srcbadge">${esc(s.list)}</span>`).join('');
    const o=OVR[it.id]||{};const ov=o.sel?` <span class="pill p-${o.sel}" title="your change, not yet folded in">→ ${SLB[o.sel]||o.sel}</span>`:(o.notes?' <span class="pill p-open" title="note pending export">note</span>':'');
    h+=`<tr class="wrow${changed(it.id)?' chg':''}" data-id="${esc(it.id)}"><td class="c-order">${it.order==null?'—':it.order}</td><td class="c-id">${esc(it.id)}</td><td>${esc(it.wave||"—")}</td><td class="c-title">${hi(it.title)}</td><td>${esc(phaseName[it.phase]||it.phase)}</td><td class="kindb">${esc(it.kind)}</td><td>${bpill(it)}${ov}</td><td>${esc(it.blocker==='none'?'-':it.blocker)}</td><td>${src}</td></tr>`;
    h+=`<tr class="drow hidden" data-for="${esc(it.id)}"><td colspan="${COLS.length}"><div class="detail" style="border:0;padding:0">${detailHTML(it)}</div></td></tr>`;
  });
  h+='</tbody></table></div>';
  if(!rows.length)h+='<div class="detail">No items match.</div>';
  return h;
}
// For you tab (operator order 2026-12-20): only the rows where an act of the operator blocks the desk
// (wave Z), in the order of ease for him: op_rank ascending, rows with no rank last. Each link is
// the address of his box plus the path in op_link. The address is kept in this page.
let BOX=D.defaultBox;try{BOX=localStorage.getItem('cga4box')||D.defaultBox;}catch(e){}
const boxBase=()=>String(BOX||'').trim().replace(/\/+$/,'');
const opLink=it=>{const p=String(it.op_link||'').trim();if(!p)return '<span class="stamp">no page yet</span>';const u=boxBase()+(p[0]==='/'?p:'/'+p);return `<a class="oplink" data-p="${esc(p[0]==='/'?p:'/'+p)}" href="${esc(u)}" target="_blank" rel="noopener">${esc(u)}</a>`;};
const hit=it=>!q||(it.id+' '+it.title+' '+(it.op_step||'')+' '+(it.done_when||'')).toLowerCase().indexOf(q)>=0;
function forYouView(){
  const rk=it=>typeof it.op_rank==='number'?it.op_rank:1e9;
  const rows=items.filter(it=>it.wave==='Z'&&ACT.indexOf(it.status)>=0&&hit(it)).sort((a,b)=>rk(a)-rk(b)||(a.id<b.id?-1:1));
  const known={};D.opGroups.forEach(g=>known[g[0]]=1);
  let h=`<div class="qbar"><label class="flab">Address of your box <input type="text" id="boxaddr" value="${esc(BOX)}" style="min-width:18rem;font:inherit;padding:.25rem .5rem;border:1px solid var(--line-strong);border-radius:6px;background:var(--surface);color:var(--ink)"></label><span class="qhint">Each link below is this address plus the page of the row. The address is kept in this page.</span></div>`;
  h+=`<p class="stamp">${rows.length} rows wait for an act of yours · ${rows.filter(it=>it.op_ready===true).length} are ready now · easiest first</p>`;
  const part=(name,list)=>{if(!list.length)return '';
    let o=`<h3>${esc(name)} · ${list.length}</h3><div class="tblwrap"><table class="wtable"><thead><tr><th>#</th><th>id</th><th>title</th><th>what you do</th><th>where</th><th>state</th></tr></thead><tbody>`;
    list.forEach(it=>{o+=`<tr><td class="c-order">${typeof it.op_rank==='number'?it.op_rank:'—'}</td><td class="c-id">${esc(it.id)}</td><td class="c-title">${hi(it.title)}</td><td>${hi(it.op_step||'')}</td><td>${opLink(it)}</td><td>${it.op_ready===true?'<span class="pill p-done">ready</span>':'<span class="pill p-partial">the desk prepares this first</span>'}</td></tr>`;});
    return o+'</tbody></table></div>';};
  D.opGroups.forEach(g=>{h+=part(g[1],rows.filter(it=>it.op_group===g[0]));});
  h+=part('No group yet',rows.filter(it=>!known[it.op_group]));
  if(!rows.length)h+='<div class="detail">No row waits for an act of yours.</div>';
  return h;
}
// QA tab: quality checks. The operator meets them by use; they are not open work.
function qaView(){
  const rows=items.filter(it=>isQA(it)&&hit(it)).sort((a,b)=>a.id<b.id?-1:1);
  let h=`<p class="stamp">${rows.length} quality checks · not open work · not counted in any total of open work</p>`;
  if(!rows.length)return h+'<div class="detail">No quality check.</div>';
  h+='<div class="tblwrap"><table class="wtable"><thead><tr><th>id</th><th>title</th><th>what to check</th></tr></thead><tbody>';
  rows.forEach(it=>{h+=`<tr><td class="c-id">${esc(it.id)}</td><td class="c-title">${hi(it.title)}</td><td>${hi(it.op_step||it.done_when||'')}</td></tr>`;});
  return h+'</tbody></table></div>';
}
function archiveView(){
  const LORD=['screens','caps','debt','fleet','punch','review'];
  const arch=items.filter(it=>it.status==='done'||it.status==='moot').filter(it=>{if(!q)return true;const hay=(it.id+' '+it.title+' '+it.detail+' '+it.sources.map(s=>s.list+' '+s.ref).join(' ')).toLowerCase();return hay.indexOf(q)>=0;});
  const g={};
  arch.forEach(it=>{const l=(it.sources[0]||{}).list||'other';const w=(it.sources[0]||{}).wave||'—';g[l]=g[l]||{};(g[l][w]=g[l][w]||[]).push(it);});
  let h=`<p class="stamp">${arch.length} done and moot items · grouped by original list and wave · collapsed</p>`;
  const order=LORD.concat(Object.keys(g).filter(l=>LORD.indexOf(l)<0));
  order.forEach(l=>{
    if(!g[l])return;
    const waves=Object.keys(g[l]).sort();
    const tot=waves.reduce((n,w)=>n+g[l][w].length,0);
    h+=`<section class="area"><button class="area-head" aria-expanded="false"><span class="area-name">${esc(l)}</span><span class="bar"></span><span class="counts">${tot}</span><span class="chev">›</span></button><div class="rows hidden">`;
    waves.forEach(w=>{
      h+=`<div class="wgrp-h">wave ${esc(w)} · ${g[l][w].length}</div>`;
      g[l][w].forEach(it=>{
        const ev=(it.evidence||[]).map(evHTML).join(' · ');
        h+=`<div class="scr"><button class="scr-head" aria-expanded="false"><span class="dot d-${SCO[it.status]}"></span><span class="scr-title">${hi(it.title)}</span><span class="pill p-${it.status}">${SLB[it.status]}</span></button><div class="detail hidden"><dl><dt>Detail</dt><dd>${hi(it.detail)}</dd>${ev?`<dt>Evidence</dt><dd>${ev}</dd>`:''}<dt>Id</dt><dd class="meta">${esc(it.id)}</dd></dl></div></div>`;
      });
    });
    h+='</div></section>';
  });
  return h||'<div class="detail">No archived items.</div>';
}
// Plan tab: stages, fleets, the lanes of each fleet and the rows that cover each lane.
function planView(){
  if(!D.stages||!D.stages.length)return '<div class="detail">No plan is stored in work.json.</div>';
  const byId={};items.forEach(it=>byId[it.id]=it);
  const ph={};D.phases.forEach(p=>ph[p.id]=p);
  const rowLine=id=>{const it=byId[id];if(!it)return '';const b=it.blocker&&it.blocker!=='none'?` <span class="srcbadge">${esc(it.blocker)}</span>`:'';return `<div class="lane-r"><span class="meta">${esc(it.id)}</span><span>${hi(it.title)}</span>${bpill(it)}${b}</div>`;};
  const match=t=>!q||String(t).toLowerCase().indexOf(q)>=0;
  let h='<p class="stamp">The stages in order and the fleets of each. Within a fleet the lanes the desk can do come first. Each lane lists the rows that cover it. Open a fleet to see its lanes.</p>';
  D.stages.forEach(s=>{
    h+=`<h2 class="stage-h">${esc(s.name)}</h2>`;
    s.fleets.forEach(fid=>{
      const p=ph[fid];if(!p)return;
      const mine=items.filter(it=>it.phase===fid&&isAct(it));
      const laneIds={};(p.lanes||[]).forEach(l=>l.rows.forEach(r=>laneIds[r]=1));
      const extra=mine.filter(it=>!laneIds[it.id]);
      const closed=Object.keys(laneIds).filter(id=>byId[id]&&!isAct(byId[id])).length;
      const waits=mine.filter(it=>it.blocker&&it.blocker!=='none').length;
      const hit=q&&(match(p.name)||(p.lanes||[]).some(l=>match(l.text)||l.rows.some(r=>byId[r]&&match(byId[r].id+' '+byId[r].title)))||extra.some(it=>match(it.id+' '+it.title)));
      h+=`<section class="area"><button class="area-head" aria-expanded="${hit?'true':'false'}"><span class="area-name">${esc(p.name)}</span><span class="bar"></span><span class="counts">${mine.length} open · ${waits} waiting · ${closed} closed</span><span class="chev">›</span></button><div class="rows${hit?'':' hidden'}">`;
      h+=`<div class="lane-need">${esc(p.goal||'')}${p.needs?' '+esc(p.needs):''}</div>`;
      (p.lanes||[]).forEach(l=>{h+=`<div class="lane"><div class="lane-t">${l.n}. ${hi(l.text)}</div>${l.rows.map(rowLine).join('')}</div>`;});
      if(extra.length)h+=`<div class="lane"><div class="lane-t">Other open rows in this fleet</div>${extra.map(it=>rowLine(it.id)).join('')}</div>`;
      h+='</div></section>';
    });
  });
  const staged={};D.stages.forEach(s=>s.fleets.forEach(f=>staged[f]=1));
  const rest=items.filter(it=>isAct(it)&&!staged[it.phase]);
  if(rest.length){h+=`<h2 class="stage-h">No fleet yet</h2><section class="area"><button class="area-head" aria-expanded="false"><span class="area-name">Open rows that no lane on the plan covers</span><span class="bar"></span><span class="counts">${rest.length} open</span><span class="chev">›</span></button><div class="rows hidden"><div class="lane">${rest.map(it=>rowLine(it.id)).join('')}</div></div></section>`;}
  return h;
}
function questionsView(){
  const vis=D.questions.filter(r=>(r.status==='open'||(qShowResolved&&r.status==='resolved'))&&(!q||(r.q+' '+r.detail).toLowerCase().includes(q)));
  let html='<div class="qbar"><button class="chip" id="qexport">⭳ Export answers</button><span class="qhint">Pick an option and add notes on each open question — your answers save in the page. When done, click Export (copies to clipboard) or screenshot; either lets the desk read them and update the fleet orders.</span></div><div id="qexport-wrap" class="qexport-wrap hidden"><button class="qcopy" id="qexport-copy" title="Copy answers to clipboard">⧉ Copy</button><pre id="qexport-out" class="qexport"></pre></div>';
  vis.forEach((r,qi)=>{const qn=`<span class="qnum">${qi+1}.</span>`;
    if(r.status==='resolved'){html+=`<div class="qcard resolved" id="q-${esc(r.id)}"><div class="qhead">${qn}<a class="qlink" href="#q-${esc(r.id)}" title="Link to this question">#</a><span class="lwbadge">${/^\d+$/.test(String(r.lane))?'L':''}${esc(r.lane)}</span><span class="qtext">${hi(r.q)}</span><span class="pill p-resolved">resolved</span></div><div class="qdetail">${hi(r.detail)}</div></div>`;}
    else{const a=ANS[r.id]||{};const sel=a.sel||'';const nt=a.notes||'';
      html+=`<div class="qcard open" id="q-${esc(r.id)}"><div class="qhead">${qn}<a class="qlink" href="#q-${esc(r.id)}" title="Link to this question">#</a><span class="lwbadge">${/^\d+$/.test(String(r.lane))?'L':''}${esc(r.lane)}</span><span class="qtext">${hi(r.q)}</span><span class="pill p-open">open</span></div><div class="qdetail">${hi(r.detail)}</div><div class="qopts">`+r.options.map(o=>`<label class="qopt${sel===o.k?' on':''}"><input type="radio" name="q_${r.id}" value="${o.k}"${sel===o.k?' checked':''}><span class="qk">${o.k}</span><span>${esc(o.t)}</span></label>`).join('')+`</div><textarea class="qnotes" data-id="${r.id}" placeholder="Notes / your own answer…">${esc(nt)}</textarea></div>`;}
  });
  return html;
}
// NEEDS YOU (operator order 2026-12-17): what each open row waits for from the operator, in three
// sections (accounts, devices, all others), by fleet order, with one hard line between the fleets
// whose code is built and the fleets that are still ahead. Source: needs.json beside this file.
let HAVE={};try{for(let i=0;i<localStorage.length;i++){const k=localStorage.key(i);if(k&&k.indexOf('cga4have_')===0)HAVE[k.slice(9)]=1;}}catch(e){}
function fleetNo(p){const m=/^F(\d+)$/.exec(p||'');return m?+m[1]:999;}
function needRows(group){const by={};D.items.forEach(it=>by[it.id]=it);
  return Object.keys(D.needs||{}).map(id=>({n:D.needs[id],it:by[id]})).filter(r=>r.it&&isAct(r.it)&&r.n.group===group)
    .sort((a,b)=>fleetNo(a.it.phase)-fleetNo(b.it.phase)||(a.it.order||0)-(b.it.order||0));}
function needsView(group){
  const rows=needRows(group).filter(r=>!q||(r.n.thing+' '+r.n.step+' '+r.it.title+' '+r.it.id).toLowerCase().indexOf(q)>=0);
  const fut=D.futureFleets||[];const isFut=r=>fut.indexOf(r.it.phase)>=0;
  const things={};rows.forEach(r=>{const t=things[r.n.thing]=things[r.n.thing]||{n:0,first:r.it.phase,fleets:{}};t.n++;t.fleets[r.it.phase]=1;});
  const label={account:'Accounts and keys',device:'Devices',other:'All other things'}[group];
  let h='';
  if(group==='account'&&(D.accountSheet||[]).length){
    h+='<div class="note"><b>What to collect, item by item.</b> You enter each item yourself on the page of the box. The desk never sees or types a secret. Voyager is the box for all of these.</div>';
    h+='<table class="wtable"><thead><tr><th>account</th><th>the exact items</th><th>what to do there</th><th>help page</th><th>where you enter it</th></tr></thead><tbody>';
    D.accountSheet.forEach(a=>{h+=`<tr><td><b>${esc(a.n)}</b><br><span class="stamp">${esc(a.why||'')}</span></td><td><ul style="margin:0;padding-left:1.1rem">${(a.items||[]).map(x=>'<li>'+esc(x)+'</li>').join('')}</ul></td><td>${(a.how||[]).length?'<ol style="margin:0;padding-left:1.2rem">'+a.how.map(x=>'<li>'+esc(x)+'</li>').join('')+'</ol>':''}${a.note?'<p class="stamp" style="margin:.3rem 0 0">'+esc(a.note)+'</p>':''}</td><td>${(a.get||[]).map(g=>`<a href="${esc(g[1])}" target="_blank" rel="noopener">${esc(g[0])}</a>`).join('<br>')}</td><td>${a.enter?`<a href="${esc(a.enter)}" target="_blank" rel="noopener">${esc(a.enter)}</a>`:''}</td></tr>`;});
    h+='</tbody></table><h2 style="margin:1.6rem 0 .3rem;font-size:1.1rem">The work rows that wait for these</h2>';}
  h+=`<div class="note"><b>${esc(label)} that the work waits for.</b> ${rows.length} open rows. ${Object.keys(things).length} different things. Tick a thing when you have it, then click Copy and paste the block to the desk.</div>`;
  h+='<table class="wtable"><thead><tr><th>have it</th><th>thing</th><th>rows</th><th>first needed</th><th>fleets</th></tr></thead><tbody>';
  Object.keys(things).sort((a,b)=>fleetNo(things[a].first)-fleetNo(things[b].first)||a.localeCompare(b)).forEach(t=>{const x=things[t];
    h+=`<tr><td><input type="checkbox" class="havebox" data-t="${esc(t)}"${HAVE[t]?' checked':''} aria-label="I have: ${esc(t)}"></td><td>${hi(t)}</td><td>${x.n}</td><td>${esc(x.first)}</td><td>${esc(Object.keys(x.fleets).join(', '))}</td></tr>`;});
  h+='</tbody></table><p><button class="chip" id="haveexport">Copy what I have</button></p><pre id="haveout" class="hidden"></pre>';
  const part=(title,sub,list)=>{if(!list.length)return '';
    let o=`<h2 style="margin:1.4rem 0 .2rem;font-size:1.1rem">${esc(title)}</h2><p class="stamp" style="margin:0 0 .5rem">${esc(sub)} ${list.length} rows.</p><table class="wtable"><thead><tr><th>fleet</th><th>row</th><th>thing</th><th>what you do</th><th>what the desk does alone</th></tr></thead><tbody>`;
    let last='';list.forEach(r=>{const ph=r.it.phase;const head=ph!==last?`<b>${esc(phaseName[ph]||ph)}</b>`:'';last=ph;
      o+=`<tr><td>${head}</td><td><span class="mono">${esc(r.it.id)}</span> ${hi(r.it.title)}</td><td>${hi(r.n.thing)}</td><td>${hi(r.n.step)}</td><td>${esc(r.n.desk_can||'')}</td></tr>`;});
    return o+'</tbody></table>';};
  h+=part('Fleets with built code and open rows','These fleets are built. Their rows stay open until this thing is there.',rows.filter(r=>!isFut(r)));
  h+='<hr style="border:0;border-top:4px solid var(--ink);margin:2rem 0 0"><p class="eyebrow" style="margin:.5rem 0 0">Above this line: built fleets with open rows · Below this line: fleets still ahead</p>';
  h+=part('Fleets still ahead','These fleets have not started. The thing is needed when the fleet starts.',rows.filter(isFut));
  return h;
}
function render(){
  const b=document.getElementById('body');
  if(view.indexOf('need_')===0){b.innerHTML=needsView(view.slice(5));
    b.querySelectorAll('.havebox').forEach(c=>c.addEventListener('change',e=>{const t=e.target.dataset.t;try{if(e.target.checked){HAVE[t]=1;localStorage.setItem('cga4have_'+t,'1');}else{delete HAVE[t];localStorage.removeItem('cga4have_'+t);}}catch(x){}}));
    const hx=document.getElementById('haveexport');if(hx)hx.addEventListener('click',()=>{const L=['CGA NEEDS — the operator has these now'].concat(Object.keys(HAVE).sort().map(t=>'- '+t));const o=document.getElementById('haveout');o.textContent=L.join('\n');o.classList.remove('hidden');try{navigator.clipboard.writeText(o.textContent);}catch(x){}});
    return;}
  if(view==='status'){b.innerHTML=statusView();return;}
  if(view==='foryou'){b.innerHTML=forYouView();
    const bx=document.getElementById('boxaddr');if(bx)bx.addEventListener('input',e=>{BOX=e.target.value;try{localStorage.setItem('cga4box',BOX);}catch(x){}b.querySelectorAll('a.oplink').forEach(a=>{const u=boxBase()+a.dataset.p;a.href=u;a.textContent=u;});});
    return;}
  if(view==='qa'){b.innerHTML=qaView();return;}
  if(view==='work'){b.innerHTML=workView();
    b.querySelectorAll('.wtable th').forEach(th=>th.addEventListener('click',()=>{const k=th.dataset.k;if(sortKey===k)sortDir=-sortDir;else{sortKey=k;sortDir=1;}render();}));
    b.querySelectorAll('tr.wrow').forEach(tr=>tr.addEventListener('click',()=>{const dr=b.querySelector('tr.drow[data-for="'+CSS.escape(tr.dataset.id)+'"]');if(dr)dr.classList.toggle('hidden');}));
    b.querySelectorAll('.wsel').forEach(s=>s.addEventListener('change',e=>{saveOvr(e.target.dataset.id,'sel',e.target.value);const open=[...b.querySelectorAll('tr.drow:not(.hidden)')].map(x=>x.dataset.for);render();open.forEach(id=>{const dr=b.querySelector('tr.drow[data-for="'+CSS.escape(id)+'"]');if(dr)dr.classList.remove('hidden');});}));
    b.querySelectorAll('.wnotes').forEach(ta=>ta.addEventListener('input',e=>{saveOvr(e.target.dataset.id,'notes',e.target.value);const rs=e.target.parentElement.querySelector('.wreset');if(rs)rs.disabled=!changed(e.target.dataset.id);}));
    b.querySelectorAll('.wreset').forEach(bt=>bt.addEventListener('click',e=>{const id=e.target.dataset.id;saveOvr(id,'sel','');saveOvr(id,'notes','');const open=[...b.querySelectorAll('tr.drow:not(.hidden)')].map(x=>x.dataset.for);render();open.forEach(x=>{const dr=b.querySelector('tr.drow[data-for="'+CSS.escape(x)+'"]');if(dr)dr.classList.remove('hidden');});}));
    const wx=document.getElementById('wexport');if(wx)wx.addEventListener('click',()=>{const txt=exportChanges();const o=document.getElementById('wexport-out');o.textContent=txt;document.getElementById('wexport-wrap').classList.remove('hidden');try{navigator.clipboard.writeText(txt);}catch(e){}});
    const wc=document.getElementById('wexport-copy');if(wc)wc.addEventListener('click',()=>{const t=document.getElementById('wexport-out').textContent;const done=()=>{wc.textContent='✓ Copied';wc.classList.add('ok');setTimeout(()=>{wc.textContent='⧉ Copy';wc.classList.remove('ok');},1400);};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done).catch(()=>{});}else{const ta=document.createElement('textarea');ta.value=t;document.body.appendChild(ta);ta.select();try{document.execCommand('copy');done();}catch(e){}ta.remove();}});
    return;}
  if(view==='plan'){b.innerHTML=planView();
    b.querySelectorAll('.area-head').forEach(hh=>{const list=hh.nextElementSibling;if(!list)return;hh.addEventListener('click',()=>{const hid=list.classList.toggle('hidden');hh.setAttribute('aria-expanded',String(!hid));});});
    return;}
  if(view==='archive'){b.innerHTML=archiveView();
    b.querySelectorAll('.area-head').forEach(hh=>{const list=hh.nextElementSibling;if(!list)return;hh.addEventListener('click',()=>{const hid=list.classList.toggle('hidden');hh.setAttribute('aria-expanded',String(!hid));});});
    b.querySelectorAll('.scr-head').forEach(hh=>{const dt=hh.nextElementSibling;hh.addEventListener('click',()=>{const hid=dt.classList.toggle('hidden');hh.setAttribute('aria-expanded',String(!hid));});});
    return;}
  // questions
  b.innerHTML=questionsView();
  b.querySelectorAll('input[type=radio]').forEach(inp=>inp.addEventListener('change',e=>{const id=e.target.name.slice(2);saveAns(id,'sel',e.target.value);e.target.closest('.qopts').querySelectorAll('.qopt').forEach(l=>l.classList.toggle('on',l.querySelector('input').checked));}));
  b.querySelectorAll('.qnotes').forEach(ta=>ta.addEventListener('input',e=>saveAns(e.target.dataset.id,'notes',e.target.value)));
  const ex=document.getElementById('qexport');if(ex)ex.addEventListener('click',()=>{const L=['CGA OPEN-QUESTIONS — operator answers'];D.questions.filter(x=>x.status==='open').forEach(x=>{const a=ANS[x.id]||{};const s=a.sel||'(none)';const ot=(x.options.find(o=>o.k===s)||{}).t||'';L.push('\n[L'+x.lane+'] '+x.q+'\n  = '+s+(ot?' — '+ot:'')+(a.notes?'\n  notes: '+a.notes:''));});const txt=L.join('\n');const o=document.getElementById('qexport-out');o.textContent=txt;document.getElementById('qexport-wrap').classList.remove('hidden');try{navigator.clipboard.writeText(txt);}catch(e){}});
  const cp=document.getElementById('qexport-copy');if(cp)cp.addEventListener('click',()=>{const t=document.getElementById('qexport-out').textContent;const done=()=>{cp.textContent='✓ Copied';cp.classList.add('ok');setTimeout(()=>{cp.textContent='⧉ Copy';cp.classList.remove('ok');},1400);};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done).catch(()=>{});}else{const ta=document.createElement('textarea');ta.value=t;document.body.appendChild(ta);ta.select();try{document.execCommand('copy');done();}catch(e){}ta.remove();}});
}
function buildControls(){
  document.getElementById('filters').innerHTML=ctrlHTML();
  const wire=(id,fn)=>{const el=document.getElementById(id);if(el)el.addEventListener('change',fn);};
  wire('f_wave',e=>{flt.wave=e.target.value;render();});
  wire('f_phase',e=>{flt.phase=e.target.value;render();});
  wire('f_kind',e=>{flt.kind=e.target.value;render();});
  wire('f_status',e=>{flt.status=e.target.value;render();});
  wire('f_blocker',e=>{flt.blocker=e.target.value;render();});
  wire('f_build',e=>{flt.build=e.target.value;render();});
  const sd=document.getElementById('showdone');if(sd)sd.addEventListener('click',()=>{showDone=!showDone;sd.setAttribute('aria-pressed',String(showDone));render();});
  const sc=document.getElementById('showchanged');if(sc)sc.addEventListener('click',()=>{showChanged=!showChanged;sc.setAttribute('aria-pressed',String(showChanged));render();});
  const qr=document.getElementById('qres');if(qr)qr.addEventListener('click',()=>{qShowResolved=!qShowResolved;qr.setAttribute('aria-pressed',String(qShowResolved));render();});
}
document.querySelectorAll('.view-btn').forEach(vb=>vb.addEventListener('click',()=>{view=vb.dataset.v;document.querySelectorAll('.view-btn').forEach(x=>x.setAttribute('aria-selected',String(x===vb)));buildControls();render();}));
document.getElementById('q').addEventListener('input',e=>{q=e.target.value.trim().toLowerCase();render();});
// A link that ends in #q-<question id> opens the Open Questions tab at that question (operator order
// 2026-12-19: every question must be findable by a link). A resolved question turns "Show resolved" on.
function goHash(){
  const m=/^#q-(.+)$/.exec(location.hash||'');if(!m)return false;
  let id=m[1];try{id=decodeURIComponent(id);}catch(e){}
  const x=D.questions.find(r=>r.id===id);if(!x)return false;
  view='questions';if(x.status==='resolved')qShowResolved=true;
  q='';const qi=document.getElementById('q');if(qi)qi.value='';
  document.querySelectorAll('.view-btn').forEach(vb=>vb.setAttribute('aria-selected',String(vb.dataset.v==='questions')));
  buildControls();render();
  const el=document.getElementById('q-'+id);
  if(el){el.classList.add('qhit');el.scrollIntoView({block:'start'});}
  return true;
}
window.addEventListener('hashchange',goHash);
renderTiles();buildControls();render();goHash();
</script>
"""


def _git(*args):
    """One line from git in the folder of this file, or None when git or the repository is absent."""
    try:
        r = subprocess.run(('git', '-C', _HERE) + args, capture_output=True, text=True, timeout=20)
    except Exception:
        return None
    out = (r.stdout or '').strip()
    return out if r.returncode == 0 and out else None


def code_head(fallback=None, git=_git):
    """The branch and the commit the page is generated from, read from git at generation time.

    The page stamp once read `head` of work.json, a value written by hand that went stale
    (2026-12-20: it read 1a1bf35ca while main was 1e53ac504). A page that is committed holds
    the commit it was generated on: the commit before the one that holds the page.
    With no git (a box that holds the files only) the stamp falls back to `head` of work.json.
    """
    commit = git('rev-parse', '--short=9', 'HEAD')
    if not commit:
        return 'main', fallback
    branch = git('rev-parse', '--abbrev-ref', 'HEAD')
    return (branch if branch and branch != 'HEAD' else 'commit'), commit


def build_html(work):
    branch, head = code_head(work.get('head'))
    data = {'asOf': work.get('asOf'), 'head': head, 'branch': branch,
            'phases': work.get('phases', []), 'stages': work.get('stages', []),
            'items': work.get('items', []), 'questions': QUESTIONS,
            'needs': load_needs(), 'futureFleets': FUTURE_FLEETS, 'accountSheet': ACCOUNT_SHEET,
            'deskOrder': work.get('desk_order') or {},
            'status': load_status(), 'fleetOf': fleet_of_rows(work),
            'opGroups': OP_GROUPS, 'defaultBox': DEFAULT_BOX}
    acts = [it for it in work.get('items', []) if is_open_work(it)]
    qopen = len([x for x in QUESTIONS if x['status'] == 'open'])
    stamp = ('As of %s · %s @ %s · %d open work items · %d open questions · one file'
             % (work.get('asOf'), branch, head, len(acts), qopen))
    return (TEMPLATE
            .replace('%%DATA%%', json.dumps(data, separators=(',', ':')).replace('</', '<\\/'))
            .replace('%%STAMP%%', stamp))


def selftest():
    good = {
        'asOf': 'x', 'head': 'h',
        'phases': [{'id': 'P1', 'name': 'One', 'goal': ''}, {'id': 'done', 'name': 'Done', 'goal': ''}],
        'items': [
            {'id': 'W-0001', 'title': 't', 'phase': 'P1', 'order': 1, 'kind': 'build',
             'status': 'open', 'blocker': 'none', 'detail': 'd', 'done_when': 'ok',
             'depends_on': [], 'sources': [], 'evidence': [], 'history': []},
            {'id': 'W-0002', 'title': 'd', 'phase': 'done', 'order': None, 'kind': 'build',
             'status': 'done', 'blocker': 'none', 'detail': '', 'done_when': '',
             'depends_on': ['W-0001'], 'sources': [], 'evidence': [], 'history': []},
        ],
    }
    assert check_work(good) == [], ('good fixture should pass', check_work(good))
    bad = {
        'asOf': 'x', 'head': 'h',
        'phases': [{'id': 'P1', 'name': 'One', 'goal': ''}],
        'items': [
            {'id': 'W-1', 'title': 't', 'phase': 'P1', 'order': 1, 'kind': 'build',
             'status': 'open', 'blocker': 'none', 'detail': 'd', 'done_when': '',
             'depends_on': ['W-9'], 'sources': [], 'evidence': [], 'history': []},
            {'id': 'W-1', 'title': 't2', 'phase': 'NOPE', 'order': 1, 'kind': 'build',
             'status': 'open', 'blocker': 'none', 'detail': 'd', 'done_when': 'x',
             'depends_on': [], 'sources': [], 'evidence': [], 'history': []},
        ],
    }
    f = check_work(bad)
    assert any('duplicate ids' in x for x in f), f
    assert any('unknown phase' in x for x in f), f
    assert any('duplicate order' in x for x in f), f
    assert any('does not resolve' in x for x in f), f
    assert any('done_when' in x for x in f), f
    # blocker values, a dependency on a moot row, and the plan lanes
    planned = json.loads(json.dumps(good))
    planned['stages'] = [{'id': 'S0', 'name': 'Stage 0', 'fleets': ['P1']}]
    planned['phases'][0].update({'stage': 'S0', 'lanes': [{'n': 1, 'text': 'a lane', 'rows': ['W-0001']}]})
    assert check_work(planned) == [], check_work(planned)
    planned['items'][0]['blocker'] = 'operator_go'
    planned['items'][0]['depends_on'] = ['W-0002']
    planned['items'][1]['status'] = 'moot'
    planned['phases'][0]['lanes'].append({'n': 2, 'text': 'no row', 'rows': []})
    planned['phases'][0]['lanes'].append({'n': 3, 'text': 'bad row', 'rows': ['W-9999']})
    planned['stages'].append({'id': 'S1', 'name': 'Stage 1', 'fleets': ['F9']})
    f = check_work(planned)
    assert any('has blocker' in x for x in f), f
    assert any('depends on moot row' in x for x in f), f
    assert any('lane 2 has no row' in x for x in f), f
    assert any('row W-9999 does not resolve' in x for x in f), f
    assert any('fleet F9 is not a phase' in x for x in f), f
    # questions: every question is answered or shown as open
    qs = [
        {'id': 'a', 'q': 'A?', 'status': 'resolved', 'lane': 'x', 'detail': 'RULED = A. yes'},
        {'id': 'b', 'q': 'B?', 'status': 'open', 'lane': 'x', 'detail': 'd',
         'options': [{'k': 'A', 't': 'one'}, {'k': 'B', 't': 'two'}]},
        {'id': 'c', 'q': 'C?', 'status': 'resolved', 'lane': 'x', 'detail': 'ruled in the text'},
    ]
    assert check_questions(qs, {'a': ('A', 'yes', '')}) == [], check_questions(qs, {'a': ('A', 'yes', '')})
    badq = [
        {'id': 'a', 'q': 'A?', 'status': 'open', 'lane': 'x', 'detail': 'never folded',
         'options': [{'k': 'A', 't': 'one'}, {'k': 'B', 't': 'two'}]},
        {'id': 'b', 'q': 'B?', 'status': 'open', 'lane': 'x', 'detail': 'd', 'options': [{'k': 'A', 't': 'one'}]},
        {'id': 'c', 'q': 'C?', 'status': 'parked', 'lane': 'x', 'detail': 'd'},
        {'id': 'c', 'q': 'C again?', 'status': 'resolved', 'lane': 'x', 'detail': ''},
    ]
    f = check_questions(badq, {'a': ('A', 'yes', ''), 'zz': ('A', 'yes', '')})
    assert any('answered in _ANS but status' in x for x in f), f
    assert any('fewer than two options' in x for x in f), f
    assert any('neither answered nor open' in x for x in f), f
    assert any('duplicate id' in x for x in f), f
    assert any('no ruling text' in x for x in f), f
    assert any('does not exist' in x for x in f), f
    assert check_questions() == [], ('the real question list failed its check', check_questions()[:10])
    # a quality check (wave QA) is not open work; the page stamp does not count it
    qa = json.loads(json.dumps(good))
    assert [is_open_work(x) for x in qa['items']] == [True, False]
    assert '1 open work items' in build_html(qa)
    qa['items'][0]['wave'] = QA_WAVE
    assert check_work(qa) == [], check_work(qa)
    assert [is_open_work(x) for x in qa['items']] == [False, False]
    assert '0 open work items' in build_html(qa)
    # the page stamp: the commit comes from git; with no git it is `head` of work.json
    assert code_head('zz', git=lambda *a: None) == ('main', 'zz')
    assert code_head('zz', git=lambda *a: {'--short=9': 'abc123def', '--abbrev-ref': 'main'}[a[1]]) == ('main', 'abc123def')
    assert code_head('zz', git=lambda *a: {'--short=9': 'abc123def', '--abbrev-ref': 'HEAD'}[a[1]]) == ('commit', 'abc123def')
    # the real file, if present, must pass
    p = os.path.join(_HERE, 'work.json')
    if os.path.exists(p):
        real = json.load(open(p, encoding='utf-8'))
        rf = check_work(real)
        assert rf == [], ('real work.json failed --check', rf[:10])
        # and it must render
        h = build_html(real)
        assert '<title>' in h and '%%DATA%%' not in h
        assert check_questions(html=h) == [], check_questions(html=h)[:10]
    print('gen_app_rubric selftest OK')


def main():
    argv = sys.argv[1:]
    if '--selftest' in argv:
        selftest()
        return
    work = load_work()
    faults = check_work(work)
    # the question check reads the page data too, so a question that the page would not carry is a fault
    qfaults = check_questions(html=build_html(work)) if not faults else check_questions()
    if '--check' in argv:
        if faults or qfaults:
            if faults:
                print('work.json FAILED --check:')
                for x in faults:
                    print('  -', x)
            if qfaults:
                print('QUESTIONS FAILED --check:')
                for x in qfaults:
                    print('  -', x)
            sys.exit(1)
        acts = [it for it in work['items'] if is_open_work(it)]
        print('work.json OK ·', len(work.get('items', [])), 'items ·', len(acts), 'open ·',
              len(work.get('phases', [])), 'phases ·', len(work.get('stages', [])), 'stages')
        print('blockers ·', ' · '.join('%s %d' % (b, sum(1 for it in acts if it.get('blocker') == b)) for b in BLOCKERS))
        print('questions OK ·', len(QUESTIONS), 'questions ·',
              sum(1 for x in QUESTIONS if x['status'] == 'resolved'), 'answered ·',
              sum(1 for x in QUESTIONS if x['status'] == 'open'), 'open on the page')
        return
    if faults or qfaults:
        print('REFUSING TO WRITE: --check failed:')
        for x in faults + qfaults:
            print('  -', x)
        sys.exit(1)
    html = build_html(work)
    out = os.path.join(_HERE, 'app_progress_rubric.html')
    with io.open(out, 'w', encoding='utf-8') as f:
        f.write(html)
    print('wrote', out, len(html), 'bytes ·', len(work.get('items', [])), 'items ·',
          len(QUESTIONS), 'questions')


if __name__ == '__main__':
    main()
