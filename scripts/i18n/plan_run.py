#!/usr/bin/env python3
"""
CGA - scripts/i18n/plan_run.py
A complete run of one language without a paid API. The translators are agents
that can read files and write files. This script writes their work files and
reads their answer files.

IT CALLS NO MODEL AND SPENDS NOTHING. The masks, the checks, the source marks
and the writer are those of translate_catalog.py. The proposals of a second
reading go to the place of second_pass.py.

THE FOLDER OF A RUN (--out)
  instructions.md      one file for the language; a translator reads it once
  work/0001.txt        one unit of work. The translator writes answers/0001.txt
  answers/             one answer file for each work file, with the same name
  work/0290-retry.txt  the refused and missing texts, each with the reason
  plan/, taken/        this script's own record. Translators do not touch it
  reports/             lists for a person: text left in English, a settled term
                       that is not used, buttons that grew, texts refused for good

ONE LINE FOR ONE TEXT. A work line is "17kf Text ## place". The answer line is
"17kf Translated text". The two letters of an id come from the text, so a line
number that slips does not match. The last line of an answer file is END.

WHAT A FAULT COSTS
  an answer file that is missing      that file stays open
  a file without END (a killed        the texts it holds count, without its last
  translator)                         line; the rest go to a retry file
  an id that is missing, doubled,     that text only
  changed or not of this file
  a text that fails a check           that text only, with the reason
  a kill of take                      the file in work; take reads it again
  in a second reading: no END, or a   that whole file, because each text it does
  line that is not of this file       not name would count as read
A catalogue is written whole by replacement, never in part.

Usage:
  python3 scripts/i18n/plan_run.py export --locale es --force --out storage/app/i18n-plan/es
  python3 scripts/i18n/plan_run.py take   --locale es --out storage/app/i18n-plan/es
  python3 scripts/i18n/plan_run.py status --locale es --out storage/app/i18n-plan/es
  python3 scripts/i18n/plan_run.py export --locale es --pass second --out storage/app/i18n-plan/es-second
  python3 scripts/i18n/plan_run.py --self-test

export options:
  --force        every text a person has not reviewed, also those the language holds
  --corrected F  also the texts the language holds that name a corrected term without its new word
  --made-by M    also the texts the language holds whose record names one of these makers, for example
                 ollama,nllb (the old local models). The word none takes the texts that have no
                 record of a maker. A text that a person reviewed or locked stays.
                 (F is JSON: {"terms": {"Quorum": {"new": "..."}}})
  --namespace NS one catalogue only
  --chunk N      most texts for each work file (default 200)
  --chars N      most characters of a work file (default: from the script of the
                 language and the token estimates of the model table)
  --limit N      stop after N texts (a bounded test)
  --model ID     the model named in the records (default: the model table's choice)
  A second export into the same folder adds only texts the folder does not hold.
take options:
  --tries N      how often one text may be asked (default 3). A higher number on a
                 later take asks again for the texts refused for good.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
import time
from collections import Counter, defaultdict
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import languages  # noqa: E402
import model_table  # noqa: E402
import second_pass  # noqa: E402
import text_checks  # noqa: E402
import translate_catalog as tc  # noqa: E402

BREAK = "⏎"               # a line break inside a text, so a text stays one line
AFTER = " ## "            # what follows a text on its line
END = "END"
# The answer one file asks for, in tokens. A file is written in one go, and one
# that is cut is lost work, so this stays far below what a reply can hold.
ANSWER_TOKENS = 8000
CLOSED = {"accepted", "kept", "stale"}     # states with nothing left to ask

# What a translator of one language must know: the form of address, one settled word for each word of the app,
# rules of writing, and how people talk to an assistant. A language without a file takes the general rule.
USAGE = tc.I18N / "glossary" / "usage"
REGISTER_GENERAL = ("Use the polite form of address that public services of this language use for an adult "
                    "reader, and use the same form everywhere.")


def usage(locale: str) -> dict:
    path = USAGE / f"{locale}.json"
    return json.loads(path.read_text(encoding="utf-8")) if path.is_file() else {}


# ─── The folder ───────────────────────────────────────────────────────────────
class Folder:
    def __init__(self, out: Path):
        self.out = out

    def path(self, part: str, name: str) -> Path:
        suffix = "txt" if part in ("work", "answers", "reports") else "json"
        return self.out / part / f"{name}.{suffix}"

    def run(self) -> dict:
        return strict(self.out / "run.json")

    def plans(self) -> dict[str, dict]:
        """name -> plan, in the order they were written."""
        return {p.stem: strict(p) for p in sorted((self.out / "plan").glob("*.json"))}

    def taken(self) -> dict[str, dict]:
        return {p.stem: strict(p) for p in sorted((self.out / "taken").glob("*.json"))}

    def answer(self, name: str) -> bytes | None:
        try:
            return self.path("answers", name).read_bytes()
        except FileNotFoundError:
            return None


def strict(path: Path) -> dict:
    tc.refuse_broken(path)
    return tc.load(path)


def digest(text: str) -> str:
    return hashlib.sha1(text.encode("utf-8")).hexdigest()[:12]


def letters(ns: str, key: str, text: str) -> str:
    n = int(hashlib.sha1(f"{ns}\0{key}\0{text}".encode("utf-8")).hexdigest()[:6], 16)
    return chr(97 + n % 26) + chr(97 + n // 26 % 26)


def one_line(text: str) -> str:
    return text.replace("\r\n", "\n").replace("\n", BREAK)


# ─── Export ───────────────────────────────────────────────────────────────────
def char_budget(script: str, second: bool, table: dict) -> int:
    """English characters of one work file: what ANSWER_TOKENS can answer."""
    est = table["estimate"]
    ratios = est["output_tokens_per_source_token"]
    budget = int(ANSWER_TOKENS * est["english_chars_per_token"] / float(ratios.get(script, ratios["default"])))
    # A second reading answers with changes only, and its file holds both texts.
    return budget * 2 if second else budget


def place_note(ns: str, key: str, text: str) -> str:
    """What follows a text: its place on a page, for a very short text also its
    key, and the note on its meaning (glossary/notes.json). Nothing when none helps."""
    if tc.is_word_list(key):
        return f"{AFTER}word list: {key.rsplit('.', 1)[-1].removeprefix(tc.WORD_LIST_PREFIX)}"
    known = []
    if ns != tc.LANG_NS:
        place = tc.place_of(ns, key)
        if place:
            known.append(place)
        tail = key.rsplit(".", 1)[-1]
        slug = re.sub(r"[^a-z0-9]+", "_", text.lower()).strip("_")
        if len(text.split()) <= 2 and tail != slug and not tail.startswith(slug):
            known.append(tail)
    note = tc.note_of(ns, key, text)
    if note:
        known.append(f"NOTE: {note}")
    return AFTER + "; ".join(known) if known else ""


def describe(ns: str) -> str:
    from export_master import NAMESPACE_CONTEXT

    if ns == tc.LANG_NS:
        return "server messages (server plurals)"
    if ns == "_root":
        return "header, menu and footer of every page"
    note = NAMESPACE_CONTEXT.get(ns)
    return f"{ns}: {note}" if note else ns


def write_work(folder: Folder, name: str, kind: str, rows: dict[str, dict], reasons: dict[str, str]) -> None:
    """One work file and its plan. The plan is written last: a work file with no
    plan is not part of the run, and the next export writes its name again."""
    lines = [f"File {name}. {len(rows)} texts. Answer file: answers/{name}.txt"]
    if kind == "words":
        lines.append("WORD LISTS: see that section of the instructions.")
    head = None
    for tid, row in rows.items():
        ns, key, en = row["ns"], row["key"], row["en"]
        group = (ns, key.split(".")[0] if "." in key and ns != tc.LANG_NS else "")
        if group != head:
            named = head is not None and head[0] == ns
            head = group
            lines.append("# " + (group[1] if named else " / ".join(x for x in (describe(ns), group[1]) if x)))
        if tid in reasons:
            lines.append(f"! refused before: {reasons[tid]}")
        if kind == "second":
            lines += [f"{tid} {one_line(en.strip())}{place_note(ns, key, en)}", f"= {one_line(row['cur'].strip())}"]
        else:
            masked, _ = tc.mask(en, kind == "words")
            lines.append(f"{tid} {one_line(masked.strip())}{place_note(ns, key, en)}")
    lines.append(END)
    tc.commit_text(folder.path("work", name), "\n".join(lines) + "\n")
    tc.commit_json(folder.path("plan", name), {"kind": kind, "rows": rows})


def write_files(folder: Folder, items: list[tuple[str, str, dict]], first: int, chunk: int, chars: int,
                suffix: str = "", reasons: dict | None = None) -> list[str]:
    """(id, kind, row) items as numbered files, one kind in each file."""
    names = []
    for kind in ("text", "words", "second"):
        mine = [(tid, row) for tid, k, row in items if k == kind]
        size = lambda e: e[1]["en"] + e[1].get("cur", "")  # noqa: E731
        for batch in tc.chunks(mine, chunk, chars, text_of=size):
            name = f"{first + len(names):04d}{suffix}"
            write_work(folder, name, kind, dict(batch), reasons or {})
            names.append(name)
    return names


def with_old_word(row: dict, corrected: dict[str, str]) -> list[tuple[str, str]]:
    """The texts the language holds that name a corrected term and do not have its new word.
    A text that a person reviewed or locked is never among them."""
    if not corrected:
        return []
    waiting = {k for k, _ in row["pending"]}
    return [(k, en) for k, en, current in row["second"] if k not in waiting and any(
        kind == "glossary" for kind, _ in text_checks.notes(en, current, glossary=corrected))]


def by_old_maker(row: dict, makers: set[str]) -> list[tuple[str, str]]:
    """The texts the language holds that one of these makers wrote (the provider of the record of
    the text). A text equal to the English is among them: an old model often left the English in
    place. The maker "none" stands for a text with no record of a maker. A text that a person
    reviewed or locked is never among them."""
    if not makers:
        return []
    makers = {"" if m == "none" else m for m in makers}
    waiting = {k for k, _ in row["pending"]}
    meta, target = row.get("meta") or {}, row.get("target") or {}
    found = []
    for key, en in (row.get("english") or {}).items():
        record, current = meta.get(key) or {}, target.get(key)
        if (isinstance(en, str) and key not in waiting and isinstance(current, str) and current.strip()
                and record.get("status") not in tc.PROTECTED_STATUS and str(record.get("provider") or "") in makers):
            found.append((key, en))
    return found


def export(args, reg: dict) -> int:
    folder, second = Folder(args.out), args.which == "second"
    table = model_table.load()
    old = folder.run()
    if old and (old.get("locale"), old.get("pass")) != (args.locale, args.which):
        print(f"{args.out} holds a run of [{old.get('locale')}], pass {old.get('pass')}. Give another --out.")
        return 2
    plans = folder.plans()
    held = {(r["ns"], r["key"], r["en"], r.get("cur")) for p in plans.values() for r in p["rows"].values()}
    number = max([int(re.match(r"\d+", tid).group()) for p in plans.values() for tid in p["rows"]], default=0)
    script = reg[args.locale].get("script") or "Latn"
    corrected = {t: r["new"] for t, r in tc.load(args.corrected)["terms"].items()} if args.corrected else {}
    makers = {m.strip() for m in (args.made_by or "").split(",") if m.strip()}
    items: list[tuple[str, str, dict]] = []
    copies: dict[str, dict] = {}
    already = chars = 0
    for ns in tc.run_namespaces(args.namespace):
        row = tc.survey(ns, args.locale, args.force)
        if second:
            work = [(k, en, cur) for k, en, cur in second_pass.unread(args.locale, ns, row["second"])]
        else:
            work = [(k, en, None) for k, en in row["pending"]]
            work += [(k, en, None) for k, en in with_old_word(row, corrected)]
            have = {k for k, _, _ in work}
            work += [(k, en, None) for k, en in by_old_maker(row, makers) if k not in have]
        for key, en, cur in work:
            if (ns, key, en, cur) in held:
                already += 1
                continue
            if args.limit is not None and len(items) + len(copies) >= args.limit:
                break
            number += 1
            tid = f"{number}{letters(ns, key, en)}"
            entry = {"ns": ns, "key": key, "en": en}
            if second:
                entry["cur"] = cur
            else:
                # The value the language holds now. When take finds another one,
                # a person changed it in between, and the person's text stays.
                current = row["target"].get(key)
                entry["held"] = digest(current) if isinstance(current, str) else None
            words = tc.is_word_list(key)
            if not second and not text_checks.has_words(re.sub(r"\[\d+\]", "", tc.mask(en, words)[0])):
                copies[tid] = entry            # only codes, tokens and signs: nothing to translate
                continue
            items.append((tid, "second" if second else "words" if words else "text", entry))
            chars += len(en)
    model = args.model or old.get("model") or model_table.chosen_for(args.locale, table)
    tc.commit_text(args.out / "instructions.md", instructions(args.locale, reg, second))
    tc.commit_json(args.out / "run.json", {
        "locale": args.locale, "pass": args.which, "model": model, "force": bool(args.force or old.get("force")),
        "chunk": args.chunk, "chars": args.chars or char_budget(script, second, table)})
    (args.out / "answers").mkdir(exist_ok=True)
    first = max([int(n[:4]) for n in plans], default=0) + 1
    if copies:
        tc.commit_json(folder.path("plan", f"{first:04d}-copy"), {"kind": "copy", "rows": copies})
        first += 1
    names = write_files(folder, items, first, args.chunk, folder.run()["chars"])
    est = table["estimate"]
    print(f"\nplan-run export  en -> {args.locale} ({reg[args.locale]['endonym']})   pass: {args.which}   model: {model}")
    print(f"  {len(items):,} texts, {chars:,} characters of English, in {len(names)} work files"
          + (f" ({names[0]} to {names[-1]})" if names else ""))
    if copies:
        print(f"  {len(copies):,} texts hold no words; take copies them")
    if already:
        print(f"  {already:,} texts are in this folder already; not written again")
    if items:
        ratio = float(est["output_tokens_per_source_token"].get(script, est["output_tokens_per_source_token"]["default"]))
        source = chars / est["english_chars_per_token"]
        print(f"  estimate: {source:,.0f} tokens of English"
              + ("" if second else f", {source * ratio:,.0f} tokens of answers")
              + ", without the instructions and the thinking of the translators")
    print(f"  {args.out.as_posix()}/instructions.md first, then work/NNNN.txt -> answers/NNNN.txt")
    return 0


# ─── The instructions of a language ───────────────────────────────────────────
def instructions(locale: str, reg: dict, second: bool) -> str:
    name = reg[locale].get("name") or locale
    glossary = tc.glossary_terms(locale)
    fixed = sorted(t for t, r in glossary.items() if t == r)
    terms = "\n".join(f"- {t} = {r}" + (f" ({c})" if (c := tc.term_context(t)) else "")
                      for t, r in glossary.items() if t != r)
    family = reg[locale].get("plural")
    kinds = languages.PLURAL_FAMILIES.get(family or "", ["one", "other"])
    need = text_checks.browser_forms(family, 2)[0]
    server = text_checks.server_forms(locale)
    if need == 1:
        browser_rule = "Write one form, with no bar."
    else:
        browser_rule = f"Write {need} forms, in this order: {', '.join(kinds[:need])}. Put \" | \" between the forms."
    if server == len(kinds[:need]) == 2:
        server_rule = "Keep the signs in front of each form ({1} and [2,*]) and the bar. No sign in the English: write two forms."
    else:
        server_rule = (f"When the English has {{0}}, keep every sign and every form. Else write "
                       + ("one form with no bar and no sign" if server == 1 else
                          f"{server} forms with a bar between them and no {{1}} or [2,*]")
                       + (f". The order is: {text_checks.SERVER_ORDER[locale]}." if locale in text_checks.SERVER_ORDER
                          else f". The order is the plural order of {name}." * (server > 1)))
    known = usage(locale)
    listed = lambda key: "\n".join(f"- {r}" for r in known.get(key, []))  # noqa: E731
    notes = "".join([
        "\nWords of the app, always the same word for the same thing:\n"
        + "\n".join(f"- {en} = {word}" for en, word in known["app_words"].items()) + "\n" if known.get("app_words") else "",
        f"\nRules of {name}:\n{listed('rules')}\n" if known.get("rules") else "",
        f"\nOnly for word lists (what a person says to the voice assistant):\n{listed('voice')}\n" if known.get("voice") else "",
    ])
    common = f"""## Language

{known.get("address", REGISTER_GENERAL)}
Plain, exact, short sentences. No official or legal tone. Correct spelling, accents and punctuation of {name}.
""" + ("The language is written from right to left. Write natural text and do not reverse markers.\n"
       if reg[locale].get("dir") == "rtl" else "") + notes + f"""
Add nothing: no explanation, no note, no word the English does not say. Leave nothing out.
Translate the meaning, not word for word. Leave no English word when {name} has one.
Do not translate names of products and people, file names, commands, addresses and codes.
A NOTE after ## says what an English text means. Follow it and do not write it.
"""+ (f"""
## Meanings

{meanings}
""" if (meanings := tc.meaning_rules()) else "") + f"""
## Settled terms

Use these renderings, with the ending the sentence needs. A term used as an ordinary word of another meaning is free.
{terms or '- none settled yet'}
""" + (f"Keep in English: {', '.join(fixed)}.\n" if fixed else "")
    plural = f"""## Plural forms

A bar | in an English text separates its plural forms (singular | plural).
Pages: {browser_rule}
Under "server messages": {server_rule}
Use | in no other text.
"""
    if second:
        return f"""# Second reading: {name}

You read each {name} translation again beside its English. Read this file once. Then take work files one by one.
A work file holds two lines for each text: "id English ## place" and "= {name}". Lines with # give the page.

## Your answer file

work/0001.txt is answered in answers/0001.txt. Write the whole file in one go.
Write a line ONLY for a text that must change:

17kf the new {name} text{AFTER}the reason, in English, one short sentence

Copy the id exactly, letters too. One line for one text. The last line of the file is {END}.
A file with nothing to change holds only {END}.

Change a text for: a wrong meaning, something missing or added, a wrong settled term, bad grammar or spelling,
the wrong form of address, English left in it, a button that is far too long. Do not change a matter of taste.
A text with the place "word list" holds what a person SAYS to a voice assistant. Its signs ( | ) [ ] ; = have a meaning.
Change it only when a native speaker would not say it, and keep the signs, each {{name}} and each value after "=".

Keep exactly as in the English: {{name}} and :name tokens, codes (F-LEG-017), citations (Art. II §2), HTML tags,
{{'@'}} and {{'|'}}. {BREAK} is a line break: keep each one.

{plural}
{common}"""
    return f"""# Translate into {name}

You translate the texts of an application from English into {name}. Read this file once. Then take work files one by one.
A work file holds one line for each text: "id English ## place". Lines with # give the page. A line with ! gives the reason
why an earlier answer for the next text was refused.

## Your answer file

work/0001.txt is answered in answers/0001.txt. Write the whole file in one go:

17kf Translated text
18qa Translated text
{END}

Every id of the work file, in the same order, copied exactly, letters too. One line for one text.
Do not write the place, quotation marks around a text, or comments. The last line of the file is {END}.

## Markers

[0], [1] stand for names, numbers, codes and citations. Keep every marker, exactly so, at the place the sentence needs it.
{BREAK} is a line break: keep each one. Keep HTML tags such as <strong> and everything between < and >.
Use the characters {{ }} @ only where the English line has them.
Some texts are parts that are joined to other text. When the English starts with a sign such as . : , or ends with one, keep it.

## Places

"button", "option", "column" and "link" have little room: use the shortest usual words, about the length of the English.
On a button use the verb form that applications in {name} use. "read aloud" is spoken by a screen reader.

{plural}
## Word lists

A file with the title WORD LISTS holds what a person SAYS to a voice assistant. For those texts only:
{tc.WORD_LIST_RULES.split('all mandatory:', 1)[1].strip()}

{common}"""


# ─── The answers ──────────────────────────────────────────────────────────────
# One sign may follow the id ("17kf: text"). The blank after it is needed: many
# texts start with a full stop or a colon of their own ("17kf . Then the vote").
_LINE = re.compile(r"^\s*(\d+[a-z]{2})(?:[:.]?[ \t]+(.*?))?\s*$")


def parse(raw: bytes, ids) -> tuple[dict[str, str], dict[str, str], list[str], bool]:
    """
    An answer file as (id -> text, id -> what is wrong with its line, the ids
    that are not of this file, whether END is there). A line with no id at all
    and none before it counts as the id "?". It never raises: a line that cannot
    be read costs its own text.
    """
    texts: dict[str, str] = {}
    wrong: dict[str, str] = {}
    foreign: list[str] = []
    last, ended = None, False
    for line in raw.decode("utf-8-sig", errors="replace").splitlines():
        bare = line.strip()
        if not bare or bare.startswith(("```", "# ")):
            continue
        if bare == END:
            ended = True
            break
        m = _LINE.match(line)
        if not m:
            if last:
                wrong[last] = "the answer runs over more than one line"
            else:
                foreign.append("?")
            continue
        last, text = m.group(1), m.group(2) or ""
        if last not in ids:
            foreign.append(last)
            last = None
        elif last in texts:
            wrong[last] = "the id is answered twice"
        else:
            texts[last] = text
    if not ended and last:
        wrong[last] = "the file ends inside this answer"
    return {k: v for k, v in texts.items() if k not in wrong}, wrong, foreign, ended


_QUOTED = re.compile(r"^\s*([\"“„«「『]).*([\"”“»」』])\s*$")


def line_reason(en: str, answer: str) -> tuple[str, str | None]:
    """The text of an answer line, and what is wrong with it as a line: signs of
    the file format that would reach a page."""
    whole = one_line(en.strip())
    if text_checks.is_plural(en, True) or text_checks.is_plural(en):
        breaks = {f.count(BREAK) for f in text_checks.split_forms(whole)}     # each form on its own
        lost = any(f.count(BREAK) not in breaks for f in text_checks.split_forms(answer))
    else:
        lost = answer.count(BREAK) != whole.count(BREAK)
    if lost:
        return answer, f"a line break {BREAK} is lost or added"
    if "##" in answer and "##" not in en:
        return answer, "the sign ## is left in the text"
    if _QUOTED.match(answer) and not re.search(r"[\"“”„«»']", en):
        return answer, "quotation marks around the text"
    return answer.replace(BREAK, "\r\n" if "\r\n" in en else "\n"), None


class Taker:
    """Reads the answer files of one run into the catalogues."""

    def __init__(self, folder: Folder, locale: str, reg: dict):
        self.folder, self.locale, self.reg = folder, locale, reg
        self.run = folder.run()
        self.script = reg[locale].get("script") or "Latn"
        self.glossary = tc.glossary_terms(locale)
        self.records = folder.taken()
        self.read_plans()

    def read_plans(self) -> None:
        self.plans = self.folder.plans()
        self.asked: dict[str, list[str]] = defaultdict(list)     # id -> the files that ask for it, oldest first
        for name, plan in self.plans.items():
            for tid in plan["rows"]:
                self.asked[tid].append(name)

    def state(self, tid: str) -> dict:
        """The state of one text over all files that ask for it: a closed one wins,
        else the newest."""
        rows = [self.records[n]["rows"][tid] for n in self.asked[tid] if n in self.records]
        return next((r for r in rows if r["state"] in CLOSED), rows[-1] if rows else {"state": "open"})

    def take(self, name: str) -> dict | None:
        """One answer file. None when there is none, or it was taken as it is."""
        plan = self.plans[name]
        rows, kind = plan["rows"], plan["kind"]
        if kind == "copy":
            sha, texts, wrong, foreign, ended = "copy", {t: r["en"] for t, r in rows.items()}, {}, [], True
        else:
            raw = self.folder.answer(name)
            if raw is None:
                return None
            sha = hashlib.sha1(raw).hexdigest()
            texts, wrong, foreign, ended = parse(raw, rows)
        before = self.records.get(name) or {}
        if before.get("sha") == sha:
            return None
        if kind == "second":
            states = self._second(rows, texts, wrong, foreign, ended)
        else:
            states = self._first(name, rows, texts, wrong, kind)
        record = {"sha": sha, "ended": ended, "foreign": len(foreign), "rows": states}
        tc.commit_json(self.folder.path("taken", name), record)     # last: the work above is committed
        self.records[name] = record
        return record

    def _first(self, name: str, rows: dict, texts: dict, wrong: dict, kind: str) -> dict:
        earlier = {}
        for tid in rows:
            state = self.state(tid)
            if state["state"] in CLOSED:
                earlier[tid] = state
        mine = (self.records.get(name) or {}).get("rows", {})
        states: dict[str, dict] = {}
        by_ns = defaultdict(list)
        for tid, row in rows.items():
            if tid in earlier and (mine.get(tid, {}).get("state") != "accepted" or tid not in texts):
                states[tid] = earlier[tid]           # closed by another file, or this answer is gone
            elif tid in texts:
                by_ns[row["ns"]].append(tid)
            else:
                states[tid] = {"state": "refused", "reason": wrong.get(tid, "no answer for this id")}
        for ns, tids in by_ns.items():
            english = tc.english_catalog(ns)
            path, meta_path = tc.locale_catalog(ns, self.locale, tc.LOCALES_DIR), tc.META_DIR / self.locale / f"{ns}.json"
            for p in (path, meta_path):
                tc.refuse_broken(p)
            target, meta = tc.read_catalog(ns, path), tc.load(meta_path)
            written: dict[str, tuple[str, str]] = {}
            for tid in tids:
                row = rows[tid]
                key, en, words = row["key"], row["en"], tc.is_word_list(row["key"])
                if english.get(key) != en:
                    states[tid] = {"state": "stale", "reason": "the English changed after the export"}
                    continue
                if meta.get(key, {}).get("status") in tc.PROTECTED_STATUS:
                    states[tid] = {"state": "kept", "reason": "a person reviewed it after the export"}
                    continue
                if kind == "copy":
                    out, reason = en, None
                else:
                    out, reason = self._text(en, texts[tid], words)
                current = target.get(key)
                now = digest(current) if isinstance(current, str) else None
                if now not in (row.get("held"), earlier.get(tid, {}).get("got"), digest(out)):
                    states[tid] = {"state": "kept", "reason": "it was changed after the export"}
                    continue
                reason = reason or tc.qa(en, out, self.script, key, **tc.where(ns, self.locale, self.reg, key))
                if reason:
                    # A text this run accepted before stays as it is.
                    states[tid] = earlier.get(tid) or {"state": "refused", "reason": reason}
                    continue
                target[key] = out
                meta.setdefault(key, {}).update({"status": "machine", "provider": f"plan:{self.run.get('model')}"})
                meta[key].pop("reason", None)
                written[key] = (en, out)
                notes = [] if kind == "copy" else text_checks.notes(
                    en, out, glossary=self.glossary, place=tc.place_of(ns, key), word_list=words)
                states[tid] = {"state": "accepted", "got": digest(out)} | ({"notes": notes, "text": out} if notes else {})
            if written:
                tc.write_catalog(ns, path, target, english)
                tc.dump(meta_path, meta)
                tc.mark_source(ns, self.locale, written)
        return {tid: states[tid] for tid in rows}

    def _text(self, en: str, answer: str, words: bool) -> tuple[str, str | None]:
        if AFTER not in en:
            answer = answer.split(AFTER, 1)[0]       # a translator copied the place
        line, reason = line_reason(en, answer)
        return (line, reason) if reason else (tc.restore(en, line, tc.mask(en, words)[1], words), None)

    def _second(self, rows: dict, texts: dict, wrong: dict, foreign: list[str], ended: bool) -> dict:
        """A second reading: the lines are the changes; every other text was read
        and stays. That holds only for a file that is whole, and only when each
        line of it is a change of this file: a line that cannot be placed is a
        change that would be lost, or the answer of another file."""
        numbers = {re.match(r"\d+", tid).group(): tid for tid in rows}
        slipped = {numbers.get(re.match(r"\d*", t).group()) for t in foreign}
        why = ("the answer file has no END" if not ended else
               "the answer file holds a line that is not of this file" if None in slipped else None)
        if why:
            return {tid: {"state": "refused", "reason": why} for tid in rows}
        wrong = {**wrong, **{tid: "the letters of the id were changed" for tid in slipped}}
        states: dict[str, dict] = {}
        by_ns = defaultdict(list)
        for tid, row in rows.items():
            by_ns[row["ns"]].append(tid)
        for ns, tids in by_ns.items():
            english = tc.english_catalog(ns)
            target = tc.read_catalog(ns, tc.locale_catalog(ns, self.locale, tc.LOCALES_DIR))
            doc_path, read_path = second_pass.review_path(self.locale, ns), second_pass.read_path(self.locale, ns)
            doc, seen = strict(doc_path), strict(read_path)
            doc.update({"locale": self.locale, "namespace": ns, "provider": "plan", "model": self.run.get("model")})
            for tid in tids:
                row = rows[tid]
                key, en, cur = row["key"], row["en"], row["cur"]
                if tid in wrong:
                    states[tid] = {"state": "refused", "reason": wrong[tid]}
                    continue
                if (english.get(key), target.get(key)) != (en, cur):
                    states[tid] = {"state": "stale", "reason": "the text changed after the export"}
                    continue
                verdict = None
                if tid in texts:
                    # "text ## reason", or with the place copied "text ## place ## reason".
                    new, _, why = texts[tid].partition(AFTER) if AFTER not in en else texts[tid].rpartition(AFTER)
                    new, reason = line_reason(en, new)
                    if reason or not new.strip():
                        states[tid] = {"state": "refused", "reason": reason or "the change holds no text"}
                        continue
                    verdict = {"new": new, "reason": why.rpartition(AFTER)[2].strip() or "no reason given"}
                what = second_pass.record(doc, seen, ns, self.locale, self.reg, key, en, cur, verdict)
                states[tid] = {"state": "accepted", "what": what}
            tc.commit_json(doc_path, doc)
            tc.commit_json(read_path, seen)
        return {tid: states[tid] for tid in rows}

    # ── what is left ──
    def open_ids(self) -> dict[str, str]:
        """id -> the newest file that asks for it, for each text that is not closed."""
        return {tid: names[-1] for tid, names in self.asked.items() if self.state(tid)["state"] not in CLOSED}

    def open_in(self, name: str) -> bool:
        return any(self.state(tid)["state"] not in CLOSED for tid in self.plans[name]["rows"])

    def retry(self, tries: int) -> tuple[list[str], dict[str, str]]:
        """Write the refused texts of the taken files as new work. Gives the new
        files and the texts refused for good (id -> reason)."""
        items, reasons, given_up = [], {}, {}
        for tid, name in self.open_ids().items():
            if name not in self.records:
                continue                               # its file has no answer yet
            reason = self.records[name]["rows"][tid]["reason"]
            if len(self.asked[tid]) >= tries:
                given_up[tid] = reason
                continue
            plan = self.plans[name]
            items.append((tid, "text" if plan["kind"] == "copy" else plan["kind"], plan["rows"][tid]))
            reasons[tid] = reason
        first = max(int(n[:4]) for n in self.plans) + 1
        names = write_files(self.folder, items, first, self.run["chunk"], self.run["chars"], "-retry", reasons)
        self.read_plans()
        return names, given_up

    def mark_review(self, given_up: dict[str, str]) -> None:
        """Texts refused for good read as "review" on the translation board, as
        after a run of translate_catalog.py."""
        if self.run.get("pass") == "second":
            return
        rows = {tid: row for plan in self.plans.values() for tid, row in plan["rows"].items()}
        by_ns = defaultdict(list)
        for tid in given_up:
            by_ns[rows[tid]["ns"]].append(tid)
        for ns, tids in by_ns.items():
            path = tc.META_DIR / self.locale / f"{ns}.json"
            tc.refuse_broken(path)
            meta, before = tc.load(path), json.dumps(tc.load(path))
            for tid in tids:
                row = meta.setdefault(rows[tid]["key"], {})
                if row.get("status") not in tc.PROTECTED_STATUS:
                    row.update({"status": "review", "reason": given_up[tid], "provider": f"plan:{self.run.get('model')}"})
            if json.dumps(meta) != before:
                tc.dump(path, meta)

    def reports(self, given_up: dict[str, str]) -> dict[str, int]:
        """The lists for a person, written whole on each take."""
        rows = {tid: row for plan in self.plans.values() for tid, row in plan["rows"].items()}
        lists: dict[str, list[str]] = {"english": [], "glossary": [], "button": [], "refused": []}
        for tid, row in rows.items():
            state, at = self.state(tid), f"{row['ns']} {row['key'][:90]}"
            for kind, detail in state.get("notes", []):
                lists[kind].append(f"{at}\n  en: {one_line(row['en'])}\n  {self.locale}: "
                                   f"{one_line(state['text'])}\n  {detail}")
            if tid in given_up:
                lists["refused"].append(f"{at}\n  en: {one_line(row['en'])}\n  {given_up[tid]}")
        for kind, found in lists.items():
            tc.commit_text(self.folder.path("reports", kind), "".join(f"{x}\n" for x in found))
        return {kind: len(found) for kind, found in lists.items()}


def take(args, reg: dict) -> int:
    folder = Folder(args.out)
    taker = Taker(folder, args.locale, reg)
    second = taker.run["pass"] == "second"
    started, files = time.time(), 0
    waiting = [n for n in taker.plans if taker.plans[n]["kind"] != "copy" and folder.answer(n) is None]
    print(f"\nplan-run take  [{args.locale}]   pass: {taker.run['pass']}   work files: {len(taker.plans)}")
    broken = 0
    for name in taker.plans:
        try:
            record = taker.take(name)
        except ValueError as exc:                 # a catalogue that does not read: said, and not overwritten
            print(f"  {name}: {exc}")
            broken += 1
            continue
        if record is None:
            continue
        files += 1
        n = Counter(r["state"] for r in record["rows"].values())
        extra = "".join((f"   {record['foreign']} lines with an id that is not of this file" if record["foreign"] else "",
                         "" if record["ended"] else "   no END: the file is not whole"))
        print(f"  {name}: {n['accepted']} accepted, {n['refused']} refused, {n['kept'] + n['stale']} left alone{extra}",
              flush=True)
    names, given_up = taker.retry(args.tries)
    taker.mark_review(given_up)
    notes = taker.reports(given_up)
    print(f"\n  {files} files read in {time.time() - started:.1f}s; {len([n for n in waiting if taker.open_in(n)])} "
          "work files have no answer yet")
    if names:
        print(f"  retry files: {', '.join(names)}")
    print_notes(folder, notes)
    summary(taker)
    if second:
        print(f"  proposals: storage/app/i18n-review/{args.locale}/. Nothing was written to a catalogue. "
              f"second_pass.py --locale {args.locale} --apply writes the accepted ones.")
    return 3 if broken else 0


def print_notes(folder: Folder, notes: dict[str, int]) -> None:
    label = {"english": "text that looks English", "glossary": "settled term not found",
             "button": "button that grew (look at it on a phone)", "refused": "refused for good"}
    for kind, n in notes.items():
        if n:
            print(f"  {n:,} x {label[kind]}: {folder.path('reports', kind).as_posix()}")


def summary(taker: Taker) -> dict[str, int]:
    """The numbers of the run, from the records, and checked against the catalogues."""
    rows = {tid: row for plan in taker.plans.values() for tid, row in plan["rows"].items()}
    states = {tid: taker.state(tid) for tid in rows}
    n = Counter(s["state"] for s in states.values())
    print(f"  texts {len(rows):,}   done {n['accepted']:,}   open {n['open']:,}   refused {n['refused']:,}   "
          f"left alone {n['kept'] + n['stale']:,}")
    if taker.run["pass"] == "second":
        made = Counter(s.get("what") for s in states.values())
        print(f"  read {n['accepted']:,}, proposed changes {made['proposed']:,}")
        return dict(n)
    by_ns = defaultdict(list)
    for tid, s in states.items():
        if s["state"] == "accepted":
            by_ns[rows[tid]["ns"]].append((rows[tid]["key"], s["got"]))
    here = 0
    for ns, pairs in by_ns.items():
        target = tc.read_catalog(ns, tc.locale_catalog(ns, taker.locale, tc.LOCALES_DIR))
        here += sum(digest(str(target.get(key, ""))) == got for key, got in pairs)
    print(f"  of the {n['accepted']:,} done, {here:,} are in the catalogues as this run wrote them")
    return dict(n)


def status(args, reg: dict) -> int:
    taker = Taker(Folder(args.out), args.locale, reg)
    print(f"\nplan-run status  [{args.locale}]   pass: {taker.run['pass']}   model: {taker.run['model']}")
    summary(taker)
    fresh, open_files = [], []
    for name, plan in taker.plans.items():
        raw = taker.folder.answer(name)
        if plan["kind"] == "copy":
            if name not in taker.records:
                fresh.append(name)
        elif raw is None:
            if taker.open_in(name):
                open_files.append(name)
        elif (taker.records.get(name) or {}).get("sha") != hashlib.sha1(raw).hexdigest():
            fresh.append(name)
    print(f"  work files {len(taker.plans)}   taken {len(taker.records)}   answered, not taken {len(fresh)}   "
          f"without an answer {len(open_files)}")
    if open_files:
        print("  open: " + " ".join(open_files))
    why = Counter(taker.state(t).get("reason") for t in taker.open_ids())
    for reason, n in why.most_common():
        if reason:
            print(f"  refused {n:>5} x {reason}")
    if taker.run["pass"] == "first":
        left = changed = 0
        for ns in tc.run_namespaces():
            row = tc.survey(ns, args.locale)
            left += len(row["pending"])
            changed += len(row["changed"])
        print(f"  the language as a whole: {left:,} texts have no current translation "
              f"({changed:,} of them because the English changed)")
    return 0


# ─── Self-test ────────────────────────────────────────────────────────────────
def self_test() -> int:
    cases: list[tuple[str, bool, str]] = []

    def check(label: str, ok, detail="") -> None:
        cases.append((label, bool(ok), str(detail)))

    for path in sorted(USAGE.glob("*.json")):
        known = usage(path.stem)
        check(f"usage of {path.stem} is whole", known.get("address") and known.get("app_words") and known.get("voice"))
    ids = {"1aa", "2bb", "3cc"}
    good = "1aa Uno\n2bb Dos\n3cc Tres\nEND\n".encode()
    check("a whole file reads", parse(good, ids) == ({"1aa": "Uno", "2bb": "Dos", "3cc": "Tres"}, {}, [], True))
    check("a byte-order mark, CRLF and a code fence are read over",
          parse(b"\xef\xbb\xbf```\r\n1aa Uno\r\n```\r\nEND\r\n", ids)[0] == {"1aa": "Uno"})
    texts, wrong, foreign, ended = parse(b"1aa Uno\n2bb Do", ids)
    check("a cut file loses its last line only", texts == {"1aa": "Uno"} and "2bb" in wrong and not ended)
    texts, wrong, _, _ = parse(b"1aa Uno\n1aa Dos\n2bb Dos\nEND", ids)
    check("a doubled id is refused, its neighbour stays", texts == {"2bb": "Dos"} and "1aa" in wrong)
    texts, wrong, _, _ = parse("1aa Uno\ny algo más\n2bb Dos\nEND".encode(), ids)
    check("a text over two lines is refused", texts == {"2bb": "Dos"} and "1aa" in wrong)
    texts, _, foreign, _ = parse(b"1ab Uno\n9zz Nueve\n2bb Dos\nEND", ids)
    check("a changed id and an extra id are not read", texts == {"2bb": "Dos"} and foreign == ["1ab", "9zz"])
    check("a text keeps the stop or the colon it starts with",
          parse(b"1aa . Uno\n2bb: Dos\n3cc : {n}\nEND", ids)[0] == {"1aa": ". Uno", "2bb": "Dos", "3cc": ": {n}"})
    check("a line with no id is counted", parse(b"**1aa** Uno\nEND", ids)[2] == ["?"])
    check("a copied sign of the file format is refused",
          line_reason("Close", "Cerrar ##button")[1] and line_reason("Close", '"Cerrar"')[1]
          and not line_reason('Say "yes"', 'Diga "sí"')[1])
    check("line breaks count per plural form",
          line_reason("{n} a\n\nGo? | {n} b\n\nGo?", "[0] a⏎⏎? | [0] b⏎⏎? | [0] c⏎⏎?")[1] is None
          and line_reason("{n} a\n\nGo? | {n} b\n\nGo?", "[0] a⏎⏎? | [0] b? | [0] c⏎⏎?")[1])
    check("bytes that are not UTF-8 do not stop the file", parse(b"1aa \xff\xfe\n2bb Dos\nEND", ids)[0]["2bb"] == "Dos")
    check("an empty file is a file without END", parse(b"", ids) == ({}, {}, [], False))
    held = {"pending": [("c", "Quorum")], "second": [
        ("a", "The quorum holds", "Hay quórum"), ("b", "No quorum", "Sin mayoría"), ("c", "Quorum", "Mitad"), ("d", "Save", "Guardar")]}
    check("a corrected word opens only the held texts that lack it",
          with_old_word(held, {"Quorum": "Quórum"}) == [("b", "No quorum")] and with_old_word(held, {}) == [])
    made = {"pending": [("c", "Quorum")],
            "english": {"a": "The quorum holds", "b": "No quorum", "c": "Quorum", "d": "Save", "e": "Home", "f": "Vote"},
            "target": {"a": "Hay quórum", "b": "Sin mayoría", "c": "Mitad", "d": "Guardar", "e": "Home", "f": "Votar"},
            "meta": {"a": {"provider": "ollama"}, "b": {"provider": "plan"}, "c": {"provider": "ollama"},
                     "d": {"provider": "nllb"}, "e": {"provider": "ollama"}, "f": {"provider": "ollama", "status": "reviewed"}}}
    check("a maker opens the held texts that this maker wrote, also one equal to the English, never a reviewed one",
          by_old_maker(made, {"ollama"}) == [("a", "The quorum holds"), ("e", "Home")]
          and by_old_maker(made, {"ollama", "nllb"}) == [("a", "The quorum holds"), ("d", "Save"), ("e", "Home")]
          and by_old_maker(made, set()) == [] and by_old_maker(held, {"ollama"}) == [])
    bare = dict(made, meta={"a": {"provider": "plan"}, "b": {}, "f": {"status": "locked"}})
    check("the maker none opens the held texts that have no record of a maker",
          by_old_maker(bare, {"none"}) == [("b", "No quorum"), ("d", "Save"), ("e", "Home")])
    reg = tc.registry()
    es, ar, ja = (instructions(c, reg, False) for c in ("es", "ar", "ja"))
    check("the instructions name the plural forms of the language",
          "Write 2 forms" in es and "Write 6 forms, in this order: zero, one, two" in ar and "one form, with no bar" in ja)
    check("the instructions carry the settled terms", "Jurisdiction = Jurisdicción" in es)
    check("the instructions carry the word list rules", "semicolon" in es and "(a|b)" in es)
    check("only a right-to-left language gets that rule", "right to left" in ar and "right to left" not in es)
    table = model_table.load()
    check("a script that needs more tokens gets smaller files",
          char_budget("Arab", False, table) < char_budget("Latn", False, table))
    failed = [c for c in cases if not c[1]]
    for label, ok, detail in cases:
        print(f"  {'ok  ' if ok else 'FAIL'}  {label}" + (f"   [{detail}]" if not ok and detail else ""))
    print(f"\n  {len(cases) - len(failed)}/{len(cases)} passed")
    return 1 if failed else 0


def main() -> int:
    if "--self-test" in sys.argv:
        return self_test()
    ap = argparse.ArgumentParser(description="A translation run by files: work files out, answer files in.")
    sub = ap.add_subparsers(dest="cmd", required=True)
    for cmd in ("export", "take", "status"):
        p = sub.add_parser(cmd)
        p.add_argument("--locale", required=True)
        p.add_argument("--out", required=True, type=Path)
        if cmd == "export":
            p.add_argument("--pass", dest="which", choices=["first", "second"], default="first")
            p.add_argument("--force", action="store_true")
            p.add_argument("--corrected", type=Path)
            p.add_argument("--made-by", dest="made_by")
            p.add_argument("--namespace")
            p.add_argument("--chunk", type=int, default=200)
            p.add_argument("--chars", type=int)
            p.add_argument("--limit", type=int)
            p.add_argument("--model")
        if cmd == "take":
            p.add_argument("--tries", type=int, default=3)
    args = ap.parse_args()
    reg = tc.registry()
    if args.locale not in reg or args.locale == "en":
        print(f"[{args.locale}] is not a target language of the registry (config/locales.php)")
        return 2
    if args.cmd != "export":
        run = Folder(args.out).run()
        if run.get("locale") != args.locale:
            print(f"{args.out} holds " + (f"a run of [{run['locale']}]" if run else "no run") + ". Nothing was done.")
            return 2
    if args.cmd == "status":
        return status(args, reg)
    lock = tc.RunLock(args.locale)
    if not lock.acquire():
        print(f"another worker has [{args.locale}]. Nothing was done. Run this again when it ends.")
        return 2
    return export(args, reg) if args.cmd == "export" else take(args, reg)


if __name__ == "__main__":
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
