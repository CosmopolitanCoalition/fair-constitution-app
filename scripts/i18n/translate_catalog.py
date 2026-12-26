#!/usr/bin/env python3
"""
CGA — scripts/i18n/translate_catalog.py
The machine first pass. Turns the English catalogs into other languages.

THE GOAL THIS SERVES: a person opens the application and reads it in their own
language. Everything else in this lane exists to make this step correct and
repeatable.

RESUMABLE BY CONSTRUCTION (THE ETL RULE). Work is committed per bounded chunk,
progress is visible while it runs, and a re-run skips what is already done — so
halting it costs at most one chunk, never the pass.

PROVIDERS (--provider):
  stub    deterministic, offline, no model. Marks each string so nobody can
          mistake it for a translation. Exists so the chain can be proven and
          pinned without a GPU or an API key.
  nllb    local NLLB-200 on this box. Free, private, the settled default.
  claude  A Claude model. The model of each language comes from the model
          table (scripts/i18n/model_table.py), or from --model. Costs money;
          refuses to run without an explicit --yes-spend, because spending is
          the operator's call and not a side effect of a default.

CATALOGUES. One run covers every English catalogue: the browser namespaces
(locales/en/*.json), the server catalogue (lang/en.json), and each row of
scripts/i18n/run_catalogues.json (the root dictionary en.json is the first).

WHAT IT WILL NOT DO
  - overwrite a human-reviewed or locked string (status lives in the meta tree)
  - translate an ID token (R-/WF-/F-/I-/CLK-) or an Art. …/§ citation
  - emit a message whose {placeholders} differ from the source
  - emit a message vue-i18n cannot compile
  - emit a message with a lost plural form, a lost HTML tag or a left-over marker
    (scripts/i18n/text_checks.py holds these checks)
  Any of those means the string is SKIPPED and reported, never shipped broken.

Usage:
  python3 scripts/i18n/translate_catalog.py --locale es --dry-run
  python3 scripts/i18n/translate_catalog.py --locale es --provider nllb
  python3 scripts/i18n/translate_catalog.py --locale es --namespace auth --limit 20

Options:
  --locale CODE      target locale (required)
  --namespace NS     restrict to one namespace (default: all)
  --provider NAME    stub | nllb | claude          (default: stub)
  --limit N          stop after N new strings (smoke runs)
  --chunk N          most strings per committed chunk (default: 40). A chunk
                     also ends at a character budget, so long texts make
                     smaller chunks.
  --model ID         the model (claude: default from the model table)
  --effort LEVEL     claude: low | medium | high | xhigh | max (default: the
                     model's own default)
  --dry-run          translate nothing; report what a run would do
  --force            re-translate strings already carrying a machine value. A string
                     whose English changed after its translation is open without it.
  --yes-spend        required for --provider claude
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import platform
import re
import signal
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import text_checks  # noqa: E402

# CGA_I18N_ROOT points the whole tool at another tree. The tests use it to run
# the real worker on a small fixture; nothing else sets it.
ROOT = Path(os.environ.get("CGA_I18N_ROOT") or Path(__file__).resolve().parents[2])
I18N = ROOT / "resources" / "js" / "i18n"
LOCALES_DIR = I18N / "locales"
META_DIR = I18N / "meta"
REGISTRY_JS = I18N / "locales.generated.js"

# The Laravel PHP string catalog. PHP-produced user strings reach the page
# through Laravel's own translator: lang/en.json keyed by the English string,
# lang/<locale>.json the translated catalog. It is one more translation
# namespace. Its files live in the Laravel lang/ directory, not under
# locales/<locale>/, and each per-locale file is flat with the English string
# as the key. LANG_NS names it in the same namespace lists the JS catalogs use.
LANG_NS = "lang"
LANG_DIR = ROOT / "lang"

# Catalogues joined to the run by a row of run_catalogues.json. The root
# dictionary (resources/js/i18n/en.json) is the first row: before this join only
# translate_monolith.py read it, one language per call, and the mass run never
# picked up a new or changed root entry.
RUN_CATALOGUES = Path(__file__).with_name("run_catalogues.json")


_REGISTRY_CACHE: dict = {}


def extra_catalogues() -> dict[str, dict]:
    """ns -> row of run_catalogues.json. Read again only when the file changes:
    the report asks for it thousands of times."""
    try:
        stamp = RUN_CATALOGUES.stat().st_mtime_ns
    except OSError:
        return {}
    if _REGISTRY_CACHE.get("stamp") != stamp:
        # A list that does not read is an error, never an empty list: an empty
        # list would leave the root dictionary out of the run with no word.
        rows = json.loads(RUN_CATALOGUES.read_text(encoding="utf-8"))["catalogues"]
        _REGISTRY_CACHE["stamp"] = stamp
        _REGISTRY_CACHE["rows"] = {r["ns"]: r for r in rows
                                   if r.get("ns") and r.get("english") and r.get("target")}
    return _REGISTRY_CACHE["rows"]


_ENGLISH_CACHE: dict = {}


def english_catalog(ns: str) -> dict:
    """The English catalogue of a namespace as a flat map. Read once per
    process and again only when the file changes: every language reads the
    same English."""
    path = english_source(ns, LOCALES_DIR)
    try:
        stamp = path.stat().st_mtime_ns
    except OSError:
        return {}
    hit = _ENGLISH_CACHE.get(ns)
    if hit is None or hit[0] != (str(path), stamp):
        hit = _ENGLISH_CACHE[ns] = ((str(path), stamp), read_catalog(ns, path))
    return hit[1]


def flatten(d: dict, prefix: str = "") -> dict[str, str]:
    """Nested dictionary -> {'nav.home': 'Home', ...} (string leaves only)."""
    out: dict[str, str] = {}
    for k, v in d.items():
        key = f"{prefix}{k}"
        if isinstance(v, dict):
            out.update(flatten(v, key + "."))
        elif isinstance(v, str):
            out[key] = v
    return out


def unflatten(flat: dict[str, str], order: list[str] | None = None) -> dict:
    """{'nav.home': 'Home'} -> {'nav': {'home': 'Home'}}. Keys follow `order`
    (the English file) first, so a written file keeps the English layout."""
    root: dict = {}
    keys = [k for k in (order or []) if k in flat] + [k for k in flat if k not in set(order or [])]
    for dotted in keys:
        node = root
        parts = dotted.split(".")
        for part in parts[:-1]:
            nxt = node.get(part)
            if not isinstance(nxt, dict):
                nxt = node[part] = {}
            node = nxt
        node[parts[-1]] = flat[dotted]
    return root


def read_catalog(ns: str, path: Path) -> dict:
    """A catalogue file as a flat key -> text map, whatever its shape on disk."""
    data = load(path)
    row = extra_catalogues().get(ns)
    if row and row.get("shape") == "nested":
        return flatten(data)
    return data


def write_catalog(ns: str, path: Path, flat: dict, english: dict | None = None) -> None:
    """Write a flat key -> text map in the shape the catalogue has on disk."""
    row = extra_catalogues().get(ns)
    if row is None:
        dump(path, flat)
        return
    order = list(english or {})
    if row.get("shape") == "nested":
        body = unflatten(flat, order)
    else:
        body = {k: flat[k] for k in order if k in flat}
        body.update({k: v for k, v in flat.items() if k not in body})
    commit_text(path, json.dumps(body, ensure_ascii=False, indent=int(row.get("indent", 2))) + "\n")


def english_source(ns: str, locales_dir: Path, lang_dir: Path | None = None) -> Path:
    """The English catalog file for a namespace. lang resolves to lang/en.json."""
    if ns == LANG_NS:
        return (lang_dir or LANG_DIR) / "en.json"
    row = extra_catalogues().get(ns)
    if row:
        return ROOT / row["english"]
    return locales_dir / "en" / f"{ns}.json"


def locale_catalog(ns: str, locale: str, locales_dir: Path,
                   lang_dir: Path | None = None) -> Path:
    """The per-locale catalog file for a namespace. lang resolves to lang/<locale>.json."""
    if ns == LANG_NS:
        return (lang_dir or LANG_DIR) / f"{locale}.json"
    row = extra_catalogues().get(ns)
    if row:
        return ROOT / row["target"].replace("{locale}", locale)
    return locales_dir / locale / f"{ns}.json"


def list_namespaces(locales_dir: Path, only: str | None = None,
                    lang_dir: Path | None = None, extras: bool = False) -> list[str]:
    """
    Every namespace with an English catalog: the JS locale namespaces plus the
    Laravel lang catalog when lang/en.json exists. A single --namespace restricts
    to that one. The lang namespace is appended, not sorted in, so the JS order
    is untouched and lang is absent when the PHP catalog has not been created.

    extras=True adds the rows of run_catalogues.json whose English file exists
    (the root dictionary first). The run and the dry-run report pass it; the
    language package export keeps its own layout and does not.
    """
    if only:
        return [only]
    en_dir = locales_dir / "en"
    names = sorted(p.stem for p in en_dir.glob("*.json")) if en_dir.exists() else []
    ld = lang_dir or LANG_DIR
    if (ld / "en.json").exists():
        names.append(LANG_NS)
    if extras:
        for ns, row in extra_catalogues().items():
            if ns not in names and (ROOT / row["english"]).exists():
                names.append(ns)
    return names


def run_namespaces(only: str | None = None) -> list[str]:
    """THE list of catalogues of the run. One owner: the worker, the
    orchestrator's counts and the dry-run report all call this."""
    return list_namespaces(LOCALES_DIR, only, extras=True)


def forced_path(run_id: str, locale: str, ns: str) -> Path:
    """The keys a forced run has translated again. Without this mark a resumed
    --force run would translate, and pay for, the same strings again."""
    return RUN_DIR / "forced" / run_id / locale / f"{ns}.json"


# ─── The source mark of a translation ─────────────────────────────────────────
# A catalogue holds the translation and not the English it was made from. The
# mark keeps that: resources/js/i18n/source/<locale>/<namespace>.txt, one line
# for each text, sorted, twelve characters: 6 of the key's hash (4 gave two keys of one
# catalogue the same mark), 3 of the English, 3 of the translation. A change of
# one text changes one line.
#   the translation differs from the mark   another hand wrote it since: no claim
#   the English differs from the mark       the English changed: the text is open
# A text without a mark has no claim either. The server catalogue has no marks:
# its key is the English text, so a changed text is a new key.
SOURCE_DIR = I18N / "source"
KEY_CHARS = 6


def _short_hash(text: str, n: int) -> str:
    return base64.urlsafe_b64encode(hashlib.sha1(text.encode("utf-8")).digest()).decode("ascii")[:n]


def source_path(ns: str, locale: str, root: Path | None = None) -> Path:
    return (root or SOURCE_DIR) / locale / f"{ns}.txt"


def read_marks(ns: str, locale: str, root: Path | None = None) -> dict[str, str]:
    path = source_path(ns, locale, root)
    if ns == LANG_NS or not path.exists():
        return {}
    lines = path.read_text(encoding="ascii", errors="replace").split()
    return {line[:KEY_CHARS]: line[KEY_CHARS:] for line in lines if len(line) == KEY_CHARS + 6}


def english_changed(marks: dict[str, str], key: str, english: str, current: str) -> bool:
    """True when the held translation was made from another English text."""
    mark = marks.get(_short_hash(key, KEY_CHARS)) if marks else None
    return bool(mark) and mark[3:] == _short_hash(current, 3) and mark[:3] != _short_hash(english, 3)


def mark_source(ns: str, locale: str, written: dict[str, tuple[str, str]],
                root: Path | None = None) -> None:
    """Keep the English each written translation was made from: key -> (english, translation)."""
    if ns == LANG_NS or not written:
        return
    marks = read_marks(ns, locale, root)
    marks.update({_short_hash(key, KEY_CHARS): _short_hash(en, 3) + _short_hash(new, 3)
                  for key, (en, new) in written.items()})
    commit_text(source_path(ns, locale, root), "".join(f"{k}{v}\n" for k, v in sorted(marks.items())))


def survey(ns: str, locale: str, force: bool = False, run_id: str | None = None) -> dict:
    """
    One catalogue of one language, read once: what a first pass would
    translate and what a second pass would read again. THE one owner of both
    rules.
      first pass   a reviewed or locked string is kept; a key the language
                   already holds is kept unless force; with force and a run
                   id, a key that run translated already is kept too; a held
                   key whose English changed since its translation is open
      second pass  each string the language holds, that a person has not
                   reviewed or locked, and that differs from the English (a
                   value equal to the English is a copied citation or term)
    """
    english = english_catalog(ns)
    # A file that is present and does not read stops the language. Read as
    # empty, it would be translated whole again and overwritten.
    for path in (locale_catalog(ns, locale, LOCALES_DIR), META_DIR / locale / f"{ns}.json"):
        refuse_broken(path)
    target = read_catalog(ns, locale_catalog(ns, locale, LOCALES_DIR))
    meta = load(META_DIR / locale / f"{ns}.json")
    again = set(load(forced_path(run_id, locale, ns)).get("keys", [])) if force and run_id else set()
    marks = read_marks(ns, locale)
    changed: list[str] = []
    pending: list[tuple[str, str]] = []
    second: list[tuple[str, str, str]] = []
    kept = 0
    for key, text in english.items():
        if not isinstance(text, str):
            continue
        protected = meta.get(key, {}).get("status") in PROTECTED_STATUS
        current = target.get(key)
        stale = isinstance(current, str) and english_changed(marks, key, text, current)
        if stale:
            changed.append(key)     # a protected one is reported, never opened
        if protected or (key in target and not stale and (not force or key in again)):
            kept += 1
        else:
            pending.append((key, text))
        if (not protected and isinstance(current, str) and current.strip() and current != text):
            second.append((key, text, current))
    return {"pending": pending, "second": second, "kept": kept, "changed": changed,
            "english": english, "target": target, "meta": meta}


def pending_entries(ns: str, locale: str, force: bool = False,
                    run_id: str | None = None) -> tuple[list[tuple[str, str]], int, dict, dict, dict]:
    """What a first pass would translate: (pending, kept, english, target, meta)."""
    row = survey(ns, locale, force, run_id)
    return row["pending"], row["kept"], row["english"], row["target"], row["meta"]


def second_pass_entries(ns: str, locale: str) -> list[tuple[str, str, str]]:
    """What a second pass would read again: (key, english, current)."""
    return survey(ns, locale)["second"]


# Characters of English source one request may carry. Derived, not fixed: the
# reply cap of a request (MAX_REPLY_TOKENS) times the share of it one chunk may
# plan to use, times the characters one reply token is worth at the most
# expanding scripts. CGA_TRANSLATE_CHUNK_CHARS overrides it.
MAX_REPLY_TOKENS = 16000
_REPLY_SHARE = 0.35
_SOURCE_CHARS_PER_REPLY_TOKEN = 1.2


def chunk_char_budget() -> int:
    env = os.environ.get("CGA_TRANSLATE_CHUNK_CHARS")
    if env and env.isdigit() and int(env) > 0:
        return int(env)
    return int(MAX_REPLY_TOKENS * _REPLY_SHARE * _SOURCE_CHARS_PER_REPLY_TOKEN)


def chunks(pending: list, max_strings: int, max_chars: int | None = None, text_of=lambda e: e[1]):
    """Bounded units of work: at most max_strings entries and at most max_chars
    of source text each. One entry longer than the budget is a chunk alone."""
    budget = max_chars or chunk_char_budget()
    batch: list = []
    size = 0
    for entry in pending:
        n = len(text_of(entry))
        if batch and (len(batch) >= max(1, max_strings) or size + n > budget):
            yield batch
            batch, size = [], 0
        batch.append(entry)
        size += n
    if batch:
        yield batch

# Live run state. Same shape as the ETL supervisor's control directory: plain
# JSON written atomically, one file per worker, so the UI can watch a run
# WITHOUT the workers needing a database, a queue, or a lock server. The halt
# flag is a file the operator's page drops; workers check it at every chunk
# boundary — the pull-engine posture in the cheapest form that is still honest.
RUN_DIR = ROOT / "storage" / "app" / "i18n-run"
WORKER_DIR = RUN_DIR / "workers"
HALT_FILE = RUN_DIR / "halt.request"


def _write_atomic(path: Path, payload: dict) -> None:
    """Write-then-replace: a reader never sees a half-written file."""
    # Per-process tmp name: two workers writing at once must not fight over one
    # scratch file. Retried, then abandoned — on Windows os.replace fails while
    # any reader holds the target, and the progress endpoint polls every 2s, so
    # a collision is routine. A dropped frame costs nothing; a raised exception
    # would cost the run.
    for attempt in range(4):
        try:
            path.parent.mkdir(parents=True, exist_ok=True)
            tmp = path.with_suffix(f".{os.getpid()}.tmp")
            tmp.write_text(json.dumps(payload, ensure_ascii=False), encoding="utf-8")
            tmp.replace(path)
            return
        except Exception:  # noqa: BLE001
            time.sleep(0.05 * (attempt + 1))


def commit_text(path: Path, text: str) -> None:
    """
    Commit one file of real work: write-then-replace, retried, and RAISED when
    it cannot be done. A kill in the middle leaves the old file whole, so it
    costs one chunk and never a catalogue. _write_atomic is for progress only:
    it drops a frame in silence, and work must never be dropped in silence.
    LF on every host: the catalogues are LF in the repo.
    """
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f"{path.name}.{os.getpid()}.tmp")
    try:
        with open(tmp, "w", encoding="utf-8", newline="\n") as fh:
            fh.write(text)
        for attempt in range(8):
            try:
                os.replace(tmp, path)
                return
            except PermissionError:          # Windows: a reader holds the file
                if attempt == 7:
                    raise
                time.sleep(0.05 * (attempt + 1))
    finally:
        tmp.unlink(missing_ok=True)


def commit_json(path: Path, obj: dict) -> None:
    commit_text(path, json.dumps(obj, ensure_ascii=False, indent=2) + "\n")


def refuse_broken(path: Path) -> None:
    """Raise when a JSON file is present and cannot be read."""
    if path.exists():
        try:
            json.loads(path.read_text(encoding="utf-8"))
        except json.JSONDecodeError as exc:
            raise ValueError(f"{path} is not valid JSON ({exc}). Restore the file, then run again.") from exc


def halted() -> bool:
    return HALT_FILE.exists()


# The exit code of a worker that parked on a halt. Its own code, so the
# orchestrator never reads a parked language as a done one.
HALTED_EXIT = 75


# ─── One worker per language ──────────────────────────────────────────────────
class RunLock:
    """
    One holder per name (a language, or the orchestrator). Two workers on one
    language would pay twice and overwrite each other's catalogue. The lock is
    the operating system's, so a killed process gives it up by itself and no
    stale file can block a later run. The file beside it names the holder.
    """

    def __init__(self, name: str):
        self.path = RUN_DIR / "locks" / f"{name}.lock"
        self.holder_path = RUN_DIR / "locks" / f"{name}.holder.json"
        self.fh = None

    def acquire(self) -> bool:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        fh = open(self.path, "a+b")
        try:
            if os.name == "nt":
                import msvcrt

                fh.seek(0)
                msvcrt.locking(fh.fileno(), msvcrt.LK_NBLCK, 1)
            else:
                import fcntl

                fcntl.flock(fh.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            fh.close()
            return False
        self.fh = fh
        _write_atomic(self.holder_path, {"pid": os.getpid(), "host": platform.node(), "at": time.time()})
        return True

    def release(self) -> None:
        if self.fh is not None:
            self.fh.close()
            self.fh = None

    def seize(self) -> str | None:
        """
        End a live holder so a resume is never blocked by the run it recovers.
        Returns what was ended, or None when nobody held the lock. A holder on
        another host cannot be ended from here: that raises, with the way out.
        """
        if self.acquire():
            self.release()
            return None
        row = load(self.holder_path)
        if row.get("host") != platform.node() or not row.get("pid"):
            raise RuntimeError(f"{self.path.stem} is held by a process on host {row.get('host', 'unknown')}. "
                               "Stop it with translate_run.py --halt, then run again.")
        pid = int(row["pid"])
        for sig in (signal.SIGTERM, getattr(signal, "SIGKILL", signal.SIGTERM)):
            try:
                os.kill(pid, sig)
            except OSError:
                pass                          # it ended by itself
            for _ in range(50):
                if self.acquire():
                    self.release()
                    return f"{self.path.stem} (pid {pid})"
                time.sleep(0.1)
        raise RuntimeError(f"{self.path.stem}: pid {pid} did not end")

# ─── Rails ────────────────────────────────────────────────────────────────────
# Reserved by vue-i18n. A translated message must not invent or lose these.
PLACEHOLDER = re.compile(r"(?<!\{')\{([A-Za-z_$][\w$]*)\}")
# Laravel replacement tokens in the lang namespace (lang/<locale>.json):
# ":attribute", ":Attribute", ":min". A colon inside a word (https://, ::),
# before a digit (10:30) or before a space ("Note: ...") is not a token.
# ASCII-only token bodies and boundaries: an inflecting language attaches its
# case or particle straight to the token (Korean :count개, Armenian CLK-06-ը),
# and \w or \b would swallow the suffix into the token and reject a correct
# translation (714 ID and 252 Laravel rejections after the 2026-09-16 pass).
LARAVEL_TOKEN = re.compile(r"(?<![A-Za-z0-9_:]):[A-Za-z_][A-Za-z0-9_]*")
ID_TOKEN = re.compile(r"(?<![A-Za-z0-9])(?:R|WF|F|I|CLK)-(?![A-Z][a-z])[\dA-Z]+(?:-[\dA-Z]+)*(?![0-9A-Z])")

def id_tokens_of(source: str, out: str) -> list[str]:
    """The ID tokens of a translation. Zulu puts "I-" before a noun: "I-PIN" is "the PIN", no token,
    when the English holds PIN and holds no I-PIN."""
    found = []
    for t in ID_TOKEN.findall(out):
        if t.startswith("I-") and t not in source and t[2:] in source:
            t = t[2:]           # the token behind the prefix, or a plain abbreviation
            if not ID_TOKEN.fullmatch(t):
                continue
        found.append(t)
    return found


# Citations carry section RANGES with an en-dash in this repo's copy
# ("Art. V §1–2 · CLK-05"), and a regex that stops at §1 leaves "–2" exposed to
# the model, which then "translates" it. Match the whole citation or none of it.
CITATION = re.compile(
    r"Art\.\s*[IVXLC]+"
    r"(?:\s*§+\s*\d+(?:\s*[–—-]\s*\d+)?(?:\s*,\s*\d+)*)?"
)
ESCAPED = re.compile(r"\{'[|{}@]'\}")

# ─── Word lists: the words a person SAYS ──────────────────────────────────────
# A key named spoken_words_* (c_flow.json, c_spoken.json) is not a sentence. It is
# a list of the ways a person says one thing, in the list form that
# App\Services\Flows\Spoken\SpokenLexicon reads:
#     entries apart by ";"      "(a|b)" one of      "[a|b]" may be left out
#     "{name}" a place for words of the person      "words=value" a table row
# A word-for-word translation of such a list is wrong: the target language says
# the thing in its own ways, with its own count of ways. So the model gets its
# own rules (WORD_LIST_RULES), the right side of "=" is hidden from it like every
# other token, and the check is the form of the list (qa_word_list), not the
# sentence rails.
WORD_LIST_PREFIX = "spoken_words_"
LIST_VALUE = re.compile(r"=\s*([^;=]*?)(?=\s*(?:;|$))")
_LIST_PLACE = re.compile(r"\{[A-Za-z_]+\}")
_LIST_BODY = re.compile(r"[;|=()\[\]{}]")

WORD_LIST_RULES = (
    "Each input string is a LIST of the ways a person SAYS one thing aloud to a "
    "voice assistant. It is not a sentence. Rules, all mandatory:\n"
    "1. Entries are apart by a semicolon. Write the natural ways a native speaker "
    "says the same thing in the target language. The count of entries may differ "
    "from the English list. Give the common everyday ways, the short ways first. "
    "Do not translate word for word.\n"
    "2. Keep the form of the list: \"(a|b)\" means one of the words, \"[a|b]\" "
    "means words that may be left out. Use the same signs for the variants of the "
    "target language. Every bracket that opens must close. Do not put a bracket "
    "inside a bracket.\n"
    "3. Write lower case words with no punctuation marks, the way speech "
    "recognition returns them. Keep the letters and accents of the language.\n"
    "4. Keep every {placeholder} exactly as written, in each entry that needs it, "
    "at the place the target language puts those words. An entry with "
    "{placeholder} in English needs at least one entry with it in the output.\n"
    "5. Keep every bracketed marker like [0] or [12] exactly as written. An entry "
    "of the form \"words=[0]\" is a table row: translate the words on the left, "
    "keep \"=[0]\" on the right, and keep one row at least for every marker. Give "
    "more rows with the same marker when the language has more words for it.\n"
    "6. An entry of one word stays an entry of spoken words. Never answer with an "
    "explanation. When every English entry confirms an act (\"i confirm; yes i do\"), "
    "give only words that confirm just as clearly. A placeholder that touches a word "
    "(\"{name}timer\") may be empty: keep it so, or write the word alone as one more "
    "entry.\n"
    "7. In a script that writes no space between words (Chinese, Japanese, Thai, Lao, "
    "Khmer, Burmese) write no space around a group or a {placeholder} either: "
    "\"{name}を(つけて|オンにして)\". The words are heard with and without a space there. "
    "The words are found inside other words in such a script, so do not give an entry of "
    "one letter that is a part of many other words, except in a table of numbers.\n"
    "8. Write digits as 0 to 9. The digits of every script are read. One usual spelling "
    "of a word is enough: the letters speech recognition mixes (Arabic أ إ آ ا, ة ه, ى ي, "
    "Persian ک ك, Hindi nukta and chandrabindu, Russian ё) are read as the same.\n"
    "9. Clock and length tables hold the way of the language, not the English way. The "
    "value of a row of time_beside is the minutes added to {hour}: English \"half past "
    "{hour}=30\", German \"halb {hour}=-30\", Russian \"половина {hour}=-30\", Hindi "
    "\"साढ़े {hour}=30\". A row with no {hour} is a whole time in minutes: Hindi \"डेढ़=90\". "
    "clock_hours holds the hour words when they differ from the numbers (Russian "
    "\"восьмого=8\", Arabic \"السابعة=7\"). number_tens_ones gives the order of a number: "
    "English \"{tens} {ones}\", German \"{ones}und{tens}\", Chinese \"{tens}{ones}\". A list "
    "whose name ends with _whole holds whole sentences in the order of the language.\n"
)


def is_word_list(key: str | None) -> bool:
    """True for a key of words a person says: the last part of the key starts with spoken_words_."""
    return bool(key) and str(key).rsplit(".", 1)[-1].startswith(WORD_LIST_PREFIX)


def word_list_entries(text: str) -> list[str]:
    return [e.strip() for e in str(text).split(";") if e.strip()]


def word_list_error(text: str) -> str | None:
    """
    The reason a list does not read, or None. The same reading as
    SpokenLexicon::compile: groups do not nest, every group closes, no group is
    empty, a place is {letters}, a table row holds one "=" with words on the left
    and a value on the right.
    """
    entries = word_list_entries(text)
    if not entries:
        return "word list holds no entry"
    for entry in entries:
        left = entry
        if "=" in entry:
            left, _, value = entry.partition("=")
            if "=" in value or not value.strip() or not left.strip():
                return f"word list table row does not read: {entry[:40]}"
            if _LIST_BODY.search(value):
                return f"word list table value holds a list sign: {entry[:40]}"
        closer = None
        fill = 0
        i = 0
        while i < len(left):
            ch = left[i]
            if ch == "{":
                m = _LIST_PLACE.match(left, i)
                if not m or closer is not None:
                    return f"word list place does not read: {entry[:40]}"
                i = m.end()
                fill += 1
                continue
            if ch in "([":
                if closer is not None:
                    return f"word list group inside a group: {entry[:40]}"
                closer, fill = (")" if ch == "(" else "]"), 0
            elif ch in ")]":
                if closer != ch or fill == 0:
                    return f"word list group does not close: {entry[:40]}"
                closer = None
            elif ch == "|":
                if closer is None or fill == 0:
                    return f"word list choice outside a group or empty: {entry[:40]}"
                fill = 0
            elif ch == "}":
                return f"word list place does not read: {entry[:40]}"
            elif not ch.isspace():
                fill += 1
            i += 1
        if closer is not None or (closer is None and left.rstrip().endswith("|")):
            return f"word list group does not close: {entry[:40]}"
        if not re.sub(r"[()\[\]|\s]", "", left):
            return f"word list entry holds no word: {entry[:40]}"
    return None


# The tables of numbers a person says inside a longer sentence. English makes "twenty five" of two rows. Another
# language writes one word ("veinticinco") or a word between ("treinta y cinco"), so its table may hold more numbers.
NUMBER_TABLES = {"spoken_words_length_ones", "spoken_words_length_tens", "spoken_words_length_units",
                 "spoken_words_time_numbers", "spoken_words_command_numbers", "spoken_words_clock_hours"}
# The tables whose rows are the phrases of one language, with a count of minutes or seconds as the value. English
# says "half past seven" (30), German "halb acht" (-30), Hindi has a word for one hour and a half (90). Any row of
# the language is right, and a row of English that the language does not have may be missing.
OWN_ROW_TABLES = {"spoken_words_time_beside", "spoken_words_length_whole"}
# "{name}timer": a place that touches a word may be empty.
_GLUED_PLACE = re.compile(r"\{[A-Za-z_]+\}(?=[^\s;])|(?<=[^\s;])\{[A-Za-z_]+\}")


def qa_word_list(source: str, out: str | None, key: str | None = None) -> str | None:
    """
    The check of a translated word list. The form must read. The places and the
    table values of the English list must all be there, and no other. The count
    of entries is free: a language says a thing in its own count of ways.
    Two more things are free: a table of NUMBER_TABLES may hold more whole
    numbers, and an entry may leave out a place that touches a word in English.
    """
    if out is None:
        return "provider returned nothing"
    out = out.strip()
    if not _measure(out):
        return "empty"
    if re.search(r"\[\s*\d+\s*\]", out):
        return "word list holds a marker that was not put back"
    reason = word_list_error(out)
    if reason:
        return reason
    src_e, out_e = word_list_entries(source), word_list_entries(out)
    src_table = [e for e in src_e if "=" in e]
    if src_table:
        if len(src_table) != len(src_e):
            return None if all("=" in e for e in out_e if "=" in e) and _values(src_e) == _values(out_e) else "word list table values altered"
        if any("=" not in e for e in out_e):
            return "word list table row lost its value"
        more = _values(out_e) - _values(src_e)
        if str(key).rsplit(".", 1)[-1] in OWN_ROW_TABLES:
            if not all(re.fullmatch(r"-?\d{1,5}", v) for v in _values(out_e)):
                return "word list table values altered"
        elif _values(src_e) - _values(out_e) or (more and not (
                str(key).rsplit(".", 1)[-1] in NUMBER_TABLES and all(re.fullmatch(r"\d{1,4}", v) for v in more))):
            return "word list table values altered"
    elif any("=" in e for e in out_e):
        return "word list gained a table row"
    places = lambda entries: {tuple(sorted(_LIST_PLACE.findall(e))) for e in entries}  # noqa: E731
    # The entries of English, and the same entries with an empty place where the place touches a word.
    want = places(src_e)
    free = want | places([_GLUED_PLACE.sub("", e) for e in src_e])
    if (want - {()}) - places(out_e) or (places(out_e) - {()}) - free:
        return "placeholder mismatch"
    if () in places(out_e) and () not in free:
        return "word list entry lost its placeholder"
    # A short English command has many spoken forms elsewhere: Spanish says it with tú, with usted and with the infinitive.
    if len(_measure(out)) > max(900, len(_measure(source)) * 12):
        return "implausible length"
    return None


def _values(entries: list[str]) -> set[str]:
    return {e.partition("=")[2].strip() for e in entries if "=" in e}


# Status values that a machine pass must never touch.
PROTECTED_STATUS = {"reviewed", "locked"}


def registry() -> dict[str, dict]:
    """Locale metadata from THE registry (scripts/i18n/languages.py output)."""
    src = REGISTRY_JS.read_text(encoding="utf-8")
    rows = {}
    for m in re.finditer(r"\{ code: \"([\w-]+)\",(.*?)\}", src):
        code, rest = m.group(1), m.group(2)
        def field(name, default=""):
            mm = re.search(rf'{name}: "([^"]*)"', rest)
            return mm.group(1) if mm else default
        rows[code] = {
            "code": code,
            "name": field("name"),
            "endonym": field("endonym"),
            "dir": field("dir", "ltr"),
            "script": field("script"),
            "plural": field("pluralFamily"),
        }
    return rows


# NLLB uses its own FLORES-200 tags, not BCP-47.
NLLB_TAG = {
    "es": "spa_Latn", "fr": "fra_Latn", "pt": "por_Latn", "de": "deu_Latn",
    "it": "ita_Latn", "nl": "nld_Latn", "ar": "arb_Arab", "hi": "hin_Deva",
    "bn": "ben_Beng", "ur": "urd_Arab", "fa": "pes_Arab", "ru": "rus_Cyrl",
    "uk": "ukr_Cyrl", "pl": "pol_Latn", "tr": "tur_Latn", "vi": "vie_Latn",
    "id": "ind_Latn", "ms": "zsm_Latn", "th": "tha_Thai", "ja": "jpn_Jpan",
    "ko": "kor_Hang", "zh-Hans": "zho_Hans", "zh-Hant": "zho_Hant",
    "sw": "swh_Latn", "ta": "tam_Taml", "te": "tel_Telu", "am": "amh_Ethi",
    "he": "heb_Hebr", "el": "ell_Grek", "cs": "ces_Latn", "hu": "hun_Latn",
    "ro": "ron_Latn", "sv": "swe_Latn", "da": "dan_Latn", "fi": "fin_Latn",
    "no": "nob_Latn", "sk": "slk_Latn", "bg": "bul_Cyrl", "hr": "hrv_Latn",
    "sr": "srp_Cyrl", "sq": "als_Latn", "af": "afr_Latn", "az": "azj_Latn",
    "ka": "kat_Geor", "hy": "hye_Armn", "kk": "kaz_Cyrl", "km": "khm_Khmr",
    "lo": "lao_Laoo", "lt": "lit_Latn", "lv": "lvs_Latn", "mk": "mkd_Cyrl",
    "mn": "khk_Cyrl", "mt": "mlt_Latn", "my": "mya_Mymr", "ne": "npi_Deva",
    "ps": "pbt_Arab", "si": "sin_Sinh", "sl": "slv_Latn", "so": "som_Latn",
    "tg": "tgk_Cyrl", "uz": "uzn_Latn", "zu": "zul_Latn", "xh": "xho_Latn",
    "st": "sot_Latn", "sn": "sna_Latn", "rw": "kin_Latn", "ny": "nya_Latn",
    "mg": "plt_Latn", "ht": "hat_Latn", "is": "isl_Latn", "ga": "gle_Latn",
    "et": "est_Latn", "ca": "cat_Latn", "eu": "eus_Latn", "gl": "glg_Latn",
    "fil": "fil_Latn", "ti": "tir_Ethi", "ku": "kmr_Latn", "be": "bel_Cyrl",
    "bs": "bos_Latn", "ky": "kir_Cyrl", "tk": "tuk_Latn", "dv": "div_Thaa",
    "lb": "ltz_Latn", "fo": "fao_Latn", "dz": "dzo_Tibt",
}


_PLACES: dict[str, str] | None = None


def places() -> dict[str, str]:
    """full key -> place (button, heading ...), read from the pages once per process."""
    global _PLACES
    if _PLACES is None:
        keys = {k if ns == "_root" else f"{ns}.{k}"
                for ns in run_namespaces() if ns != LANG_NS for k in english_catalog(ns)}
        _PLACES = text_checks.places(ROOT / "resources" / "js", keys)
    return _PLACES


def place_of(ns: str, key: str) -> str | None:
    return None if ns == LANG_NS else places().get(key if ns == "_root" else f"{ns}.{key}")


def where(ns: str, locale: str, reg: dict, key: str) -> dict:
    """What qa() needs to know of the place of a text. One owner, so no caller
    leaves a check out."""
    return {"ns": ns, "locale": locale, "family": reg.get(locale, {}).get("plural"),
            "place": lambda: place_of(ns, key)}


# ─── Token masking ────────────────────────────────────────────────────────────
# Anything that must survive a translation byte-for-byte is hidden from the model
# behind an opaque marker and restored afterwards. Asking a translation model to
# "leave Art. II §2 alone" and then rejecting its output when it doesn't is a
# worse design than never showing it the citation: it turns a preventable defect
# into human review queue volume.
# A text that itself holds "[0]" keeps it: it is hidden like any other token.
_MASKABLE = [ESCAPED, ID_TOKEN, CITATION, PLACEHOLDER, LARAVEL_TOKEN]


def mask(text: str, word_list: bool = False) -> tuple[str, list[str]]:
    kept: list[str] = []
    # Plural forms and list entries repeat a token, and another language has
    # another count of them. There the same token gets the same marker, and the
    # translation may use it in each form.
    repeats = word_list or "|" in ESCAPED.sub("", text)

    def marker(token: str) -> str:
        if repeats and token in kept:
            return f"[{kept.index(token)}]"
        kept.append(token)
        # Digits-in-brackets survives NLLB and Haiku intact and is not itself
        # translatable text.
        return f"[{len(kept) - 1}]"

    out = text_checks.MARKER.sub(lambda m: marker(m.group(0)), text)
    if word_list:
        # A table row "words=value": the value is the program's, never the
        # model's. "=" stays, so the model sees the row is a table row.
        out = LIST_VALUE.sub(lambda m: f"={marker(m.group(1))}", out)
    for pattern in _MASKABLE:
        out = pattern.sub(lambda m: marker(m.group(0)), out)
    return out, kept


def unmask(text: str, kept: list[str], word_list: bool = False) -> str:
    """Put the tokens back. Every copy of a marker is filled: a plural or a list
    may use one more than once, and in other text qa() refuses the extra copy.
    A marker with blanks, wide brackets or the digits of another script reads."""

    def fill(m: re.Match) -> str:
        i = int(m.group(1))
        return kept[i] if i < len(kept) else m.group(0)

    return text_checks.MARKER.sub(fill, text)


def restore(source: str, reply: str, kept: list[str], word_list: bool = False) -> str:
    """A masked reply as the text to store: tokens back, and the blanks at the
    edges as in the English (a join fragment like " and " needs them)."""
    out = unmask(reply, kept, word_list)
    lead = source[:len(source) - len(source.lstrip())]
    trail = source[len(source.rstrip()):] if source.strip() else ""
    return lead + out.strip() + trail


# ─── Providers ────────────────────────────────────────────────────────────────
class Provider:
    name = "abstract"
    is_cloud = False
    # True for a provider that reads instructions, so it can write a list of the
    # ways a thing is said. A raw translation model cannot: it gets no word list.
    reads_word_lists = False
    # True while a batch of word lists is in work: the system text adds WORD_LIST_RULES.
    word_lists = False

    def translate_batch(self, texts: list[str], target: str, word_list: bool = False) -> list[str | None]:
        """Mask protected tokens, translate, restore. Subclasses implement _run."""
        if word_list and not self.reads_word_lists:
            return [None] * len(texts)
        masked, kepts = [], []
        for t in texts:
            m, k = mask(t, word_list)
            masked.append(m)
            kepts.append(k)
        self.word_lists = word_list
        try:
            outs = self._run(masked, target)
        finally:
            self.word_lists = False
        if len(texts) > 1 and all(o is None for o in outs):
            # The whole batch failed (a reply that never parsed, or never came).
            # Bisect: translate each half on its own, so a single poison string
            # costs itself and not the batch. A batch of one that fails is
            # genuinely untranslatable by this provider and stays None.
            half = len(texts) // 2
            return self.translate_batch(texts[:half], target, word_list) + self.translate_batch(texts[half:], target, word_list)
        # Edge whitespace is part of the string: a join fragment like " and " or
        # "Approving an adoption admits a " must keep its leading and trailing
        # spaces or the joined sentence runs together (Hindi reviews 2026-09-15,
        # twice in 300 strings). The model never sees this reliably; restore it.
        fixed = []
        for src, o, k in zip(texts, outs, kepts):
            if o is None:
                fixed.append(None)
                continue
            fixed.append(restore(src, o, k, word_list))
        return fixed

    def _run(self, texts: list[str], target: str) -> list[str | None]:
        raise NotImplementedError

    def review_batch(self, items: list[tuple[str, str]], target: str) -> list[dict | None]:
        """Second pass: read (english, current) pairs again. One result per
        item: None to keep it, or {"new", "reason"} to change it. Raises
        ProviderReplyError when the reply cannot be used."""
        raise NotImplementedError(f"provider {self.name} has no second pass")

    def review(self, items: list[tuple[str, str]], target: str) -> list[dict | None]:
        """
        review_batch with the first pass's bisection: a reply that cannot be
        used (a refusal, a cut reply) costs the one pair that causes it and not
        the chunk. That pair comes back as {"unread": reason}. A provider that
        does not answer at all is another error and is raised.
        """
        try:
            return self.review_batch(items, target)
        except ProviderReplyError as exc:
            if len(items) == 1:
                return [{"unread": str(exc)}]
            half = len(items) // 2
            return self.review(items[:half], target) + self.review(items[half:], target)


class StubProvider(Provider):
    """Deterministic, offline. Marks its output so it can never masquerade."""

    name = "stub"
    reads_word_lists = True

    def _run(self, texts, target):
        return [f"[{target}] {t}" for t in texts]

    def review_batch(self, items, target):
        """Deterministic: a current value that is not the stub rendering of its
        English is a change. Lets the second pass be proven without a model."""
        out = []
        for en, cur in items:
            want = f"[{target}] {en.strip()}"
            out.append(None if cur.strip() == want else
                       {"new": want, "reason": "stub: the value is not the stub rendering"})
        return out


class NllbProvider(Provider):
    """Local NLLB-200. Free, private, runs on this box — the settled default."""

    name = "nllb"

    # Sentences per forward pass. Bounds memory independently of --chunk, which
    # counts strings; long-form content turns one string into dozens of pieces.
    MAX_PIECES = 48

    def __init__(self, model_id="facebook/nllb-200-distilled-600M", device=None):
        import torch
        from transformers import AutoModelForSeq2SeqLM, AutoTokenizer

        self.torch = torch
        # This box shares its GPU with the dub lane's whisper models, so CUDA
        # being *present* does not mean it is free. Half precision roughly halves
        # the footprint, and an OOM mid-run falls back to CPU rather than
        # failing the pass — slower is a cost, stopping is a defect.
        self.device = device or ("cuda" if torch.cuda.is_available() else "cpu")
        dtype = torch.float16 if self.device == "cuda" else torch.float32
        print(f"  loading {model_id} on {self.device} ({dtype}) …", flush=True)
        t0 = time.time()
        self.tok = AutoTokenizer.from_pretrained(model_id)
        self.model = AutoModelForSeq2SeqLM.from_pretrained(model_id, dtype=dtype)
        self.model.to(self.device)
        self.model.eval()
        print(f"  model ready in {time.time() - t0:.1f}s", flush=True)

    def _to_cpu(self):
        print("  GPU out of memory — falling back to CPU for the rest of this run",
              flush=True)
        self.model = self.model.to("cpu").float()
        self.device = "cpu"
        try:
            self.torch.cuda.empty_cache()
        except Exception:  # noqa: BLE001
            pass

    def _generate(self, texts, tag):
        self.tok.src_lang = "eng_Latn"
        enc = self.tok(texts, return_tensors="pt", padding=True, truncation=True,
                       max_length=512).to(self.device)
        bos = self.tok.convert_tokens_to_ids(tag)
        with self.torch.inference_mode():
            out = self.model.generate(**enc, forced_bos_token_id=bos, max_length=512,
                                      num_beams=4)
        return self.tok.batch_decode(out, skip_special_tokens=True)

    def _run(self, texts, target):
        """
        Translate SENTENCE BY SENTENCE, then rejoin.

        NLLB-200-distilled-600M is a sentence-level model. Handed two sentences
        it frequently returns one — fluent, well-formed, and missing half the
        meaning, which no placeholder or citation rail can detect. Feeding it
        one sentence at a time is the fix at the root rather than at the gate.
        """
        tag = NLLB_TAG.get(target)
        if tag is None:
            return [None] * len(texts)

        # flatten: remember which sentences belong to which source string
        pieces: list[str] = []
        spans: list[tuple[int, int]] = []
        for t in texts:
            parts = sentences(t) or [t]
            spans.append((len(pieces), len(pieces) + len(parts)))
            pieces.extend(parts)

        # Sentence-splitting means the PIECE count, not the string count, decides
        # how much goes through the model at once. That is fine for UI copy
        # (1–3 sentences each) and lethal for long-form content: lane 15's
        # curriculum is ~131,903 words, so a single education item can be ~50
        # sentences and a 16-string chunk becomes ~800 — a guaranteed OOM. Cap
        # the pieces per forward pass so the caller's --chunk stays a unit of
        # WORK rather than an accidental memory bet.
        done: list[str] = []
        for i in range(0, len(pieces), self.MAX_PIECES):
            window = pieces[i:i + self.MAX_PIECES]
            try:
                done.extend(self._generate(window, tag))
            except Exception as exc:  # noqa: BLE001
                if "out of memory" not in str(exc).lower() or self.device == "cpu":
                    raise
                self._to_cpu()
                done.extend(self._generate(window, tag))

        return [" ".join(done[a:b]).strip() for a, b in spans]


class OllamaProvider(Provider):
    """
    A local instruct LLM served by Ollama on this box. Free and private, like
    NLLB, but an instruct model reads the context header and glossary, so it
    keeps UI tone and settled terms far better than a raw MT model on short
    strings. The default model is the largest that fits an 8 GB card.

    JSON MODE. The request asks Ollama for a JSON object {"t": [...]} the same
    length and order as the input, so the array is parsed rather than scraped
    out of prose. A wrong length or a broken parse returns None for the whole
    batch, and qa() skips those to review - never ships a guess.
    """

    name = "ollama"
    reads_word_lists = True

    def __init__(self, glossary=None, model=None, lang=None, host=None,
                 retries=3, timeout=120):
        # timeout 120 s: a cloud reply takes 2 to 5 s and the local 4B model
        # under 65 s per 40-string chunk; a request the cloud never answers
        # (Welsh and Basque lanes, 2026-09-16) costs 6 minutes across the three
        # tries instead of 15, then the chunk goes to review and the lane moves.
        self.glossary = glossary or {}
        self.model = model or os.environ.get("OLLAMA_MODEL") or "llama3.1:8b"
        self.lang = lang or {}
        self.host = self._normalize_host(host or os.environ.get("OLLAMA_HOST")
                                         or "http://127.0.0.1:11434")
        self.retries = retries
        self.timeout = timeout
        self.device = "ollama"

    @staticmethod
    def _normalize_host(raw: str) -> str:
        """
        Make a reachable client URL from OLLAMA_HOST.

        OLLAMA_HOST commonly holds the server's BIND address, e.g.
        "0.0.0.0:11434" with no scheme. 0.0.0.0 is bind-all, not a destination a
        client can dial, and a missing scheme raises "unknown url type". Add
        http:// when absent and dial 127.0.0.1 for a bind-all address.
        """
        h = raw.strip().rstrip("/")
        if "://" not in h:
            h = "http://" + h
        return h.replace("://0.0.0.0", "://127.0.0.1")

    def _system(self, target: str) -> str:
        lang_name = self.lang.get("name") or target
        terms = "\n".join(f"  {k} -> {v}" for k, v in self.glossary.items())
        rtl = ("\nThis language is written right-to-left. Return natural "
               "right-to-left text and do not reorder the markers.") if self.lang.get("dir") == "rtl" else ""
        if self.word_lists:
            return (
                f"You write voice command word lists in {lang_name}. "
                + WORD_LIST_RULES
                + rtl
                + '\nReturn ONLY a JSON object of the form {"t": ["...", "..."]}, '
                "the SAME length and order as the input array. No prose."
            )
        return (
            f"You translate user-interface strings into {lang_name}. Rules, all mandatory:\n"
            "1. Translate each input string into the target language.\n"
            "2. Keep every bracketed marker like [0] or [12] exactly as written. "
            "They stand for tokens that must not change.\n"
            "3. Keep every {placeholder} exactly as written.\n"
            "4. Keep the tone plain, precise, and non-bureaucratic. Short sentences.\n"
            + (f"5. Use these settled terms:\n{terms}\n" if terms else "")
            + (meanings + "\n" if (meanings := meaning_rules()) else "")
            + rtl
            + '\nReturn ONLY a JSON object of the form {"t": ["...", "..."]}, '
            "the SAME length and order as the input array. No prose."
        )

    @staticmethod
    def parse_t(content: str, n: int) -> list | None:
        """
        The {"t": [...]} array out of a chat reply, or None. Ollama's local
        JSON mode returns the bare object; the cloud models (gemma4:31b-cloud,
        2026-09-15) wrap it in a ```json fence despite format=json, which made
        every batch "provider returned nothing". Take the outermost {...}.
        """
        if not isinstance(content, str):
            return None
        a, b = content.find("{"), content.rfind("}")
        if a < 0 or b <= a:
            return None
        try:
            obj = json.loads(content[a:b + 1])
        except json.JSONDecodeError:
            return None
        arr = obj.get("t") if isinstance(obj, dict) else None
        if isinstance(arr, list) and len(arr) == n:
            return arr
        return None

    def _post(self, payload: dict) -> dict | None:
        import urllib.error
        import urllib.request

        data = json.dumps(payload).encode("utf-8")
        req = urllib.request.Request(f"{self.host}/api/chat", data=data,
                                     headers={"Content-Type": "application/json"})
        try:
            with urllib.request.urlopen(req, timeout=self.timeout) as resp:
                return json.loads(resp.read().decode("utf-8"))
        except (urllib.error.URLError, TimeoutError, json.JSONDecodeError):
            return None

    def _run(self, texts, target):
        payload_base = {
            "model": self.model,
            "stream": False,
            "format": "json",
            # Keep the model resident across chunks. A shared 8 GB card evicts
            # it between separate requests otherwise, so every chunk pays the
            # cold-load cost again.
            "keep_alive": "10m",
            # A generation cap: a runaway reply (Welsh, 2026-09-16, one request
            # held a lane 15 minutes to the timeout) ends within the budget of
            # about 150 tokens per string instead of running to the timeout.
            "options": {"temperature": 0.2, "num_predict": 150 * len(texts) + 200},
            "messages": [
                {"role": "system", "content": self._system(target)},
                {"role": "user", "content": json.dumps(texts, ensure_ascii=False)},
            ],
        }
        for attempt in range(self.retries):
            resp = self._post(payload_base)
            if resp is not None:
                arr = self.parse_t((resp.get("message") or {}).get("content", ""), len(texts))
                if arr is not None:
                    return [str(x) if x is not None else None for x in arr]
            # Backoff before a retry. A request that fails instantly is usually
            # the server loading the model under GPU pressure; an immediate
            # re-POST fails the same way, so give it room.
            if attempt < self.retries - 1:
                time.sleep(3 * (attempt + 1))
        return [None] * len(texts)


class ProviderReplyError(RuntimeError):
    """The provider answered, and the answer cannot be used."""


class ClaudeProvider(Provider):
    """
    A Claude model through the Anthropic SDK. Costs money: gated behind
    --yes-spend, never a default. The model of a language comes from the model
    table (the operator's rule) unless --model names one.

    The request carries the masked strings as a JSON array and asks for
    {"t": [...]} of the same length and order, the same contract the Ollama
    provider uses. A refusal or a reply cut at the token cap returns None for
    the batch; the base class then bisects it, and a string that still fails
    goes to review. No server-side fallback model is set: a fallback would
    translate a language with a model the rule did not choose.

    The SDK retries a rate-limit answer itself and waits the time the
    retry-after header gives, so this class holds no retry loop.
    """

    is_cloud = True
    reads_word_lists = True

    def __init__(self, glossary=None, model=None, lang=None, effort=None, client=None):
        self.glossary = glossary or {}
        self.lang = lang or {}
        if not model:
            import model_table

            model = model_table.chosen_for(self.lang.get("code", ""), model_table.load())
        self.model = model
        self.name = model
        self.effort = effort
        self.device = "cloud"
        self.usage = {"requests": 0, "input_tokens": 0, "output_tokens": 0, "source_chars": 0}
        if client is None:
            import anthropic  # imported lazily so the other providers need no SDK

            client = anthropic.Anthropic(max_retries=8)
        self.client = client

    def _ask(self, system: str, payload: str, source_chars: int) -> str | None:
        kwargs = {
            "model": self.model,
            "max_tokens": MAX_REPLY_TOKENS,
            "system": system,
            "messages": [{"role": "user", "content": payload}],
        }
        if self.effort:
            kwargs["output_config"] = {"effort": self.effort}
        msg = self.client.messages.create(**kwargs)
        usage = getattr(msg, "usage", None)
        self.usage["requests"] += 1
        self.usage["input_tokens"] += int(getattr(usage, "input_tokens", 0) or 0)
        self.usage["output_tokens"] += int(getattr(usage, "output_tokens", 0) or 0)
        self.usage["source_chars"] += source_chars
        if getattr(msg, "stop_reason", None) in ("refusal", "max_tokens"):
            return None
        return "".join(getattr(b, "text", "") for b in msg.content if getattr(b, "type", None) == "text")

    def _run(self, texts, target):
        reply = self._ask(self._system(target), json.dumps(texts, ensure_ascii=False),
                          sum(len(t) for t in texts))
        arr = OllamaProvider.parse_t(reply, len(texts)) if reply else None
        if arr is None:
            return [None] * len(texts)
        return [str(x) if x is not None else None for x in arr]

    def review_batch(self, items, target):
        lang_name = self.lang.get("name") or target
        terms = "\n".join(f"  {k} -> {v}" for k, v in self.glossary.items())
        system = (
            f"You review {lang_name} translations of user-interface strings against the English source. "
            "Each input item has i (its number), en (the English) and cur (the current translation).\n"
            "Return an item ONLY when the current translation must change: wrong meaning, "
            "missing or added content, wrong settled term, bad grammar, wrong register, or text left in English.\n"
            "Do not return an item for a matter of taste. Keep every {placeholder}, :token, ID token "
            "(F-LEG-017, CLK-06) and citation (Art. II \u00a72) exactly as in the English.\n"
            + (f"Settled terms:\n{terms}\n" if terms else "")
            + (meanings + "\n" if (meanings := meaning_rules()) else "")
            + (f"The strings of this request are word lists. {WORD_LIST_RULES}" if self.word_lists else "")
            + 'Return ONLY a JSON object of the form {"changes": [{"i": 0, "new": "...", "reason": "..."}]}. '
            "Write the reason in English, one sentence. No changes is {\"changes\": []}."
        )
        payload = json.dumps([{"i": i, "en": en, "cur": cur} for i, (en, cur) in enumerate(items)],
                             ensure_ascii=False)
        reply = self._ask(system, payload, sum(len(en) + len(cur) for en, cur in items))
        return parse_changes(reply, len(items))


ClaudeProvider._system = OllamaProvider._system


def parse_changes(content: str | None, n: int) -> list[dict | None]:
    """
    The {"changes": [...]} object of a review reply as a list of length n:
    None where the reviewer keeps the string, {"new", "reason"} where it would
    change it. A reply that is not that object raises ProviderReplyError, so
    the chunk is not recorded as read and a later run reads it again.
    """
    if not isinstance(content, str):
        raise ProviderReplyError("no reply")
    a, b = content.find("{"), content.rfind("}")
    try:
        obj = json.loads(content[a:b + 1]) if a >= 0 and b > a else None
    except json.JSONDecodeError:
        obj = None
    rows = obj.get("changes") if isinstance(obj, dict) else None
    if not isinstance(rows, list):
        raise ProviderReplyError("the reply holds no changes list")
    out: list[dict | None] = [None] * n
    for row in rows:
        if not isinstance(row, dict):
            continue
        i, new = row.get("i"), row.get("new")
        if isinstance(i, int) and 0 <= i < n and isinstance(new, str) and new.strip():
            out[i] = {"new": new, "reason": str(row.get("reason") or "").strip() or "no reason given"}
    return out


def make_provider(name: str, glossary=None, model=None, lang=None, effort=None) -> Provider:
    if name == "stub":
        return StubProvider()
    if name == "nllb":
        return NllbProvider()
    if name == "claude":
        return ClaudeProvider(glossary, model=model, lang=lang, effort=effort)
    if name == "ollama":
        return OllamaProvider(glossary, model=model, lang=lang)
    raise SystemExit(f"unknown provider [{name}]")


# ─── QA: a string that fails any of these is skipped, never shipped ───────────
# ─── SCRIPT AUDIT OF THE GATE SET ─────────────────────────────────────────────
# Every rail below was written against English and then applied to the target.
# That is a bug generator, not a bug: it produces confident false rejections
# precisely for the languages furthest from English — the ones this pipeline
# exists to serve and the ones nobody is proofreading. Two instances were found
# the expensive way, one language at a time (Arabic 440, Chinese 1,110). This is
# the audit of all nine gates, done in one pass instead of a third time.
#
#   gate                       assumption                       verdict
#   1 provider returned None   none                             safe
#   2 empty                    whitespace is visible            FIXED: zero-width
#                                                               and bidi controls
#                                                               now stripped first
#   3 placeholder parity       tokens are ASCII                 safe (we mint them)
#   4 ID token parity          tokens are ASCII                 safe
#   5 citation parity          tokens are ASCII                 safe
#   6 escaped-char parity      tokens are ASCII                 safe
#   7 upper length bound       code points ~ perceived chars    FIXED: combining
#                                                               marks inflate the
#                                                               count, so measure
#                                                               NFC + mark-free
#   8 lower length floor       alphabetic density               FIXED: per script
#   9 sentence count           every script punctuates          FIXED: Thai and
#                                                               Lao mark no
#                                                               sentence end at
#                                                               all; rail skipped
#                                                               rather than
#                                                               guessed
#
# Cross-cutting, and the reason gates 2/7/8 needed work: text arrives in mixed
# normalisation forms. NFD Devanagari or Hangul counts far more code points than
# the identical NFC string, and RTL output carries invisible bidi marks. Both
# inflate every length measurement and break every equality test. Measurement is
# therefore always done on a normalised copy; the STORED translation keeps the
# provider's own bytes.
#
# Deliberately NOT used anywhere in this file: word counts. Chinese and Japanese
# have no spaces and Thai has no word breaks, so splitting on whitespace is
# meaningless for most of the target set.

# Zero-width and directional controls: invisible, and content to len().
_INVISIBLE = re.compile(r"[​-‏‪-‮⁦-⁩﻿­]")


def _measure(s: str) -> str:
    """The form lengths and comparisons are computed on. Never stored."""
    import unicodedata

    # NFC first (compose combining marks), then drop marks that remain, then
    # drop invisibles. A Devanagari or Hangul string in NFD otherwise measures
    # far longer than the identical NFC string.
    composed = unicodedata.normalize("NFC", s)
    stripped = "".join(c for c in composed if not unicodedata.combining(c))
    return _INVISIBLE.sub("", stripped)


# Scripts that mark no sentence boundary at all. Thai and Lao run sentences
# together and separate them with a space, so "how many sentences came back" is
# not a question their orthography can answer — the rail is skipped rather than
# guessed at.
_NO_SENTENCE_PUNCTUATION = {"Thai", "Laoo"}

# How much shorter than its English source a CORRECT translation runs, by target
# script. Character count is not comparable across writing systems: one Han
# character carries a whole morpheme, so faithful Chinese is routinely a quarter
# the length of its source. A single Latin-calibrated floor quarantined 1,110 of
# Chinese's 1,200 — the third time a rail tuned on English misfired on exactly
# the languages this pipeline exists to serve.
_SHORT_FLOOR = {
    "Hans": 0.12, "Hant": 0.12, "Jpan": 0.15, "Kore": 0.25,   # logographic / syllabic
    "Thai": 0.30, "Laoo": 0.30, "Khmr": 0.30, "Mymr": 0.30,   # abugida, unspaced
    "Arab": 0.40, "Hebr": 0.40, "Thaa": 0.40,                 # abjad, vowels dropped
}
_SHORT_FLOOR_DEFAULT = 0.45


def qa(source: str, out: str | None, script: str = "Latn", key: str | None = None, *,
       ns: str | None = None, locale: str | None = None, family: str | None = None,
       place=None) -> str | None:
    """
    Return a failure reason, or None when the translation is admissible. With the
    key of a word list (spoken_words_*) the check is the form of the list.
    ns, locale and the plural family of the language decide the plural forms and
    the grammar; place ("button", or a call that gives it) the room. text_checks.refuse() holds those.
    """
    server = ns == LANG_NS
    where = {"server": server, "locale": locale, "family": family, "place": place}
    if is_word_list(key):
        reason = qa_word_list(source, out, key)
        return reason or text_checks.refuse(source, out, word_list=True, **where)
    if out is None:
        return "provider returned nothing"
    out = out.strip()
    m_out, m_src = _measure(out), _measure(source)
    if not m_out:
        return "empty"   # includes output that is only zero-width/bidi controls
    # Another language has another count of plural forms, so there a token counts
    # once; text_checks holds the forms themselves.
    plural = text_checks.is_plural(source, server)
    tally = (lambda found: sorted(set(found))) if plural else sorted
    if tally(PLACEHOLDER.findall(source)) != tally(PLACEHOLDER.findall(out)):
        return "placeholder mismatch"
    server_tokens = text_checks._SERVER_TOKEN.findall
    if tally(server_tokens(source)) != tally(server_tokens(out)):
        return "laravel token mismatch"
    if tally(ID_TOKEN.findall(source)) != tally(id_tokens_of(source, out)):
        return "ID token altered"
    if tally(CITATION.findall(source)) != tally(CITATION.findall(out)):
        return "citation altered"
    if tally(ESCAPED.findall(source)) != tally(ESCAPED.findall(out)):
        return "escaped reserved character altered"
    reason = text_checks.refuse(source, out, **where)
    if reason:
        return reason
    if plural:
        # The length rails compare one form with one form.
        source, out = (max(text_checks.split_forms(t), key=len) for t in (source, out))
        m_out, m_src = _measure(out), _measure(source)
    # a translation many times the source length is almost always a runaway decode
    if len(m_out) > max(60, len(m_src) * 4):
        return "implausible length"
    # ...and one far SHORTER than its source means content was dropped. Observed
    # for real: NLLB-600M silently returned only the second sentence of
    # "Sign in to your Individual record. Your rights ride with your residency…"
    # Placeholder and citation rails cannot see that — a fluent, well-formed,
    # half-missing sentence passes every one of them. No translation is far
    # better than a confidently truncated one.
    floor = _SHORT_FLOOR.get(script, _SHORT_FLOOR_DEFAULT)
    if len(m_src) >= 40 and len(m_out) < len(m_src) * floor:
        return (f"suspiciously short for {script} — source content likely dropped "
                f"({len(m_out)}/{len(m_src)} chars, floor {floor:g})")
    # Every sentence in should be a sentence out, counted by TERMINATOR so the
    # test works in any script. Fewer terminators ALONE is not proof: a model
    # legitimately drops a trailing period, which looks identical to losing the
    # last sentence. Real content loss shows both signals — fewer terminators
    # AND a much shorter result — so both are required before a string is
    # quarantined. Either alone produced a false positive we actually saw.
    if script in _NO_SENTENCE_PUNCTUATION:
        return None
    src_n, out_n = _terminator_count(source), _terminator_count(out)
    loss_ratio = max(_SHORT_FLOOR.get(script, _SHORT_FLOOR_DEFAULT) * 1.6, 0.35)
    if src_n >= 2 and out_n < src_n and len(m_out) < len(m_src) * loss_ratio:
        return f"sentence count fell {src_n} -> {out_n}"
    return None


_SENT_SPLIT = re.compile(r"(?<=[.!?])\s+(?=[A-ZÀ-ɏ])")

# A period does NOT end a sentence after these. Without this, "e.g. Saturday
# crew" is torn into two fragments, each translated blind to the other, and the
# sentence-count rail then reports the rejoined result as content loss —
# a rail firing on a defect the splitter itself introduced.
_ABBREV = (
    "e.g", "i.e", "etc", "vs", "cf", "approx", "no", "fig", "art", "sec",
    "mr", "mrs", "ms", "dr", "st", "jr", "sr", "vol", "ch", "para",
)


def sentences(s: str) -> list[str]:
    """Split into sentences, refusing to break after a known abbreviation."""
    parts = _SENT_SPLIT.split(s.strip())
    out: list[str] = []
    for part in parts:
        if out:
            tail = out[-1].rstrip()
            last = re.split(r"[\s(\[]", tail)[-1].rstrip(".").lower()
            if last in _ABBREV:
                out[-1] = f"{out[-1]} {part}"
                continue
        out.append(part)
    return [p for p in out if p.strip()]


def _sentence_count(s: str) -> int:
    """English-side sentence count. Only ever applied to source text."""
    return len(sentences(s))


# Sentence terminators across the scripts this app targets. The rail below
# compares SOURCE against TRANSLATION, so it cannot use the English splitter:
# that one keys on "period, then a CAPITAL letter", and Arabic, Hebrew, Devanagari,
# Thai, Chinese and Japanese have no capital letters at all. Applied to them it
# reports every correct multi-sentence translation as content loss — which is
# exactly what it did: 440 of Arabic's 472 quarantined strings were fine.
_TERMINATORS = re.compile(
    r"[.!?]"          # Latin / Cyrillic / Greek
    r"|[۔؟؛]"   # Arabic full stop, question mark, semicolon
    r"|[।॥]"          # Devanagari danda, double danda
    r"|[。！？]"    # CJK full stop, fullwidth ! and ?
    r"|[׃]"                # Hebrew sof pasuq
    r"|[።፧፨]"       # Ethiopic full stop / question / paragraph (am, ti)
    r"|[։]"                # Armenian full stop
    r"|[។៕]"          # Khmer khan / bariyoosan
    r"|[။၊]"          # Myanmar section / little section
    r"|[།༎]"          # Tibetan shad / nyis shad (dz)
    r"|[۔]"                # Urdu full stop
)


def _terminator_count(s: str) -> int:
    return len(_TERMINATORS.findall(s))


def load(path: Path) -> dict:
    if not path.exists():
        return {}
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError:
        return {}


def dump(path: Path, obj: dict) -> None:
    ordered = {k: obj[k] for k in sorted(obj)}
    commit_json(path, ordered)


def term_context(term: str) -> str:
    """What a settled term means in this app."""
    row = load(I18N / "glossary" / "term-base.json").get(term)
    return (row.get("context") or "") if isinstance(row, dict) else ""


def glossary_terms(locale: str) -> dict[str, str]:
    """Settled renderings for this locale — the constraint on the machine pass."""
    g = load(I18N / "glossary" / "term-base.json")
    out = {}
    for term, val in g.items():
        if term.startswith("_") or not isinstance(val, dict):
            continue
        if val.get("do_not_translate"):
            out[term] = term          # ships in English, everywhere
            continue
        rendering = (val.get("translations") or {}).get(locale)
        if rendering:
            out[term] = rendering
    return out


_NOTES: dict | None = None


def notes_book() -> dict:
    """What the English texts mean, for the translators of every language (glossary/notes.json)."""
    global _NOTES
    if _NOTES is None:
        _NOTES = load(I18N / "glossary" / "notes.json")
    return _NOTES


def note_of(ns: str, key: str, en: str) -> str | None:
    """The note of one text: the note of its place, else the note of its English."""
    book = notes_book()
    return book.get("keys", {}).get(f"{ns}:{key}") or book.get("texts", {}).get(en.strip())


def meaning_rules() -> str:
    """The words with more than one meaning and the shared rules, as lines of a list."""
    book = notes_book()
    words = "\n".join(f"- {w}: {n}" for w, n in book.get("words", {}).items())
    rules = "\n".join(f"- {r}" for r in book.get("rules", []))
    return "\n".join(part for part in (words and f"What the words of the app mean:\n{words}",
                                       rules and f"Rules of writing:\n{rules}") if part)


class Heartbeat:
    """
    One worker's live state, rewritten at every chunk boundary.

    Deliberately mirrors the autoscale worker-lease row the district mapper's
    strip already renders — id, what it is working on, how long it has been on
    it — so the translation page shows the same shape of thing the operator
    already knows how to read.
    """

    def __init__(self, locale: str, script: str, provider: str, total: int, model: str | None = None):
        self.id = f"{locale}-{os.getpid()}"
        self.path = WORKER_DIR / f"{self.id}.json"
        self.state = {
            "id": self.id,
            "pid": os.getpid(),
            "locale": locale,
            "script": script,
            "provider": provider,
            "device": "?",
            "state": "starting",
            "namespace": None,
            "model": model,
            "done": 0,
            "review": 0,
            "total": total,
            # Visible progress (THE ETL PARADIGM, law 4): what is left, how long
            # it has run, the estimate, and the same per catalogue.
            "left": total,
            "elapsed": 0,
            "eta_secs": None,
            "namespaces": {},
            "errors": 0,
            "usage": None,
            "current": [],
            "chunk_secs": None,
            "rate": None,
            "started_at": time.time(),
            "last_seen": time.time(),
        }
        self.beat()

    def beat(self, **fields) -> None:
        self.state.update(fields)
        self.state["last_seen"] = time.time()
        elapsed = max(self.state["last_seen"] - self.state["started_at"], 0.001)
        self.state["rate"] = round(self.state["done"] / elapsed, 2)
        self.state["elapsed"] = round(elapsed, 1)
        _write_atomic(self.path, self.state)

    def retire(self, state: str = "done") -> None:
        self.beat(state=state, current=[])


def self_test() -> int:
    """
    Pins the rails. Every case here is a defect that was observed for real
    against NLLB-200 on this repo's own strings — not a hypothetical.
    """
    cases: list[tuple[str, bool, str]] = []

    def check(label: str, ok: bool, detail: str = "") -> None:
        cases.append((label, ok, detail))

    # masking round-trips everything that must survive byte-for-byte
    src = "Sign in. Art. I; Art. V §1 applies to {name} under F-IND-003."
    m, kept = mask(src)
    check("mask/unmask round-trips", unmask(m, kept) == src)
    check("mask hides the citation from the model", "Art." not in m, m)
    check("mask hides the ID token", "F-IND-003" not in m, m)
    check("mask hides the placeholder", "{name}" not in m, m)
    lv = "The :attribute field must be at least :min characters. See https://x.test at 10:30. Note: :Other."
    lm, lk = mask(lv)
    check("mask hides Laravel tokens", ":attribute" not in lm and ":min" not in lm and ":Other" not in lm, lm)
    check("mask leaves URLs, clock times and prose colons alone", "https://x.test" in lm and "10:30" in lm and "Note:" in lm, lm)
    check("mask/unmask round-trips Laravel tokens", unmask(lm, lk) == lv)
    check("Laravel token loss is caught",
          qa("The :attribute field is required.", "Le champ est obligatoire.") is not None)
    check("Laravel token kept passes",
          qa("The :attribute field is required.", "Le champ :attribute est obligatoire.") is None)

    # the rails
    check("placeholder loss is caught",
          qa("Hello {name}", "Hola") is not None)
    check("citation damage is caught",
          qa("See Art. II §2", "Ver Art. III §9") is not None)
    check("ID token damage is caught",
          qa("File F-IND-003", "Archivar F-IND-009") is not None)
    check("empty output is caught", qa("Anything at all", "") is not None)
    check("runaway decode is caught",
          qa("Hi", "x" * 500) is not None)

    # the two the placeholder/citation rails CANNOT see — content loss
    long_src = ("Sign in to your Individual record. Your rights ride with your "
                "residency, not with this session.")
    dropped = "Sus derechos van con su residencia, no con esta sesión."
    check("dropped sentence is caught", qa(long_src, dropped) is not None,
          str(qa(long_src, dropped)))
    check("a faithful translation passes",
          qa("Log in", "Iniciar sesión") is None,
          str(qa("Log in", "Iniciar sesión")))
    check("a faithful long translation passes",
          qa(long_src,
             "Inicie sesión en su registro individual. Sus derechos van con su "
             "residencia, no con esta sesión.") is None)

    # sentence splitting is what prevents the loss in the first place
    check("sentence splitter finds both sentences", _sentence_count(long_src) == 2)
    check("single sentence stays single", _sentence_count("Log in") == 1)

    # both observed in the first full Spanish pass, both bugs in THIS file
    check("abbreviation is not a sentence end",
          _sentence_count("e.g. Saturday crew") == 1,
          str(sentences("e.g. Saturday crew")))
    # the rail must not be Latin-centric: Arabic has no capital letters, and a
    # correct two-sentence Arabic translation must not read as content loss
    ar_src = "Sign in to your record. Your rights ride with your residency."
    ar_ok = "سجل الدخول إلى سجلك. حقوقك ترتبط بإقامتك."
    check("two-sentence Arabic is not flagged as loss", qa(ar_src, ar_ok) is None,
          str(qa(ar_src, ar_ok)))
    hi_ok = "अपने रिकॉर्ड में साइन इन करें। आपके अधिकार आपके निवास से जुड़े हैं।"
    check("Devanagari danda counts as a sentence end", qa(ar_src, hi_ok) is None,
          str(qa(ar_src, hi_ok)))
    # Chinese: a faithful translation is a fraction of its source LENGTH.
    zh_src = "Sign in to your Individual record to continue to the ballot page."
    zh_ok = "登录您的个人记录以继续前往投票页面。"
    check("faithful Chinese is not 'suspiciously short'",
          qa(zh_src, zh_ok, "Hans") is None, str(qa(zh_src, zh_ok, "Hans")))
    check("the same output WOULD be flagged for a Latin target",
          qa(zh_src, zh_ok, "Latn") is not None)
    check("genuinely truncated Chinese is still caught",
          qa(zh_src, "登录", "Hans") is not None)

    # --- the one-pass script audit, pinned so a third instance cannot appear ---
    # Thai marks no sentence end at all; the rail must abstain, not guess.
    th_src = "Log in to your record. Your rights follow your residency."
    th_ok = "เข้าสู่ระบบ สิทธิของคุณเป็นไปตามถิ่นที่อยู่"
    check("Thai abstains from the sentence rail", qa(th_src, th_ok, "Thai") is None,
          str(qa(th_src, th_ok, "Thai")))

    # NFD input must not measure longer than the identical NFC string.
    import unicodedata as _u
    nfc = "서울에서 기록을 확인하십시오."
    check("normalisation does not inflate length",
          len(_measure(_u.normalize("NFD", nfc))) == len(_measure(nfc)))

    # bidi and zero-width controls are invisible; they are not content
    check("invisible controls are not content",
          _measure("‏مرحبا‎") == "مرحبا")
    check("an all-invisible output is empty",
          qa("Some real source text here", "‏​‎") is not None)

    # terminators the first pass missed entirely
    for label, ch in (("Ethiopic", "።"), ("Armenian", "։"),
                      ("Khmer", "។"), ("Myanmar", "။"), ("Tibetan", "།")):
        check(f"{label} full stop counts as a sentence end",
              _terminator_count(f"a{ch} b{ch}") == 2)

    check("real loss is still caught",
          qa(ar_src, "حقوقك ترتبط بإقامتك.") is not None)

    cite = "Art. V §1–2 · CLK-05"
    fenced = 'Here you go:\n```json\n{"t": ["एक", "दो"]}\n```'
    check("cloud reply in a code fence parses", OllamaProvider.parse_t(fenced, 2) == ["एक", "दो"])
    check("bare JSON reply parses", OllamaProvider.parse_t('{"t": ["एक"]}', 1) == ["एक"])
    check("wrong length is refused", OllamaProvider.parse_t('{"t": ["एक"]}', 2) is None)
    check("prose without JSON is refused", OllamaProvider.parse_t("no json here", 1) is None)
    class _Echo(Provider):
        name = "echo"
        def _run(self, texts, target):
            return [t.strip() for t in texts]
    check("join fragment keeps its edge spaces", _Echo().translate_batch([" and ", "x "], "hi") == [" and ", "x "])
    class _Poison(Provider):
        name = "poison"
        def _run(self, texts, target):
            # The whole reply fails whenever the poison string is in the batch.
            if any("POISON" in t for t in texts):
                return [None] * len(texts)
            return [t.upper() for t in texts]
    got = _Poison().translate_batch(["one", "two", "POISON here", "four"], "xx")
    check("a poisoned batch bisects to keep its good strings", got == ["ONE", "TWO", None, "FOUR"], str(got))
    check("a Korean particle on an ID token is not an alteration", qa("Filed under F-LEG-017 today.", "오늘 F-LEG-017에 따라 제출되었습니다.", "Kore") is None)
    check("a Korean counter on a Laravel token is not a mismatch", qa(":count seats are open", ":count개의 좌석이 열려 있습니다", "Kore") is None)
    check("an Armenian case ending on an ID token is not an alteration", qa("See CLK-06 for the clock.", "Տես CLK-06-ը ժամացույցի համար։", "Armn") is None)
    check("a Zulu prefix before a word is not an ID token", qa("Atlas of the mesh", "I-Atlas ye-mesh", "Latn") is None)
    check("a level code after a prefix letter is still a token", ID_TOKEN.findall("I-ADM and F-IND-001ka") == ["I-ADM", "F-IND-001"])
    check("a Zulu prefix before an abbreviation of the English is not an ID token", qa("The PIN is 6 digits.", "I-PIN inamadijithi angu-6.", "Latn") is None)
    check("a Zulu prefix before an ID token keeps the token", qa("F-IND-009 is open.", "I-F-IND-009 ivuliwe.", "Latn") is None)
    check("an I- token that the English does not explain is still caught", qa("The key is 6 digits.", "I-PIN inamadijithi angu-6.", "Latn") == "ID token altered")
    check("a changed ID token is still caught", qa("See CLK-06.", "Տես CLK-07-ը։", "Armn") == "ID token altered")
    check("a value that touches a word is a token in every script",
          qa("Voicemail:value.", "وائس میل:value۔", "Arab") is None
          and qa("Voicemail:value.", "Buzón de voz.", "Latn") == "laravel token mismatch")
    tagged = "{n} zip with ui/<name>.json. | {n} zips with ui/<name>.json."
    check("tags count per plural form, not over the whole text",
          text_checks.forms_html_reason(tagged, "{n} a ui/<name>. | {n} b ui/<name>. | {n} c ui/<name>.", False) is None
          and text_checks.forms_html_reason(tagged, "{n} a ui/<name>. | {n} b. | {n} c ui/<name>.", False) is not None)
    check("a dropped Laravel token is still caught", qa(":count seats", "좌석", "Kore") == "laravel token mismatch")
    m2, k2 = mask(cite)
    check("en-dash citation range masks whole",
          "§" not in m2 and unmask(m2, k2) == cite, m2)

    # --- the Claude provider, against a client double: no SDK, no network ---
    class _Block:
        def __init__(self, text):
            self.type, self.text = "text", text

    class _Reply:
        def __init__(self, text, stop="end_turn"):
            self.content = [_Block(text)]
            self.stop_reason = stop
            self.usage = type("U", (), {"input_tokens": 100, "output_tokens": 40})()

    class _Client:
        def __init__(self, answer):
            self.calls = []
            self.messages = self
            self._answer = answer

        def create(self, **kwargs):
            self.calls.append(kwargs)
            return self._answer(kwargs)

    def _echo(kwargs):
        texts = json.loads(kwargs["messages"][0]["content"])
        return _Reply(json.dumps({"t": [f"ES {t}" for t in texts]}))

    client = _Client(_echo)
    cp = ClaudeProvider({"ballot": "papeleta"}, model="claude-sonnet-5-6",
                        lang={"code": "es", "name": "Spanish"}, effort="low", client=client)
    got = cp.translate_batch(["Hello {name}", "See Art. II \u00a72"], "es")
    check("claude provider restores masked tokens", got == ["ES Hello {name}", "ES See Art. II \u00a72"], str(got))
    sent = client.calls[0]
    check("claude provider sends the model of the language", sent["model"] == "claude-sonnet-5-6")
    check("claude provider never shows the model a placeholder", "{name}" not in sent["messages"][0]["content"])
    check("claude provider sends the effort only when one is set", sent.get("output_config") == {"effort": "low"})
    check("claude provider sends no sampling or thinking setting",
          not {"temperature", "top_p", "top_k", "thinking"} & set(sent))
    check("claude provider names the language and the glossary",
          "Spanish" in sent["system"] and "papeleta" in sent["system"])
    check("claude provider counts its tokens",
          cp.usage["requests"] == 1 and cp.usage["input_tokens"] == 100 and cp.usage["output_tokens"] == 40)
    check("the meta records the model id", cp.name == "claude-sonnet-5-6")
    refused = ClaudeProvider(model="claude-opus-5-6", lang={"code": "sw"},
                             client=_Client(lambda k: _Reply("", stop="refusal")))
    check("a refusal is a failed batch, never a written string", refused.translate_batch(["One"], "sw") == [None])
    check("no effort set means no output_config", "output_config" not in refused.client.calls[0])
    cut_short = ClaudeProvider(model="claude-opus-5-6", lang={"code": "sw"},
                               client=_Client(lambda k: _Reply('{"t": ["Moja"', stop="max_tokens")))
    check("a reply cut at the token cap is a failed batch", cut_short.translate_batch(["One"], "sw") == [None])
    reviewer = ClaudeProvider(model="claude-opus-5-6", lang={"code": "de", "name": "German"}, client=_Client(
        lambda k: _Reply('{"changes": [{"i": 1, "new": "Zur\u00fcck", "reason": "Left in English."}]}')))
    verdicts = reviewer.review_batch([("Home", "Start"), ("Back", "Back ")], "de")
    check("the second pass returns only what it would change",
          verdicts == [None, {"new": "Zur\u00fcck", "reason": "Left in English."}], str(verdicts))
    plain = reviewer.client.calls[-1]["system"]
    reviewer.word_lists = True
    reviewer.review_batch([("stop", "halt")], "de")
    check("the second pass of the API gives word lists their rules",
          WORD_LIST_RULES in reviewer.client.calls[-1]["system"] and WORD_LIST_RULES not in plain)
    check("the default model of a language comes from the model table",
          ClaudeProvider(lang={"code": "es"}, client=client).model == "claude-sonnet-5-6"
          and ClaudeProvider(lang={"code": "af"}, client=client).model == "claude-opus-5-6")

    # --- the catalogue join and the chunk budget ---
    nested = {"app": {"name": "A"}, "nav": {"home": "H", "deep": {"x": "X"}}}
    flat = flatten(nested)
    check("a nested catalogue flattens to dotted keys",
          flat == {"app.name": "A", "nav.home": "H", "nav.deep.x": "X"}, str(flat))
    check("and is written back in the same shape and order", unflatten(flat, list(flat)) == nested)
    sized = list(chunks([("a", "x" * 50), ("b", "y" * 50), ("c", "z" * 50)], 40, 100))
    check("a chunk ends at the character budget", [len(c) for c in sized] == [2, 1], str(sized))
    check("a chunk ends at the string count", [len(c) for c in chunks([("k", "v")] * 5, 2, 10_000)] == [2, 2, 1])
    check("one long entry is a chunk alone", [len(c) for c in chunks([("a", "x" * 500), ("b", "y")], 40, 100)] == [1, 1])
    check("the root dictionary is a catalogue of the run", "_root" in extra_catalogues())
    # ── word lists (spoken_words_*): the words a person says ──
    clock = "half past {hour}=30; quarter to {hour}=-15; half past one=90"
    check("a clock table holds the way of the language",
          qa(clock, "halb {hour}=-30; viertel vor {hour}=-15", "Latn", "spoken_words_time_beside") is None
          and qa(clock, "साढ़े {hour}=30; डेढ़ बजे=90; ढाई बजे=150", "Deva", "spoken_words_time_beside") is None
          and qa("half an hour=1800", "半小时=1800; 一刻钟=900", "Hans", "spoken_words_length_whole") is None,
          str(qa(clock, "halb {hour}=-30; viertel vor {hour}=-15", "Latn", "spoken_words_time_beside")))
    check("a clock table takes minutes only, and its place is kept",
          qa(clock, "halb {hour}=minus", "Latn", "spoken_words_time_beside") is not None
          and qa(clock, "halb {stunde}=-30", "Latn", "spoken_words_time_beside") is not None
          and qa(clock, "halb acht=-30", "Latn", "spoken_words_time_beside") is not None)
    check("word list: a script with no space between words reads",
          qa("turn on {name}; {name} on", "{name}を(つけて|オンにして)", "Jpan", "spoken_words_thing_on") is None,
          str(qa("turn on {name}; {name} on", "{name}を(つけて|オンにして)", "Jpan", "spoken_words_thing_on")))
    en_list = "(turn|switch) on [the] {name}; {name} on"
    check("a word list key is known by its name",
          is_word_list("spoken_words_thing_on") and is_word_list("deep.spoken_words_x") and not is_word_list("thing_on"))
    check("a word list with its own count of entries passes",
          qa(en_list, "(enciende|prende) [el|la] {name}; (enciende|prende) {name}; {name} encendida", "Latn", "spoken_words_thing_on") is None,
          str(qa(en_list, "(enciende|prende) [el|la] {name}; (enciende|prende) {name}; {name} encendida", "Latn", "spoken_words_thing_on")))
    check("a short word list is not held to the sentence rails",
          qa("stop; stop it; stop that; quit; exit; leave; leave the guide; end the guide", "para; alto", "Latn", "spoken_words_stop") is None)
    check("a word list with an open group is caught",
          qa(en_list, "(enciende|prende [el|la] {name}", "Latn", "spoken_words_thing_on") is not None)
    check("a word list with a group inside a group is caught",
          qa(en_list, "(enciende [el|la]|prende) {name}", "Latn", "spoken_words_thing_on") is not None)
    check("a word list with an empty choice is caught",
          qa(en_list, "(enciende|) {name}", "Latn", "spoken_words_thing_on") is not None)
    check("a word list that lost its place is caught",
          qa(en_list, "enciende la luz", "Latn", "spoken_words_thing_on") == "placeholder mismatch")
    check("a word list with a translated place is caught",
          qa(en_list, "enciende {nombre}", "Latn", "spoken_words_thing_on") == "placeholder mismatch")
    check("a word list that gained a place is caught",
          qa("stop; quit", "para {name}", "Latn", "spoken_words_stop") is not None)
    en_table = "(inbox|mail)=inbox; tasks=tasks; forty=40"
    check("a table list with more rows of one value passes",
          qa(en_table, "(correo|buzón)=inbox; tareas=tasks; pendientes=tasks; cuarenta=40", "Latn", "spoken_words_nav_pages") is None,
          str(qa(en_table, "(correo|buzón)=inbox; tareas=tasks; pendientes=tasks; cuarenta=40", "Latn", "spoken_words_nav_pages")))
    check("a table list with a changed value is caught",
          qa(en_table, "correo=buzón; tareas=tasks; cuarenta=40", "Latn", "spoken_words_nav_pages") == "word list table values altered")
    check("a table list with a lost value is caught",
          qa(en_table, "correo=inbox; cuarenta=40", "Latn", "spoken_words_nav_pages") == "word list table values altered")
    check("word list: a table of numbers may hold more numbers, and no word",
          qa("twenty=20; thirty=30", "veinte=20; veinticinco=25; treinta=30", "Latn", "spoken_words_length_tens") is None
          and qa("one=1; two=2", "uno=1; dos=2; tres=3", "Latn", "spoken_words_approve_numbers") == "word list table values altered"
          and qa("twenty=20; thirty=30", "veinte=20; mil=x; treinta=30", "Latn", "spoken_words_length_tens") == "word list table values altered")
    check("word list: a place that touches a word may be left out",
          qa("pause [the] {name}timer", "pausa el temporizador; pausa el temporizador de {name}", "Latn", "spoken_words_timer_pause") is None
          and qa("pause {name}", "pausa; pausa {name}", "Latn", "spoken_words_thing_pause") is not None)
    check("a table row with no value is caught",
          qa(en_table, "correo; tareas=tasks; cuarenta=40", "Latn", "spoken_words_nav_pages") is not None)
    check("a marker left in a word list is caught",
          qa(en_list, "enciende [0]", "Latn", "spoken_words_thing_on") is not None)
    check("the same text under an ordinary key keeps the ordinary check",
          qa("Hello {name}", "(hola|buenas) {name}; {name} hola", "Latn", "greeting") == "placeholder mismatch")
    wm, wk = mask(en_table, True)
    check("mask hides the table values of a word list", "=inbox" not in wm and "40" not in wm and wm.count("=[") == 3, wm)
    check("mask/unmask round-trips a word list", unmask(wm, wk, True) == en_table, unmask(wm, wk, True))
    lm2, lk2 = mask(en_list, True)
    check("mask keeps the list signs of a word list", "(turn|switch)" in lm2 and "[the]" in lm2 and "{name}" not in lm2, lm2)

    class _Lists(Provider):
        """Answers a word list the way an instruct model does: more rows, more entries, the markers kept."""
        reads_word_lists = True
        seen: list = []

        def _run(self, texts, target):
            self.seen.append((self.word_lists, list(texts)))
            return [t.replace("forty=", "cuarenta=").replace("tasks=[1]", "tareas=[1]; pendientes=[1]") for t in texts]

    lp = _Lists()
    got = lp.translate_batch([en_table], "es", True)[0]
    check("a word list batch puts every copy of a value back",
          got == "(inbox|mail)=inbox; tareas=tasks; pendientes=tasks; cuarenta=40", str(got))
    check("a word list batch runs under the word list rules", lp.seen[-1][0] is True and lp.word_lists is False)
    check("a provider that reads no instructions gets no word list",
          Provider().translate_batch([en_list], "es", True) == [None])
    check("the word list rules name the form",
          "(a|b)" in WORD_LIST_RULES and "[a|b]" in WORD_LIST_RULES and "semicolon" in WORD_LIST_RULES and "{placeholder}" in WORD_LIST_RULES)
    # Every English word list of the catalogues reads, and passes its own check as a translation of itself.
    lists = 0
    for ns in list_namespaces(LOCALES_DIR):
        if ns == LANG_NS:
            continue
        for key, text in load(english_source(ns, LOCALES_DIR)).items():
            if is_word_list(key) and isinstance(text, str):
                lists += 1
                why = word_list_error(text) or qa(text, text, "Latn", key)
                m3, k3 = mask(text, True)
                if why is None and unmask(m3, k3, True) != text:
                    why = "mask does not round-trip"
                if why:
                    check(f"English word list {ns}.{key} reads", False, why)
    check(f"every English word list reads ({lists})", lists > 0)

    # --- the checks of text_checks.py, through qa(), as every provider gets them ---
    def gate(src, out, ns="auth", locale="es", family="one_other", place=None, script="Latn"):
        return qa(src, out, script, "k", ns=ns, locale=locale, family=family, place=place)

    two = "{n} day left | {n} days left"
    check("two plural forms pass", gate(two, "{n} día restante | {n} días restantes") is None)
    check("a lost plural form is caught", "plural forms" in str(gate(two, "{n} días restantes")))
    check("a lost bar in one form is caught", gate("Home | Homes", "Casa Casas") is not None)
    six = " | ".join(["لا أيام", "يوم واحد", "يومان", "{n} أيام", "{n} يومًا", "{n} يوم"])
    check("Arabic gives six forms", gate(two, six, locale="ar", family="arabic", script="Arab") is None,
          str(gate(two, six, locale="ar", family="arabic", script="Arab")))
    check("two forms are too few for Arabic", gate(two, "{n} يوم | {n} أيام", locale="ar", family="arabic") is not None)
    check("Japanese gives one form", gate(two, "残り{n}日", locale="ja", family="other", script="Jpan") is None)
    check("the last form keeps its placeholder", gate(two, "{n} día | días") is not None)
    srv = "{1} You have :count task.|[2,*] You have :count tasks."
    check("a server plural keeps its conditions",
          gate(srv, "{1} Tiene :count tarea.|[2,*] Tiene :count tareas.", ns=LANG_NS) is None)
    check("a server plural that lost a condition is caught",
          gate(srv, "{1} Tiene :count tarea.|Tiene :count tareas.", ns=LANG_NS) is not None)
    check("a server plural in three plain forms passes for Polish",
          gate(srv, "Masz :count zadanie.|Masz :count zadania.|Masz :count zadań.", ns=LANG_NS, locale="pl") is None)
    check("a bar as a character on the server is no plural",
          gate("Exactly one of yes|no|abstain.", "Exactamente uno de sí|no|abstención.", ns=LANG_NS) is None)
    for label, bad in (("an invented placeholder", "Escriba { nombre }"), ("an invented list placeholder", "Escriba {0}"),
                       ("a link to another key", "Escriba @:demo.k"), ("a sign written as a literal", "Escriba {'<'}b"),
                       ("a tag with no end", "Escriba <img src=x onerror=alert(1) "), ("a tag with a slash", "Escriba <svg/onload=alert(1)>"),
                       ("an open comment", "Escriba <!-- "), ("a text direction override", "Escriba \u202eabc"),
                       ("an isolate that stays open", "Escriba \u2067abc"), ("a control character", "Escriba \x00 aquí")):
        check(f"{label} is refused", gate("Write to the person", bad) is not None)
    check("a closed isolate and a direction mark pass",
          gate("Write to the person", "اكتب إلى \u2068الشخص\u2069\u200f", locale="ar", family="arabic", script="Arab") is None)
    check("a smaller-than sign with a blank passes", gate("Below the limit", "Límite < 5 personas") is None)
    pm, pk = mask(two)
    check("the forms of a plural share a marker", pm == "[0] day left | [0] days left" and unmask(pm, pk) == two, pm)
    for label, bad in (("a raw @", "Escriba a ana@correo"), ("an open brace", "Escriba {nombre"),
                       ("a bar that makes a plural", "Escriba | Lea"), ("a marker", "Escriba [0]")):
        check(f"{label} is caught", gate("Write to the person", bad) is not None)
    check("a written-out @ passes", gate("Your {'@'}address", "Su dirección {'@'}") is None)
    check("the server catalogue may hold @", gate("Write to us", "Escriba a a@b", ns=LANG_NS) is None)
    tagged = 'Open <a href=&quot;/x&quot;>the page</a> <em>now</em>'
    check("HTML tags kept pass, in either spelling of a quote",
          gate(tagged, 'Abra <em>ahora</em> <a href="/x">la página</a>') is None)
    check("a lost HTML tag is caught", gate(tagged, 'Abra <a href="/x">la página</a> ahora') is not None)
    check("a changed HTML tag is caught", gate(tagged, 'Abra <a href="/y">la página</a> <em>ahora</em>') is not None)
    check("a button that explodes is refused", gate("Go", "Vaya ahora mismo a la página siguiente de esta guía", place="button") is not None)
    check("the same text away from a button passes", gate("Go", "Vaya ahora mismo a la página siguiente de esta guía") is None)
    check("a marker in the digits of another script is put back", unmask("[०] दिन 【1】", ["{a}", "{b}"]) == "{a} दिन {b}")
    kinds = lambda *a, **k: [n[0] for n in text_checks.notes(*a, **{"glossary": {}, **k})]  # noqa: E731
    check("text left in English is a note", kinds("Close the page", "Close the page") == ["english"])
    check("a code is no note", kinds("handle.secret · Art. II §2", "handle.secret · Art. II §2") == [])
    check("a term that is not used is a note",
          kinds("The quorum holds", "Hay suficientes", glossary={"Quorum": "Quórum"}) == ["glossary"])
    check("an inflected term is no note",
          kinds("The Judges sit", "Los jueces se reúnen", glossary={"Judge": "Juez"}) == [])
    check("a long button is a note", kinds("Halt run", "Detener la ejecución", place="button") == ["button"])
    marks = {_short_hash("k", KEY_CHARS): _short_hash("Old", 3) + _short_hash("Viejo", 3)}
    keys = {ns: list(english_catalog(ns)) for ns in run_namespaces() if ns != LANG_NS}
    check("no two keys of a catalogue share a mark",
          all(len({_short_hash(k, KEY_CHARS) for k in ks}) == len(ks) for ks in keys.values()))
    check("a changed English text is seen", english_changed(marks, "k", "New", "Viejo"))
    check("a text another hand wrote since is left alone", not english_changed(marks, "k", "New", "Nuevo"))
    check("a text without a mark is left alone", not english_changed({}, "k", "New", "Viejo"))

    failed = [c for c in cases if not c[1]]
    for label, ok, detail in cases:
        print(f"  {'ok  ' if ok else 'FAIL'}  {label}" + (f"   [{detail}]" if not ok and detail else ""))
    print(f"\n  {len(cases) - len(failed)}/{len(cases)} passed")
    return 1 if failed else 0


def smoke(args, reg) -> int:
    """
    Translate a handful of real strings through the provider and print them,
    with the qa() verdict for each. Writes NOTHING. This is how a local model is
    compared against another before a full pass is authorised.
    """
    namespaces = run_namespaces(args.namespace)
    picks: list[tuple[str, str, str]] = []
    for ns in namespaces:
        for key, text in read_catalog(ns, english_source(ns, LOCALES_DIR)).items():
            m, _ = mask(text)
            if re.sub(r"\[\d+\]", "", m).strip():
                picks.append((ns, key, text))
            if len(picks) >= args.smoke:
                break
        if len(picks) >= args.smoke:
            break

    script = reg[args.locale].get("script") or "Latn"
    glossary = glossary_terms(args.locale)
    provider = make_provider(args.provider, glossary, model=args.model, lang=reg[args.locale],
                             effort=getattr(args, "effort", None))
    model_note = f" model={getattr(provider, 'model', '-')}" if args.provider in ("ollama", "claude") else ""
    print(f"\nsmoke  en -> {args.locale} ({reg[args.locale]['endonym']})   "
          f"provider={args.provider}{model_note}   strings={len(picks)}   [NO WRITE]\n")

    outs: list = [None] * len(picks)
    for as_list in (False, True):
        at = [n for n, (_, key, _) in enumerate(picks) if is_word_list(key) == as_list]
        if at:
            for n, o in zip(at, provider.translate_batch([picks[n][2] for n in at], args.locale, as_list)):
                outs[n] = o
    ok = 0
    for (ns, key, text), out in zip(picks, outs):
        reason = qa(text, out, script, key, **where(ns, args.locale, reg, key))
        verdict = "PASS" if reason is None else f"SKIP ({reason})"
        if reason is None:
            ok += 1
        print(f"  [{ns}] {key}")
        print(f"    en : {text}")
        print(f"    {args.locale:<3}: {out}")
        print(f"    qa : {verdict}\n")
    print(f"  {ok}/{len(picks)} passed qa   [nothing written]")
    return 0


def main() -> int:
    if "--self-test" in sys.argv:
        return self_test()
    ap = argparse.ArgumentParser(description="Machine-translate the message catalogs.")
    ap.add_argument("--locale", required=True)
    ap.add_argument("--namespace")
    ap.add_argument("--provider", default="stub", choices=["stub", "nllb", "claude", "ollama"])
    ap.add_argument("--limit", type=int)
    ap.add_argument("--chunk", type=int, default=40)
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--run-id", help="with --force: the run this worker belongs to, so a resume "
                                     "does not translate the same strings again")
    ap.add_argument("--yes-spend", action="store_true")
    ap.add_argument("--model", help="ollama: model tag (default OLLAMA_MODEL or llama3.1:8b). "
                                    "claude: model id (default: the model table's choice for the language)")
    ap.add_argument("--effort", choices=["low", "medium", "high", "xhigh", "max"],
                    help="claude: effort level (default: the model's own default)")
    ap.add_argument("--smoke", type=int, metavar="N",
                    help="translate N strings through the provider and print them; write NOTHING")
    ap.add_argument("--yes-run", action="store_true",
                    help="required for a full --provider ollama pass (no --limit, no --smoke); a full "
                         "local-model pass is the operator's GO. Smoke and --limit runs do not need it.")
    args = ap.parse_args()

    reg = registry()
    if args.locale not in reg:
        print(f"[{args.locale}] is not in the locale registry — see config/locales.php")
        return 2
    # Spending is the operator's call. A dry run spends nothing and needs no gate.
    if args.provider == "claude" and not args.dry_run and not args.yes_spend:
        print("--provider claude spends money. Re-run with --yes-spend if that is intended.")
        return 2
    # A full local-model pass is the operator's GO. A bounded --limit or a
    # --smoke run needs no gate; a full pass does.
    if (args.provider == "ollama" and not args.dry_run and args.smoke is None
            and args.limit is None and not args.yes_run):
        print("--provider ollama runs a full local-model pass. That is the operator's GO.\n"
              "Re-run with --yes-run for a full pass, or --smoke N / --limit N for a bounded run.")
        return 2

    if args.smoke is not None:
        return smoke(args, reg)

    namespaces = run_namespaces(args.namespace)
    if not namespaces:
        print("no English catalogs — run scripts/i18n/extract.mjs --write first")
        return 2

    script = reg[args.locale].get("script") or "Latn"
    glossary = glossary_terms(args.locale)
    lock = RunLock(args.locale)
    if not args.dry_run and not lock.acquire():
        print(f"another worker has [{args.locale}] — nothing started. "
              "translate_run.py --resume takes it over; --halt parks it.")
        return 2
    try:
        provider = None if args.dry_run else make_provider(
            args.provider, glossary, model=args.model, lang=reg[args.locale], effort=args.effort)
    except Exception as exc:  # noqa: BLE001
        # No SDK, no credentials, no model weights: say it and end with a
        # code the orchestrator records, never a silent trace.
        print(f"cannot start provider {args.provider}: {type(exc).__name__}: {exc}\n"
              "The operator places the credentials; this script never will.")
        return 2
    model = getattr(provider, "model", None)

    # What is outstanding in every catalogue, by the one rule (pending_entries),
    # so the bar has a real denominator and each catalogue has its own count.
    per_ns: dict[str, dict] = {}
    outstanding = 0
    for _ns in namespaces:
        _pending = pending_entries(_ns, args.locale, args.force, args.run_id)[0]
        if _pending:
            per_ns[_ns] = {"total": len(_pending), "done": 0, "review": 0, "left": len(_pending)}
            outstanding += len(_pending)
    beat = None if args.dry_run else Heartbeat(args.locale, script, args.provider, outstanding, model)
    if beat is not None:
        beat.beat(state="loading", namespaces=per_ns,
                  device=getattr(provider, "device", "n/a"))

    print(f"\ntranslate-catalog  en -> {args.locale} ({reg[args.locale]['endonym']})")
    print(f"provider: {args.provider}{'  [DRY RUN]' if args.dry_run else ''}"
          f"{f'   model: {model}' if model else ''}"
          f"   glossary terms: {len(glossary)}   catalogues: {len(namespaces)}")

    total_new = total_skip = total_kept = 0
    errors = consecutive_errors = 0
    aborted = False
    started = time.time()

    usage_path = RUN_DIR / "usage" / f"{args.locale}.json"
    usage_before = {} if args.dry_run else load(usage_path)
    if usage_before.get("model") != model:
        usage_before = {}
    chars_done = 0

    def record_usage() -> None:
        """Measured token use, for the dry-run report's next estimate. Added to
        what earlier runs of this model measured, and set against the English
        that was finished, so the tokens of a retry are in the ratio."""
        usage = getattr(provider, "usage", None)
        if not usage or not usage.get("requests"):
            return
        row = {k: usage[k] + int(usage_before.get(k) or 0) for k in ("requests", "input_tokens", "output_tokens")}
        row["source_chars"] = chars_done + int(usage_before.get("source_chars") or 0)
        _write_atomic(usage_path, dict(row, locale=args.locale, model=model, script=script, at=time.time()))

    def progress(ns: str) -> dict:
        """The visible numbers: left, and the estimate from the rate so far."""
        processed = total_new + total_skip
        left = max(outstanding - processed, 0)
        elapsed = max(time.time() - started, 0.001)
        eta = round(left / (processed / elapsed)) if processed else None
        return {"done": total_new, "review": total_skip, "left": left, "eta_secs": eta,
                "namespace": ns, "namespaces": per_ns, "errors": errors,
                "usage": getattr(provider, "usage", None),
                "device": getattr(provider, "device", "n/a")}

    for ns in namespaces:
        pending, kept, source, target, meta = pending_entries(ns, args.locale, args.force, args.run_id)
        total_kept += kept
        if not source or not pending:
            continue
        tgt_path = locale_catalog(ns, args.locale, LOCALES_DIR)
        meta_path = META_DIR / args.locale / f"{ns}.json"
        if args.limit is not None:
            room = args.limit - total_new
            if room <= 0:
                break
            pending = pending[:room]

        print(f"\n  {ns}: {len(pending)} to translate ({len(target)} already carried)")

        if args.dry_run:
            total_new += len(pending)
            continue

        def check(key: str, src_text: str, out: str | None) -> str | None:
            return qa(src_text, out, script, key, **where(ns, args.locale, reg, key))

        # THE ETL RULE: bounded, committed chunks with visible progress.
        if beat is not None:
            beat.beat(state="translating", namespace=ns)
        ns_row = per_ns.setdefault(ns, {"total": len(pending), "done": 0, "review": 0, "left": len(pending)})
        seen = 0
        forced = forced_path(args.run_id, args.locale, ns) if args.force and args.run_id else None
        again = load(forced).get("keys", []) if forced else []

        for n_chunk, batch in enumerate(chunks(pending, args.chunk), start=1):
            # The halt flag is checked HERE, at a committed boundary — never
            # mid-chunk. Halting can therefore never cost more than one chunk,
            # and never leaves a half-written catalog.
            if halted():
                print("    halt requested — parking at a committed boundary")
                if beat is not None:
                    beat.retire("halted")
                return HALTED_EXIT

            texts = [t for _, t in batch]
            if beat is not None:
                beat.beat(current=[t[:90] for t in texts[:6]])
            t0 = time.time()
            # Word lists (spoken_words_*) go as their own request with their own
            # rules. A provider that reads no instructions gets none of them:
            # they go to review with the reason, never a word-for-word guess.
            outs: list = [None] * len(batch)
            try:
                for as_list in (False, True):
                    at = [n for n, (key, _) in enumerate(batch) if is_word_list(key) == as_list]
                    if at and (provider.reads_word_lists or not as_list):
                        for n, o in zip(at, provider.translate_batch([texts[n] for n in at], args.locale, as_list)):
                            outs[n] = o
            except Exception as exc:                      # noqa: BLE001
                # The strings of this chunk stay untranslated and unmarked, so
                # the next run takes them again. The worker ends with a
                # non-zero code, so the run does not report this language done.
                errors += 1
                consecutive_errors += 1
                print(f"    chunk {n_chunk}: provider error — {type(exc).__name__}: {exc}", flush=True)
                if beat is not None:
                    beat.beat(**progress(ns))
                if consecutive_errors >= 3:
                    # Three chunks in a row is a provider that does not answer
                    # (no credentials, no credit, no network). Going on would
                    # fail every remaining chunk the same way.
                    print("    three provider errors in a row — stopping this language. "
                          "The operator places the credentials; this script never will.")
                    aborted = True
                    break
                continue
            consecutive_errors = 0

            wrote = 0
            written: dict[str, tuple[str, str]] = {}
            for (key, src_text), out in zip(batch, outs):
                as_list = is_word_list(key)
                if as_list and not provider.reads_word_lists:
                    total_skip += 1
                    ns_row["review"] += 1
                    meta.setdefault(key, {}).update(
                        {"status": "review", "provider": provider.name,
                         "reason": "word list: needs a provider that reads instructions (ollama or claude)"})
                    continue
                reason = check(key, src_text, out)
                if reason:
                    # One retry alone: the string is the whole request this time.
                    try:
                        out2 = provider.translate_batch([src_text], args.locale, as_list)[0]
                    except Exception:  # noqa: BLE001
                        out2 = None
                    reason2 = check(key, src_text, out2)
                    if reason2 is None:
                        out, reason = out2, None
                if reason:
                    total_skip += 1
                    ns_row["review"] += 1
                    meta.setdefault(key, {}).update(
                        {"status": "review", "reason": reason, "provider": provider.name})
                    continue
                target[key] = out
                written[key] = (src_text, out)
                meta.setdefault(key, {}).update(
                    {"status": "machine", "provider": provider.name})
                wrote += 1
                total_new += 1
                ns_row["done"] += 1
                again.append(key)

            # commit the chunk before starting the next one
            write_catalog(ns, tgt_path, target, source)
            dump(meta_path, meta)
            mark_source(ns, args.locale, written)
            if forced:
                commit_json(forced, {"keys": again})
            chars_done += sum(len(t) for t in texts)
            record_usage()
            seen += len(batch)
            ns_row["left"] = max(ns_row["total"] - ns_row["done"] - ns_row["review"], 0)
            if beat is not None:
                beat.beat(chunk_secs=round(time.time() - t0, 2), **progress(ns))
            print(f"    [{seen:>5}/{len(pending)}] +{wrote} "
                  f"({time.time() - t0:.1f}s)", flush=True)

        if aborted or (args.limit is not None and total_new >= args.limit):
            break

    elapsed = time.time() - started
    print(f"\n  translated {total_new}   skipped-to-review {total_skip}   "
          f"already carried {total_kept}   provider errors {errors}   in {elapsed:.1f}s")
    if total_new and not args.dry_run:
        rate = total_new / max(elapsed, 0.001)
        # `outstanding` was counted before the loop by the loop's own rule; the
        # old line divided a hard-coded 3,366 (a stale catalogue size).
        left = max(outstanding - total_new - total_skip, 0)
        print(f"  {rate:.1f} strings/sec  ->  {left:,} strings still to translate for [{args.locale}]: "
              f"~{left / max(rate, 0.001) / 60:.1f} min at this rate")
    if args.dry_run:
        print("\n  dry run — nothing written")
    else:
        print("\n  re-run scripts/i18n/check.mjs to see the coverage move")
    usage = getattr(provider, "usage", None)
    if usage and usage.get("requests"):
        print(f"  tokens: {usage['input_tokens']:,} in, {usage['output_tokens']:,} out, "
              f"{usage['requests']:,} requests")
    if beat is not None:
        beat.beat(**progress(None))
        # A finished lane reads as done, never as a stall; a lane that lost
        # chunks to provider errors reads as failed, never as done.
        beat.retire("failed" if errors else "done")
    return 3 if errors else 0


if __name__ == "__main__":
    # A Windows host console is cp1252; a Devanagari string in a smoke line
    # must never crash the run (2026-09-15). The catalogs are always UTF-8.
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
