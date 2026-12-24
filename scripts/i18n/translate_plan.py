#!/usr/bin/env python3
"""
CGA - scripts/i18n/translate_plan.py
The dry-run report of the mass run. Per language: entries to translate,
entries for the second pass, the chosen model, estimated tokens and cost.

IT SPENDS NOTHING. It reads the catalogue files and the model table. It loads
no provider, imports no model SDK, opens no network connection and reads no
credential. tests/js/i18nRunTooling.test.mjs pins that.

WHAT THE NUMBERS ARE
  entries     counted by the worker's own rules (survey in
              translate_catalog.py and unread in second_pass.py), over every
              catalogue of the run, the root dictionary included
  model       the model table's choice for the language (the operator's rule),
              or --model
  tokens      an ESTIMATE from the character counts and the factors in the
              estimate block of model_table.json. Those factors are
              assumptions. After a bounded real run, the measured token use of
              a language (storage/app/i18n-run/usage/<locale>.json) replaces
              them for that language, and the row says measured.
  cost        tokens times the prices in the model table, at the standard
              price and at the Batch API price. The run tooling today sends
              standard requests; the batch column shows what a batch mode
              would cost.

Usage:
  python3 scripts/i18n/translate_plan.py
  python3 scripts/i18n/translate_plan.py --locales es,ar,sw
  python3 scripts/i18n/translate_plan.py --json > plan.json

Options:
  --locales LIST   comma-separated codes, or `all` (default) for every target
  --model ID       price every language on one model instead of the table
  --force          count a first pass that re-translates what is held
  --chunk N        strings per request the estimate assumes (default 40)
  --json           machine-readable output
"""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import model_table  # noqa: E402
import second_pass  # noqa: E402
import translate_catalog as tc  # noqa: E402

USAGE_DIR = tc.RUN_DIR / "usage"


def language_row(locale: str, reg: dict, table: dict, args, namespaces: list[str]) -> dict:
    script = reg[locale].get("script") or "Latn"
    model = args.model or model_table.chosen_for(locale, table)
    first_n = first_chars = second_n = second_chars = second_cur = 0
    for ns in namespaces:
        row = tc.survey(ns, locale, args.force)
        first_n += len(row["pending"])
        first_chars += sum(len(t) for _, t in row["pending"])
        for _, en, cur in second_pass.unread(locale, ns, row["second"]):
            second_n += 1
            second_chars += len(en)
            second_cur += len(cur)
    measured = tc.load(USAGE_DIR / f"{locale}.json")
    if measured.get("model") != model:
        measured = None
    size = {"chunk_chars": tc.chunk_char_budget(), "chunk_strings": args.chunk}
    first = model_table.estimate_tokens(table, chars=first_chars, entries=first_n, script=script,
                                        measured=measured, **size)
    second = model_table.estimate_tokens(table, chars=second_chars, entries=second_n, script=script,
                                         second_pass=True, current_chars=second_cur, **size)
    info = (table.get("languages") or {}).get(locale, {})
    return {
        "locale": locale, "name": reg[locale].get("name") or locale, "script": script,
        "model": model,
        "model_basis": "--model" if args.model else model_table.choose(info.get("scores") or {}, table)[1],
        "first_pass": {"entries": first_n, "chars": first_chars, **first,
                       "cost_usd": model_table.cost_usd(table, model, first["input_tokens"], first["output_tokens"])},
        "second_pass": {"entries": second_n, "chars": second_chars, **second,
                        "cost_usd": model_table.cost_usd(table, model, second["input_tokens"],
                                                         second["output_tokens"])},
    }


def totals(rows: list[dict]) -> dict:
    out = {}
    for which in ("first_pass", "second_pass"):
        out[which] = {
            "entries": sum(r[which]["entries"] for r in rows),
            "requests": sum(r[which]["requests"] for r in rows),
            "input_tokens": sum(r[which]["input_tokens"] for r in rows),
            "output_tokens": sum(r[which]["output_tokens"] for r in rows),
            "cost_usd": {k: round(sum(r[which]["cost_usd"][k] for r in rows), 2) for k in ("standard", "batch")},
        }
    by_model: dict[str, dict] = {}
    for r in rows:
        m = by_model.setdefault(r["model"], {"languages": 0, "first_pass_usd": 0.0, "second_pass_usd": 0.0})
        m["languages"] += 1
        m["first_pass_usd"] = round(m["first_pass_usd"] + r["first_pass"]["cost_usd"]["standard"], 2)
        m["second_pass_usd"] = round(m["second_pass_usd"] + r["second_pass"]["cost_usd"]["standard"], 2)
    out["by_model"] = by_model
    return out


def main() -> int:
    ap = argparse.ArgumentParser(description="Dry-run report of the mass translation run. Spends nothing.")
    ap.add_argument("--locales", default="all")
    ap.add_argument("--model")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--chunk", type=int, default=40)
    ap.add_argument("--json", action="store_true")
    args = ap.parse_args()

    try:
        table = model_table.load()
    except model_table.TableError as exc:
        print(exc)
        return 2
    if args.model and args.model not in model_table.model_ids(table):
        print(f"model {args.model!r} is not in the model table: {', '.join(model_table.model_ids(table))}")
        return 2
    reg = tc.registry()
    locales = model_table.target_locales(tc.ROOT) if args.locales == "all" else [
        c.strip() for c in args.locales.split(",") if c.strip()]
    unknown = [loc for loc in locales if loc not in reg]
    if unknown or not locales:
        print(f"not in the locale registry: {', '.join(unknown)}" if unknown else "no locales")
        return 2

    namespaces = tc.run_namespaces()
    rows = []
    for i, loc in enumerate(locales, start=1):
        rows.append(language_row(loc, reg, table, args, namespaces))
        if not args.json:
            print(f"\r  reading catalogues: {i}/{len(locales)} languages", end="", file=sys.stderr, flush=True)
    if not args.json:
        print(file=sys.stderr)
    report = {
        "spends": "nothing",
        "catalogues": len(namespaces),
        "english_entries": sum(len(tc.english_catalog(ns)) for ns in namespaces),
        "rule": table["rule"]["operator_words"],
        "estimate_status": table["estimate"]["status"],
        "languages": rows,
        "totals": totals(rows),
    }
    if args.json:
        print(json.dumps(report, ensure_ascii=False, indent=2))
        return 0

    print(f"\nDRY RUN — spends nothing. {report['catalogues']} catalogues, "
          f"{report['english_entries']:,} English entries, {len(rows)} languages.")
    print(f"rule: {report['rule']}")
    print("tokens and cost are estimates (see --help).\n")
    head = (f"{'code':<8} {'model':<18} {'why':<10} | {'to translate':>12} {'tok in':>11} {'tok out':>11} "
            f"{'USD':>9} {'batch':>9} | {'2nd pass':>9} {'USD':>9} {'batch':>9}  basis")
    print(head)
    print("-" * len(head))
    for r in rows:
        f, s = r["first_pass"], r["second_pass"]
        print(f"{r['locale']:<8} {r['model'].replace('claude-', ''):<18} {r['model_basis']:<10} | "
              f"{f['entries']:>12,} {f['input_tokens']:>11,} {f['output_tokens']:>11,} "
              f"{f['cost_usd']['standard']:>9,.2f} {f['cost_usd']['batch']:>9,.2f} | "
              f"{s['entries']:>9,} {s['cost_usd']['standard']:>9,.2f} {s['cost_usd']['batch']:>9,.2f}  {f['basis']}")
    t = report["totals"]
    print("-" * len(head))
    for which, label in (("first_pass", "first pass"), ("second_pass", "second pass")):
        x = t[which]
        print(f"{label:<12} {x['entries']:>10,} entries  {x['requests']:>8,} requests  "
              f"{x['input_tokens']:>13,} tokens in  {x['output_tokens']:>13,} tokens out  "
              f"USD {x['cost_usd']['standard']:>10,.2f} standard  {x['cost_usd']['batch']:>10,.2f} batch")
    print("\nby model (standard price):")
    for mid, m in t["by_model"].items():
        print(f"  {mid:<20} {m['languages']:>3} languages   first pass USD {m['first_pass_usd']:>10,.2f}   "
              f"second pass USD {m['second_pass_usd']:>10,.2f}")
    print("\nThe second pass is counted on what each language holds today. "
          "After a first pass it reads every entry, so its cost rises with the first pass.")
    return 0


if __name__ == "__main__":
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
