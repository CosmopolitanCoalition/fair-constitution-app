#!/usr/bin/env python3
"""
CGA — scripts/i18n/translate_run.py
The orchestrator of the mass run. One command covers every language and every
catalogue, and publishes live state so a run can be WATCHED rather than waited
on. It starts nothing without the operator: a paid provider needs --yes-spend
on THIS command, and this command passes it to each worker.

ONE COMMAND, EVERY CATALOGUE
  Each worker (translate_catalog.py, or second_pass.py with --pass second)
  takes one language through every catalogue of the run: the browser
  namespaces, the server catalogue lang/en.json, and the rows of
  run_catalogues.json (the root dictionary en.json first).

THE MODEL OF A LANGUAGE
  With --provider claude the model of each language comes from the model
  table (scripts/i18n/model_table.json, the operator's rule). --model sets one
  model for every language instead.

LANES ARE SIZED FROM THE HOST AND THE RATE LIMITS (THE LANE LAW)
  No fixed worker count. The host gives a ceiling from its cores and its free
  memory. Each model gives a ceiling from its rate limits (model_table.py,
  lanes_for_model). Languages of one model are one pile, ordered by the work
  left, drained from both ends at once: one lane takes the largest, the next
  the smallest. Models are sibling piles: lanes are split evenly between them,
  and a pile that finishes gives its lanes to the others on the next tick.
  --workers N only lowers the host ceiling.

CHUNKED, RESUMABLE, VISIBLE
  A worker commits each chunk and skips what a language already holds, so a
  kill costs one chunk. The ledger storage/app/i18n-run/run.json records each
  language: queued, running, done, failed or halted, with the worker's exit
  code and its log file. --resume runs the languages of the last ledger that
  are not done. --status prints, per language, done, left, elapsed and the
  estimate; --verbose adds the same per catalogue.

A FAILED WORKER IS A FAILED RUN
  A worker that ends with a non-zero code marks its language failed, the run
  ends with status failed, and this command ends with code 1. Worker output
  goes to storage/app/i18n-run/logs/<locale>.log.

HALT IS A FILE, AND IT IS HONOURED AT A COMMITTED BOUNDARY
  storage/app/i18n-run/halt.request — dropped by the operator's page or by
  --halt here. Workers check it between chunks. No new lane starts while it
  exists. Languages still queued stay queued for --resume.

Usage:
  python3 scripts/i18n/translate_run.py --plan --provider claude
  python3 scripts/i18n/translate_run.py --locales es,ar,hi --provider claude --yes-spend
  python3 scripts/i18n/translate_run.py --resume --yes-spend
  python3 scripts/i18n/translate_run.py --pass second --locales es --provider claude --yes-spend
  python3 scripts/i18n/translate_run.py --status --verbose
  python3 scripts/i18n/translate_run.py --halt

Options:
  --locales LIST   comma-separated codes, or `all` for every target locale
                   (registry rows with target: true; 75 non-English today)
  --pass NAME      first (translate what is missing, the default) | second
                   (read the translations again; proposals only, no write)
  --provider NAME  stub | nllb | claude | ollama (default nllb)
  --model ID       one model for every language (claude: default per language
                   from the model table; ollama: the model tag)
  --effort LEVEL   claude: low | medium | high | xhigh | max
  --workers N      lower the host ceiling to N lanes
  --force          re-translate keys a locale already holds (first pass)
  --chunk N        most strings per committed chunk (default 40)
  --device DEV     force cuda | cpu for every NLLB worker
  --yes-spend      required for --provider claude; passed to each worker
  --resume         run the languages of the last ledger that are not done;
                   ends a run that is still alive and takes it over
  --plan           print the lanes and the piles and exit; starts nothing
  --halt           request a halt and exit
  --status         print the current run state and exit
  --verbose        with --status: one line per catalogue
  --self-test      run the built-in tests of the lane logic and exit
"""

from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import model_table  # noqa: E402
import second_pass  # noqa: E402
import translate_catalog as tc  # noqa: E402

ROOT = tc.ROOT
I18N = ROOT / "resources" / "js" / "i18n"
RUN_DIR = ROOT / "storage" / "app" / "i18n-run"
WORKER_DIR = RUN_DIR / "workers"
LOG_DIR = RUN_DIR / "logs"
RUN_FILE = RUN_DIR / "run.json"
HALT_FILE = RUN_DIR / "halt.request"
HERE = Path(__file__).resolve().parent

# The worker of each pass. CGA_TRANSLATE_WORKER replaces it: the tests point it
# at a recording script to see exactly what this command passes on.
WORKERS = {"first": HERE / "translate_catalog.py", "second": HERE / "second_pass.py"}

# Providers whose worker waits on a network answer most of the time, so a core
# carries several lanes. The other providers compute on this host.
_NETWORK_BOUND = {"claude", "ollama"}
_LANES_PER_CORE = {"network": 4, "compute": 1}
_HOST_MEMORY_SHARE = 0.6


def write_atomic(path: Path, payload: dict) -> None:
    """
    Write-then-replace, and NEVER raise.

    On Windows os.replace fails with a PermissionError whenever another handle
    is open on the target — and this file is polled every 2 seconds by the
    progress endpoint, so that collision is routine, not exotic. Progress
    reporting is a mirror of the work. It must never be able to end the work.
    """
    for attempt in range(4):
        try:
            path.parent.mkdir(parents=True, exist_ok=True)
            tmp = path.with_suffix(f".{os.getpid()}.tmp")
            tmp.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
            tmp.replace(path)
            return
        except Exception:  # noqa: BLE001
            time.sleep(0.05 * (attempt + 1))
    return


def target_locales() -> list[str]:
    """The translation target set from THE registry: rows with target: true.
    English is the source, never a target."""
    return model_table.target_locales(ROOT)


def read_json(path: Path) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except Exception:  # noqa: BLE001
        return {}


def read_workers() -> list[dict]:
    if not WORKER_DIR.exists():
        return []
    rows = []
    for p in sorted(WORKER_DIR.glob("*.json")):
        row = read_json(p)
        if row:
            rows.append(row)
    return rows


def latest_worker(locale: str) -> dict:
    rows = [w for w in read_workers() if w.get("locale") == locale]
    return max(rows, key=lambda w: w.get("last_seen", 0)) if rows else {}


# ─── The host ─────────────────────────────────────────────────────────────────
def host_memory_mb() -> int | None:
    """Memory this process may use, in MB: the container limit when one is
    set, else the host's available memory. None when neither can be read."""
    try:
        raw = Path("/sys/fs/cgroup/memory.max").read_text().strip()
        if raw.isdigit():
            return int(raw) // (1024 * 1024)
    except OSError:
        pass
    try:
        for line in Path("/proc/meminfo").read_text().splitlines():
            if line.startswith("MemAvailable:"):
                return int(line.split()[1]) // 1024
    except OSError:
        pass
    if os.name == "nt":
        try:
            import ctypes

            class _Mem(ctypes.Structure):
                _fields_ = [("dwLength", ctypes.c_ulong), ("dwMemoryLoad", ctypes.c_ulong),
                            ("ullTotalPhys", ctypes.c_ulonglong), ("ullAvailPhys", ctypes.c_ulonglong),
                            ("ullTotalPageFile", ctypes.c_ulonglong), ("ullAvailPageFile", ctypes.c_ulonglong),
                            ("ullTotalVirtual", ctypes.c_ulonglong), ("ullAvailVirtual", ctypes.c_ulonglong),
                            ("ullAvailExtendedVirtual", ctypes.c_ulonglong)]

            mem = _Mem()
            mem.dwLength = ctypes.sizeof(_Mem)
            if ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(mem)):
                return int(mem.ullAvailPhys) // (1024 * 1024)
        except Exception:  # noqa: BLE001
            pass
    return None


def gpu_free_mb() -> int | None:
    """Free memory of the first GPU, from nvidia-smi. None when there is none."""
    exe = shutil.which("nvidia-smi")
    if not exe:
        return None
    try:
        out = subprocess.run([exe, "--query-gpu=memory.free", "--format=csv,noheader,nounits"],
                             capture_output=True, text=True, timeout=10).stdout.strip().splitlines()
        return int(out[0]) if out else None
    except Exception:  # noqa: BLE001
        return None


def host_lanes(provider: str, device: str | None, table: dict, *, cores: int | None = None,
               memory_mb: int | None = None, gpu_mb: int | None = None) -> dict:
    """
    The host ceiling on lanes, derived from the host. cores, memory_mb and
    gpu_mb are read from the host unless a test passes them.
      NLLB on a GPU   free GPU memory / the memory one model copy holds
      every other     min(cores x lanes per core, free memory share / the
                      memory one worker holds)
    Never below one lane: on a small host the run is slow, not refused.
    """
    appetite = table["estimate"]["worker_memory_mb"]
    cores = cores or os.cpu_count() or 1
    memory_mb = memory_mb if memory_mb is not None else host_memory_mb()
    if provider == "nllb" and device != "cpu":
        gpu = gpu_mb if gpu_mb is not None else gpu_free_mb()
        if gpu is not None:
            lanes = max(1, gpu // int(appetite["nllb_gpu_vram"]))
            return {"lanes": lanes, "basis": f"GPU: {gpu} MB free / {appetite['nllb_gpu_vram']} MB per model copy"}
    kind = "network" if provider in _NETWORK_BOUND else "compute"
    by_cores = cores * _LANES_PER_CORE[kind]
    per_worker = int(appetite["nllb_cpu"] if provider == "nllb" else appetite["default"])
    if memory_mb is None:
        return {"lanes": max(1, by_cores), "basis": f"{cores} cores x {_LANES_PER_CORE[kind]} ({kind}); memory not readable"}
    by_memory = int(memory_mb * _HOST_MEMORY_SHARE // per_worker)
    lanes = max(1, min(by_cores, by_memory))
    return {"lanes": lanes,
            "basis": f"min({cores} cores x {_LANES_PER_CORE[kind]} ({kind}), "
                     f"{memory_mb} MB x {_HOST_MEMORY_SHARE:g} / {per_worker} MB per worker)"}


# ─── The piles and the lanes ──────────────────────────────────────────────────
class Scheduler:
    """
    THE LANE LAW for this run, as a pure object the self-test drives.

    piles      {pile key: [(locale, cost), ...]}. A pile is the languages of
               one model. Each pile is ordered by cost and drained from both
               ends: its launches alternate largest, smallest, largest, ...
    pile_caps  {pile key: lanes its rate limits carry} (absent = no limit)
    host_cap   lanes the host carries, over every pile

    next() gives the next (pile, locale) to launch, or None. It picks the
    pile with the fewest running lanes that still has work and room, so
    sibling piles share the host evenly, a finished pile's lanes flow to the
    others, and a pile at its rate ceiling never blocks another pile.
    """

    def __init__(self, piles: dict[str, list[tuple[str, int]]], pile_caps: dict[str, int], host_cap: int):
        self.piles = {k: sorted(v, key=lambda e: (-e[1], e[0])) for k, v in piles.items() if v}
        self.caps = dict(pile_caps)
        self.host_cap = max(1, host_cap)
        self.running: dict[str, int] = {k: 0 for k in self.piles}
        self._from_large: dict[str, bool] = {k: True for k in self.piles}

    def queued(self) -> int:
        return sum(len(v) for v in self.piles.values())

    def running_total(self) -> int:
        return sum(self.running.values())

    def next(self) -> tuple[str, str] | None:
        if self.running_total() >= self.host_cap:
            return None
        open_piles = [k for k, v in self.piles.items()
                      if v and self.running[k] < self.caps.get(k, self.host_cap)]
        if not open_piles:
            return None
        pile = min(open_piles, key=lambda k: (self.running[k], -sum(c for _, c in self.piles[k]), k))
        entry = self.piles[pile].pop(0 if self._from_large[pile] else -1)
        self._from_large[pile] = not self._from_large[pile]
        self.running[pile] += 1
        return pile, entry[0]

    def finished(self, pile: str) -> None:
        self.running[pile] = max(0, self.running[pile] - 1)

    def remaining(self) -> list[str]:
        return [loc for v in self.piles.values() for loc, _ in v]


def outstanding(locale: str, which: str, force: bool, run_id: str | None = None) -> int:
    """Entries one language has left for a pass, over every catalogue of the
    run, by the worker's own rule."""
    total = 0
    for ns in tc.run_namespaces():
        row = tc.survey(ns, locale, force, run_id)
        total += len(second_pass.unread(locale, ns, row["second"]) if which == "second" else row["pending"])
    return total


def build_plan(locales: list[str], args, table: dict) -> dict:
    """The piles, the ceilings and the model of each language. Starts nothing."""
    chunk_chars = tc.chunk_char_budget()
    languages = {}
    piles: dict[str, list[tuple[str, int]]] = {}
    for i, loc in enumerate(locales, start=1):
        model = args.model if args.model else (
            model_table.chosen_for(loc, table) if args.provider == "claude" else None)
        cost = outstanding(loc, args.which, args.force, args.run_id)
        languages[loc] = {"state": "queued", "model": model, "outstanding": cost}
        piles.setdefault(model or args.provider, []).append((loc, cost))
        print(f"\r  counting what is left: {i}/{len(locales)} languages", end="", flush=True)
    print()
    host = host_lanes(args.provider, args.device, table)
    if args.workers:
        host = {"lanes": max(1, min(host["lanes"], args.workers)),
                "basis": host["basis"] + f"; lowered by --workers {args.workers}"}
    caps, pile_info = {}, {}
    for key, members in piles.items():
        info = {"languages": len(members), "entries": sum(c for _, c in members)}
        if args.provider == "claude":
            lane = model_table.lanes_for_model(table, key, chunk_chars=chunk_chars, chunk_strings=args.chunk)
            caps[key] = lane["lanes"]
            info.update({"rate_lanes": lane["lanes"], "bound_by": lane["bound_by"],
                         "limits": lane["limits"]})
        pile_info[key] = info
    return {"languages": languages, "piles": piles, "caps": caps, "host": host, "pile_info": pile_info}


def print_plan(plan: dict, args) -> None:
    print(f"\npass {args.which}, provider {args.provider}")
    print(f"host ceiling: {plan['host']['lanes']} lanes  ({plan['host']['basis']})")
    for key, info in plan["pile_info"].items():
        line = f"  pile {key:<20} {info['languages']:>3} languages  {info['entries']:>9,} entries"
        if "rate_lanes" in info:
            lim = info["limits"]
            line += (f"  rate ceiling {info['rate_lanes']} lanes (bound by {info['bound_by']}; "
                     f"{lim['rpm']:,} rpm, {lim['itpm']:,} itpm, {lim['otpm']:,} otpm, {lim['basis']})")
        print(line)
    total = sum(v["outstanding"] for v in plan["languages"].values())
    print(f"  total: {len(plan['languages'])} languages, {total:,} entries")


# ─── Status ───────────────────────────────────────────────────────────────────
def _clock(seconds) -> str:
    if seconds is None:
        return "-"
    seconds = int(seconds)
    return f"{seconds // 3600}h{seconds % 3600 // 60:02d}m" if seconds >= 3600 else f"{seconds // 60}m{seconds % 60:02d}s"


def status(verbose: bool = False) -> int:
    run = read_json(RUN_FILE) if RUN_FILE.exists() else {}
    workers = read_workers()
    live = [w for w in workers if time.time() - w.get("last_seen", 0) < 120
            and w.get("state") not in ("done", "failed", "halted")]
    print(f"\nrun      {run.get('status', 'none')}   pass {run.get('pass', '-')}   "
          f"provider {run.get('provider', '-')}   started {run.get('started_at_h', '-')}")
    print(f"halt     {'REQUESTED' if HALT_FILE.exists() else 'no'}")
    print(f"lanes    {len(live)} live   host ceiling {(run.get('host') or {}).get('lanes', '-')}\n")
    languages = run.get("languages") or {w["locale"]: {} for w in workers}
    print(f"  {'language':<9} {'state':<9} {'model':<18} {'done':>8} {'left':>8} {'review':>7} "
          f"{'elapsed':>8} {'estimate':>9}  catalogue")
    counts: dict[str, int] = {}
    for locale in sorted(languages):
        row = languages[locale]
        w = latest_worker(locale)
        state = row.get("state") or w.get("state", "")
        counts[state] = counts.get(state, 0) + 1
        left = w.get("left", row.get("outstanding", 0)) if w else row.get("outstanding", 0)
        print(f"  {locale:<9} {state:<9} {str(row.get('model') or w.get('model') or '-'):<18} "
              f"{w.get('done', 0):>8,} {left:>8,} {w.get('review', 0):>7,} "
              f"{_clock(w.get('elapsed')) if w else '-':>8} {_clock(w.get('eta_secs')) if w else '-':>9}  "
              f"{w.get('namespace') or '-'}"
              + (f"   exit {row['exit']}, see {row.get('log')}" if row.get("state") == "failed" else ""))
        if verbose and w:
            for ns, n in sorted((w.get("namespaces") or {}).items()):
                print(f"      {ns:<28} done {n.get('done', 0):>6,}  left {n.get('left', 0):>6,}  "
                      f"review {n.get('review', 0):>5,}  of {n.get('total', 0):>6,}")
    print("\n  " + ", ".join(f"{k or 'unknown'} {v}" for k, v in sorted(counts.items())))
    return 0


# ─── The run ──────────────────────────────────────────────────────────────────
def worker_command(locale: str, model: str | None, args) -> list[str]:
    """Exactly what one worker is started with. One owner, so the test of the
    --yes-spend defect reads the real thing."""
    worker = os.environ.get("CGA_TRANSLATE_WORKER") or str(WORKERS[args.which])
    cmd = [sys.executable, worker, "--locale", locale,
           "--provider", args.provider, "--chunk", str(args.chunk)]
    if model:
        cmd += ["--model", model]
    if args.effort:
        cmd += ["--effort", args.effort]
    if args.force and args.which == "first":
        cmd += ["--force", "--run-id", args.run_id]
    # The consent to spend is the operator's flag on THIS command. Until
    # 2026-12-23 it was never passed on: each claude worker ended with code 2
    # into a discarded stream, and the run still reported done.
    if args.provider == "claude" and args.yes_spend:
        cmd += ["--yes-spend"]
    # The orchestrator is the operator's explicit invocation, so a full
    # ollama pass through it carries the GO to each worker.
    if args.provider == "ollama" and args.which == "first":
        cmd += ["--yes-run"]
    return cmd


def run(args, table: dict) -> int:
    ledger = read_json(RUN_FILE) if args.resume else {}
    if args.resume:
        if not ledger.get("languages"):
            print("no run ledger to resume — start a run with --locales")
            return 2
        # The ledger holds the pass and its options. The consent to spend is
        # never read from a file: it is given again on this command.
        # An option typed on this command wins over the ledger.
        for key, value in (ledger.get("args") or {}).items():
            if key not in args.typed:
                setattr(args, key, value)
        locales = [loc for loc, row in ledger["languages"].items() if row.get("state") != "done"]
        if not locales:
            print("every language of the last run is done — nothing to resume")
            return 0
    else:
        locales = target_locales() if args.locales == "all" else [
            c.strip() for c in args.locales.split(",") if c.strip()]
    if not locales:
        print("no locales to run")
        return 2
    known = tc.registry()
    unknown = [loc for loc in locales if loc not in known]
    if unknown:
        print(f"not in the locale registry: {', '.join(unknown)}")
        return 2
    if args.provider == "claude" and not args.yes_spend and not args.plan:
        print("--provider claude spends money. Nothing was started.\n"
              "See the cost first: python3 scripts/i18n/translate_plan.py\n"
              "Then re-run this command with --yes-spend if that is intended.")
        return 2

    args.run_id = ledger.get("run_id") or f"run-{int(time.time())}"
    plan = build_plan(locales, args, table)
    print_plan(plan, args)
    if args.plan:
        print("\nplan only — nothing started")
        return 0

    # THE ESCAPE-HATCH LAW: a start or a resume is never blocked by the run it
    # replaces. A live orchestrator is ended first, then each worker it left on
    # a language of this run or of its own ledger. A worker commits each chunk,
    # so this costs one chunk per lane at most.
    left_running = [loc for loc, row in (read_json(RUN_FILE).get("languages") or {}).items()
                    if row.get("state") == "running"]
    lock = tc.RunLock("_orchestrator")
    try:
        for name in ["_orchestrator", *sorted(set(locales) | set(left_running))]:
            ended = tc.RunLock(name).seize()
            if ended:
                print(f"  ended an earlier process: {ended}")
    except RuntimeError as exc:
        print(exc)
        return 2
    if not lock.acquire():
        print("another run started at the same moment — nothing started here")
        return 2

    HALT_FILE.unlink(missing_ok=True)
    # A previous run's worker files are not this run's state. On a resume the
    # files of the languages that are done stay, so --status still shows them.
    if WORKER_DIR.exists():
        for p in WORKER_DIR.glob("*.json"):
            if read_json(p).get("locale") in locales or not args.resume:
                p.unlink(missing_ok=True)
    LOG_DIR.mkdir(parents=True, exist_ok=True)

    languages = dict(ledger.get("languages") or {})
    languages.update(plan["languages"])
    state = {
        "run_id": args.run_id,
        "status": "running",
        "pass": args.which,
        "started_at": time.time(),
        "started_at_h": time.strftime("%Y-%m-%d %H:%M:%S"),
        "provider": args.provider,
        "args": {"which": args.which, "provider": args.provider, "model": args.model,
                 "effort": args.effort, "force": args.force, "chunk": args.chunk,
                 "device": args.device, "workers": args.workers},
        "locales": list(languages),
        "host": plan["host"],
        "piles": plan["pile_info"],
        "workers_target": plan["host"]["lanes"],
        "workers_live": 0,
        "languages": languages,
    }
    write_atomic(RUN_FILE, state)
    print(f"\nrun {state['run_id']} — watch it at /system/translations or with --status\n")

    sched = Scheduler(plan["piles"], plan["caps"], plan["host"]["lanes"])
    running: list[tuple[str, str, subprocess.Popen, object]] = []
    # Lanes start one at a time, spread over about a minute, so a paid
    # provider sees a ramp and not a burst (its ramp limit refuses bursts).
    ramp = min(10.0, max(1.0, 60.0 / plan["host"]["lanes"])) if args.provider in _NETWORK_BOUND else 0.0
    last_launch = 0.0

    def launch(pile: str, locale: str) -> None:
        nonlocal last_launch
        row = languages[locale]
        log_path = LOG_DIR / f"{locale}.log"
        log = open(log_path, "a", encoding="utf-8")
        log.write(f"\n=== {time.strftime('%Y-%m-%d %H:%M:%S')} {state['run_id']} pass {args.which} ===\n")
        log.flush()
        env = dict(os.environ, PYTHONIOENCODING="utf-8")
        if args.device:
            env["CGA_TRANSLATE_DEVICE"] = args.device
        proc = subprocess.Popen(worker_command(locale, row.get("model"), args), cwd=str(ROOT), env=env,
                                stdout=log, stderr=subprocess.STDOUT)
        running.append((pile, locale, proc, log))
        row.update({"state": "running", "pid": proc.pid, "started_at": time.time(),
                    "log": log_path.relative_to(ROOT).as_posix()})
        last_launch = time.time()
        print(f"  + lane {locale} (pid {proc.pid}, pile {pile})", flush=True)

    def reap() -> None:
        for entry in list(running):
            pile, locale, proc, log = entry
            code = proc.poll()
            if code is None:
                continue
            running.remove(entry)
            sched.finished(pile)
            log.close()
            # By language, not by pid: a Python launcher gives its child another
            # pid, and the earlier files of this language were removed above.
            beat = latest_worker(locale)
            outcome = {0: "done", tc.HALTED_EXIT: "halted"}.get(code, "failed")
            languages[locale].update({"state": outcome, "exit": code, "finished_at": time.time(),
                                      "done": beat.get("done"), "review": beat.get("review"),
                                      "left": beat.get("left")})
            print(f"  - lane {locale} {outcome} (exit {code})"
                  + (f" — see {languages[locale]['log']}" if outcome == "failed" else ""), flush=True)

    tick = float(os.environ.get("CGA_TRANSLATE_TICK") or 2.0)
    try:
        while sched.queued() or running:
            while not HALT_FILE.exists() and time.time() - last_launch >= ramp:
                pick = sched.next()
                if pick is None:
                    break
                launch(*pick)
            if HALT_FILE.exists() and not running:
                break  # queued languages stay queued for --resume
            time.sleep(tick)
            reap()
            state["workers_live"] = len(running)
            write_atomic(RUN_FILE, state)
    except KeyboardInterrupt:
        print("\ninterrupted — requesting halt so workers park cleanly")
        HALT_FILE.write_text(str(time.time()), encoding="utf-8")
        for _, _, proc, _ in running:
            proc.wait()
        reap()

    failed = sorted(loc for loc, row in languages.items() if row.get("state") == "failed")
    if failed:
        state["status"] = "failed"
    elif HALT_FILE.exists() or any(row.get("state") in ("halted", "queued") for row in languages.values()):
        state["status"] = "halted"
    else:
        state["status"] = "done"
    state["failed"] = failed
    state["workers_live"] = 0
    state["finished_at"] = time.time()
    write_atomic(RUN_FILE, state)
    done = sum(1 for row in languages.values() if row.get("state") == "done")
    print(f"\nrun {state['status']}: {done} of {len(languages)} languages done"
          + (f"; failed: {', '.join(failed)} (logs in {LOG_DIR.relative_to(ROOT).as_posix()})" if failed else ""))
    return 1 if failed else 0


# ─── Self-test of the lane logic ──────────────────────────────────────────────
def self_test() -> int:
    cases: list[tuple[str, bool, str]] = []

    def check(label: str, ok: bool, detail: str = "") -> None:
        cases.append((label, bool(ok), detail))

    table = model_table.load()

    # Two-ended drain of one pile: largest, smallest, next largest, ...
    s = Scheduler({"m": [("a", 50), ("b", 10), ("c", 40), ("d", 20), ("e", 30)]}, {}, 5)
    order = [s.next()[1] for _ in range(5)]
    check("one pile drains from both ends", order == ["a", "b", "c", "d", "e"], str(order))

    # The smalls never stop: with one lane busy on the monster, the next lane
    # takes the smallest, not the second monster.
    s = Scheduler({"m": [("big", 900), ("big2", 800), ("tiny", 1)]}, {}, 2)
    check("the second lane takes the smallest", [s.next()[1], s.next()[1]] == ["big", "tiny"])

    # Sibling piles split the host evenly.
    s = Scheduler({"x": [("x1", 5), ("x2", 4), ("x3", 3)], "y": [("y1", 5), ("y2", 4), ("y3", 3)]}, {}, 4)
    picks = [s.next() for _ in range(4)]
    check("sibling piles split the lanes evenly", sorted(p[0] for p in picks) == ["x", "x", "y", "y"], str(picks))
    check("the host ceiling holds", s.next() is None)

    # A finished pile's lanes flow to the other pile.
    s = Scheduler({"x": [("x1", 5)], "y": [("y1", 5), ("y2", 4), ("y3", 3)]}, {}, 2)
    first = [s.next(), s.next()]
    s.finished("x")
    flowed = s.next()
    check("a finished pile gives its lane to the other", flowed is not None and flowed[0] == "y",
          f"{first} then {flowed}")

    # A pile at its rate ceiling does not block another pile.
    s = Scheduler({"slow": [("s1", 9), ("s2", 8), ("s3", 7)], "fast": [("f1", 3), ("f2", 2), ("f3", 1)]},
                  {"slow": 1}, 4)
    picks = [s.next() for _ in range(4)]
    check("a rate ceiling binds its own pile only",
          [p[0] for p in picks if p].count("slow") == 1 and [p[0] for p in picks if p].count("fast") == 3,
          str(picks))

    # Host sizing is derived, has a floor of one, and --workers is not in it.
    small = host_lanes("claude", None, table, cores=1, memory_mb=256)
    big = host_lanes("claude", None, table, cores=64, memory_mb=256000)
    check("a small host still gets one lane", small["lanes"] == 1, str(small))
    check("a large host gets more lanes than a small one", big["lanes"] > small["lanes"], str(big))
    check("a compute provider gets one lane per core at most",
          host_lanes("stub", None, table, cores=4, memory_mb=64000)["lanes"] == 4)
    check("NLLB on a GPU is sized from free GPU memory",
          host_lanes("nllb", None, table, cores=32, memory_mb=64000, gpu_mb=8000)["lanes"] == 3)
    check("NLLB on a CPU is sized from host memory",
          host_lanes("nllb", "cpu", table, cores=32, memory_mb=10000)["lanes"] == 2)

    # Rate ceilings come from the limits: more limit, more lanes.
    lo = model_table.lanes_for_model(table, "claude-fable-5-2", chunk_chars=6000, chunk_strings=40)
    os.environ["CGA_TRANSLATE_LIMITS"] = json.dumps(
        {"claude-fable-5-2": {"rpm": 4000, "itpm": 5000000, "otpm": 1000000}})
    hi = model_table.lanes_for_model(table, "claude-fable-5-2", chunk_chars=6000, chunk_strings=40)
    del os.environ["CGA_TRANSLATE_LIMITS"]
    check("the rate ceiling follows the limits", hi["lanes"] > lo["lanes"] >= 1, f"{lo} {hi}")
    check("the operator's own limits are named as the basis", hi["limits"]["basis"] == "CGA_TRANSLATE_LIMITS")

    # The --yes-spend defect: the consent reaches the worker, and only then.
    class A:
        which, provider, chunk, model, effort, force, yes_spend = "first", "claude", 40, None, None, False, True
    cmd = worker_command("es", "claude-sonnet-5-6", A)
    check("--yes-spend is passed to a claude worker", "--yes-spend" in cmd, str(cmd))
    check("the model of the language is passed", cmd[cmd.index("--model") + 1] == "claude-sonnet-5-6")
    A.yes_spend = False
    check("no --yes-spend without the operator's flag", "--yes-spend" not in worker_command("es", None, A))
    A.provider = "stub"
    A.yes_spend = True
    check("a free provider is never given --yes-spend", "--yes-spend" not in worker_command("es", None, A))

    failed = [c for c in cases if not c[1]]
    for label, ok, detail in cases:
        print(f"  {'ok  ' if ok else 'FAIL'}  {label}" + (f"   [{detail}]" if not ok and detail else ""))
    print(f"\n  {len(cases) - len(failed)}/{len(cases)} passed")
    return 1 if failed else 0


def main() -> int:
    if "--self-test" in sys.argv:
        return self_test()
    ap = argparse.ArgumentParser(description="Run the translation lanes and publish live state.")
    ap.add_argument("--locales", default="all")
    ap.add_argument("--pass", dest="which", default="first", choices=["first", "second"])
    ap.add_argument("--provider", default="nllb", choices=["stub", "nllb", "claude", "ollama"])
    ap.add_argument("--model", help="one model for every language (claude: default per language from the model table)")
    ap.add_argument("--effort", choices=["low", "medium", "high", "xhigh", "max"])
    ap.add_argument("--workers", type=int, help="lower the host ceiling to N lanes")
    ap.add_argument("--chunk", type=int, default=40)
    ap.add_argument("--device", choices=["cuda", "cpu"])
    ap.add_argument("--force", action="store_true",
                    help="re-translate keys a locale already holds (passed to each worker)")
    ap.add_argument("--yes-spend", action="store_true",
                    help="required for --provider claude; passed to each worker")
    ap.add_argument("--resume", action="store_true")
    ap.add_argument("--plan", action="store_true")
    ap.add_argument("--halt", action="store_true")
    ap.add_argument("--status", action="store_true")
    ap.add_argument("--verbose", action="store_true")
    args = ap.parse_args()
    args.typed = {k for k, v in vars(args).items() if v != ap.get_default(k)}

    if args.status:
        return status(args.verbose)

    if args.halt:
        RUN_DIR.mkdir(parents=True, exist_ok=True)
        HALT_FILE.write_text(str(time.time()), encoding="utf-8")
        print("halt requested — workers park at their next committed chunk boundary")
        return 0

    try:
        table = model_table.load()
    except model_table.TableError as exc:
        print(exc)
        return 2
    return run(args, table)


if __name__ == "__main__":
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
