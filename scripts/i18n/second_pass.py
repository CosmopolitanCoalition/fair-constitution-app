#!/usr/bin/env python3
"""
CGA - scripts/i18n/second_pass.py
The second pass. Reads a translated dictionary again against the English and
returns ONLY the entries it would change, each with a reason, for review
before any write.

WHAT IT READS
  Every string a language already holds, in every catalogue of the run, that
  a person has not reviewed or locked and that differs from the English
  (translate_catalog.second_pass_entries, the one owner of that rule).

WHAT IT WRITES
  Nothing in a catalogue. Proposals go to
    storage/app/i18n-review/<locale>/<namespace>.json
  one entry per key: english, current, proposed, reason, qa, accept.
    qa      null when the proposal passes the gate the first pass uses
            (tokens, plural forms, tags, grammar, length); else the reason it fails
    accept  null until a reviewer sets true or false. A proposal that fails
            the gate is written with accept false.
  The file of what was read is <namespace>.read.json: key -> a hash of the
  English and the current translation.

RESUMABLE. A chunk is committed (proposals and read marks) before the next
one starts. A second run skips every pair whose hash is in the read file, so
a kill costs one chunk. A string whose English or translation changed since
is read again.
  A reply that cannot be used splits the chunk. A pair that still gets no
  usable reply alone goes to the "no_answer" list of the proposals file.

APPLY IS A SEPARATE, EXPLICIT STEP
  --apply writes the proposals a reviewer accepted (accept: true), or with
  --accept-all every proposal that passes the gate. It checks again that the
  catalogue still holds the value the proposal was made against, that the
  string is not reviewed or locked, and that the proposal passes the gate.
  It calls no model and spends nothing.

Usage:
  python3 scripts/i18n/second_pass.py --locale es --provider claude --yes-spend
  python3 scripts/i18n/second_pass.py --locale es --namespace auth --limit 80 --provider claude --yes-spend
  python3 scripts/i18n/second_pass.py --locale es --dry-run
  python3 scripts/i18n/second_pass.py --locale es --apply
  python3 scripts/i18n/second_pass.py --locale es --apply --accept-all --dry-run

Options:
  --locale CODE     target locale (required)
  --namespace NS    restrict to one catalogue (default: all)
  --provider NAME   stub | claude (default: stub)
  --model ID        claude: the model (default: the model table's choice)
  --effort LEVEL    claude: low | medium | high | xhigh | max
  --limit N         stop after N strings read (bounded runs)
  --chunk N         most strings per request (default: 40)
  --dry-run         count what would be read, or applied; write nothing
  --yes-spend       required for --provider claude
  --apply           write accepted proposals into the catalogues
  --accept-all      with --apply: every proposal that passes the gate
"""

from __future__ import annotations

import argparse
import hashlib
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import translate_catalog as tc  # noqa: E402

REVIEW_DIR = tc.ROOT / "storage" / "app" / "i18n-review"


def pair_hash(english: str, current: str) -> str:
    return hashlib.sha1(f"{english}\0{current}".encode("utf-8")).hexdigest()


def review_path(locale: str, ns: str) -> Path:
    return REVIEW_DIR / locale / f"{ns}.json"


def read_path(locale: str, ns: str) -> Path:
    return REVIEW_DIR / locale / f"{ns}.read.json"


def unread(locale: str, ns: str, pairs: list | None = None) -> list[tuple[str, str, str]]:
    """The pairs of one catalogue this pass has not read yet. The run's counts
    and the dry-run report call this too, so a read pair is counted once.
    `pairs` saves a second read when the caller holds the survey."""
    pairs = tc.second_pass_entries(ns, locale) if pairs is None else pairs
    path = read_path(locale, ns)
    if not pairs or not path.exists():
        return pairs
    tc.refuse_broken(path)
    seen = tc.load(path)
    return [(k, en, cur) for k, en, cur in pairs if seen.get(k) != pair_hash(en, cur)]


def record(doc: dict, seen: dict, ns: str, locale: str, reg: dict,
           key: str, en: str, cur: str, verdict: dict | None) -> str:
    """
    Put one verdict into the proposals of a catalogue: None keeps the string,
    {"new", "reason"} proposes, {"unread"} names a pair without a usable reply.
    Gives "kept", "proposed" or "no_answer". The caller commits doc and seen.
    plan_run.py records through this too.
    """
    entries = doc.setdefault("entries", {})
    seen[key] = pair_hash(en, cur)
    doc.get("no_answer", {}).pop(key, None)
    if verdict and "unread" in verdict:
        # Sent alone and still no usable reply. Kept in its own list for a
        # person, so it is neither lost nor paid for again on every later run.
        doc.setdefault("no_answer", {})[key] = verdict["unread"]
        return "no_answer"
    if verdict is None or verdict["new"].strip() == cur.strip():
        entries.pop(key, None)       # an older proposal no longer stands
        return "kept"
    new = tc.restore(en, verdict["new"], [])
    reason = tc.qa(en, new, reg.get(locale, {}).get("script") or "Latn", key, **tc.where(ns, locale, reg, key))
    entries[key] = {"english": en, "current": cur, "proposed": new,
                    "reason": verdict["reason"], "qa": reason,
                    "accept": False if reason else None}
    return "proposed"


def apply(args, script: str, reg: dict) -> int:
    """Write accepted proposals. No model, no spend."""
    wrote = stale = refused = waiting = 0
    for ns in tc.run_namespaces(args.namespace):
        path = review_path(args.locale, ns)
        tc.refuse_broken(path)
        doc = tc.load(path)
        entries = doc.get("entries") or {}
        if not entries:
            continue
        english = tc.english_catalog(ns)
        tgt_path = tc.locale_catalog(ns, args.locale, tc.LOCALES_DIR)
        target = tc.read_catalog(ns, tgt_path)
        meta_path = tc.META_DIR / args.locale / f"{ns}.json"
        meta = tc.load(meta_path)
        changed = False
        written: dict[str, tuple[str, str]] = {}
        for key in list(entries):
            row = entries[key]
            wanted = row.get("accept") is True or (args.accept_all and row.get("accept") is None)
            if not wanted:
                waiting += row.get("accept") is None
                continue
            if target.get(key) != row.get("current") or english.get(key) != row.get("english"):
                stale += 1
                row["stale"] = True      # the string changed since the proposal
                continue
            if meta.get(key, {}).get("status") in tc.PROTECTED_STATUS:
                refused += 1
                continue
            reason = tc.qa(row["english"], row.get("proposed"), script, key, **tc.where(ns, args.locale, reg, key))
            if reason:
                refused += 1
                row["qa"] = reason
                continue
            wrote += 1
            if args.dry_run:
                continue
            target[key] = tc.restore(row["english"], row["proposed"], [])
            written[key] = (row["english"], target[key])
            meta.setdefault(key, {}).update({
                "status": "machine", "provider": f"second-pass:{doc.get('model') or doc.get('provider')}",
                "second_pass_reason": row.get("reason")})
            del entries[key]
            changed = True
        if changed:
            tc.write_catalog(ns, tgt_path, target, english)
            tc.dump(meta_path, meta)
            tc.mark_source(ns, args.locale, written)
            doc["entries"] = entries
            tc.commit_json(path, doc)
    print(f"\n  {'would apply' if args.dry_run else 'applied'} {wrote}   "
          f"stale (string changed since) {stale}   refused {refused}   waiting for a reviewer {waiting}")
    if args.dry_run:
        print("  dry run — nothing written")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description="Second pass: propose changes to held translations.")
    ap.add_argument("--locale", required=True)
    ap.add_argument("--namespace")
    ap.add_argument("--provider", default="stub", choices=["stub", "claude"])
    ap.add_argument("--model")
    ap.add_argument("--effort", choices=["low", "medium", "high", "xhigh", "max"])
    ap.add_argument("--limit", type=int)
    ap.add_argument("--chunk", type=int, default=40)
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--yes-spend", action="store_true")
    ap.add_argument("--apply", action="store_true")
    ap.add_argument("--accept-all", action="store_true")
    args = ap.parse_args()

    reg = tc.registry()
    if args.locale not in reg:
        print(f"[{args.locale}] is not in the locale registry — see config/locales.php")
        return 2
    script = reg[args.locale].get("script") or "Latn"
    lock = tc.RunLock(args.locale)
    if args.apply:
        if not args.dry_run and not lock.acquire():
            print(f"a worker has [{args.locale}] — nothing applied. Apply after it ends, or --halt the run.")
            return 2
        return apply(args, script, reg)
    if args.provider == "claude" and not args.dry_run and not args.yes_spend:
        print("--provider claude spends money. Re-run with --yes-spend if that is intended.")
        return 2

    namespaces = tc.run_namespaces(args.namespace)
    work = {ns: unread(args.locale, ns) for ns in namespaces}
    work = {ns: rows for ns, rows in work.items() if rows}
    outstanding = sum(len(rows) for rows in work.values())
    print(f"\nsecond-pass  en -> {args.locale} ({reg[args.locale]['endonym']})"
          f"   provider: {args.provider}{'  [DRY RUN]' if args.dry_run else ''}"
          f"   to read: {outstanding:,} strings in {len(work)} catalogues")
    if args.dry_run:
        for ns, rows in work.items():
            print(f"  {ns}: {len(rows)} to read")
        print("\n  dry run — nothing written")
        return 0
    if not outstanding:
        print("  nothing to read — every held string was read before")
        return 0

    if not lock.acquire():
        print(f"another worker has [{args.locale}] — nothing started. "
              "translate_run.py --resume takes it over; --halt parks it.")
        return 2
    try:
        provider = tc.make_provider(args.provider, tc.glossary_terms(args.locale), model=args.model,
                                    lang=reg[args.locale], effort=args.effort)
    except Exception as exc:  # noqa: BLE001
        print(f"cannot start provider {args.provider}: {type(exc).__name__}: {exc}\n"
              "The operator places the credentials; this script never will.")
        return 2
    model = getattr(provider, "model", None)
    per_ns = {ns: {"total": len(rows), "done": 0, "review": 0, "left": len(rows)} for ns, rows in work.items()}
    beat = tc.Heartbeat(args.locale, script, f"second-pass:{args.provider}", outstanding, model)
    read = proposed = no_answer = errors = consecutive = 0
    started = time.time()
    # A pair carries the English and the translation, so it is about twice the
    # text of a first-pass entry: the chunk ends at the same character budget.
    budget = tc.chunk_char_budget()
    aborted = False

    def progress(ns):
        left = max(outstanding - read, 0)
        elapsed = max(time.time() - started, 0.001)
        return {"done": read, "review": proposed, "left": left, "namespace": ns, "namespaces": per_ns,
                "eta_secs": round(left / (read / elapsed)) if read else None, "errors": errors,
                "usage": getattr(provider, "usage", None)}

    for ns, rows in work.items():
        if args.limit is not None:
            room = args.limit - read
            if room <= 0:
                break
            rows = rows[:room]
        tc.refuse_broken(review_path(args.locale, ns))
        doc = tc.load(review_path(args.locale, ns))
        doc.update({"locale": args.locale, "namespace": ns, "provider": args.provider, "model": model})
        seen = tc.load(read_path(args.locale, ns))
        beat.beat(state="reviewing", namespace=ns)
        print(f"\n  {ns}: {len(rows)} to read")
        done_here = 0
        # Word lists (spoken_words_*) are read in chunks of their own, with their own rules.
        kinds = [[e for e in rows if tc.is_word_list(e[0]) == as_list] for as_list in (False, True)]
        for n_chunk, batch in enumerate(
                (b for kind in kinds for b in tc.chunks(kind, args.chunk, budget, text_of=lambda e: e[1] + e[2])), start=1):
            if tc.halted():
                print("    halt requested — parking at a committed boundary")
                beat.retire("halted")
                return tc.HALTED_EXIT
            t0 = time.time()
            provider.word_lists = tc.is_word_list(batch[0][0])
            try:
                verdicts = provider.review([(en, cur) for _, en, cur in batch], args.locale)
            except Exception as exc:  # noqa: BLE001
                # Not recorded as read: the next run reads this chunk again.
                errors += 1
                consecutive += 1
                print(f"    chunk {n_chunk}: provider error — {type(exc).__name__}: {exc}", flush=True)
                beat.beat(**progress(ns))
                if consecutive >= 3:
                    print("    three provider errors in a row — stopping this language.")
                    aborted = True
                    break
                continue
            consecutive = 0
            found = 0
            for (key, en, cur), verdict in zip(batch, verdicts):
                what = record(doc, seen, ns, args.locale, reg, key, en, cur, verdict)
                found += what == "proposed"
                no_answer += what == "no_answer"
            # commit the chunk before starting the next one
            tc.commit_json(review_path(args.locale, ns), doc)
            tc.commit_json(read_path(args.locale, ns), seen)
            read += len(batch)
            proposed += found
            done_here += len(batch)
            per_ns[ns].update({"done": done_here, "review": per_ns[ns]["review"] + found,
                               "left": max(per_ns[ns]["total"] - done_here, 0)})
            beat.beat(chunk_secs=round(time.time() - t0, 2), **progress(ns))
            print(f"    [{done_here:>5}/{len(rows)}] {found} proposed ({time.time() - t0:.1f}s)", flush=True)
        if aborted:
            break

    usage = getattr(provider, "usage", None)
    print(f"\n  read {read:,}   proposed changes {proposed:,}   no usable reply {no_answer:,}   provider errors {errors}   "
          f"in {time.time() - started:.1f}s")
    if usage and usage.get("requests"):
        print(f"  tokens: {usage['input_tokens']:,} in, {usage['output_tokens']:,} out, "
              f"{usage['requests']:,} requests")
    print(f"  proposals: {REVIEW_DIR.relative_to(tc.ROOT).as_posix()}/{args.locale}/ — nothing was written to a catalogue")
    beat.beat(**progress(None))
    beat.retire("failed" if errors else "done")
    return 3 if errors else 0


if __name__ == "__main__":
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
