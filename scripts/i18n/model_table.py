#!/usr/bin/env python3
"""
CGA - scripts/i18n/model_table.py
The per-language model table of the mass translation run: loader, rule, check.

THE RULE (operator, verbatim, in the data file under rule.operator_words):
  "the cheapest model that is a 99 percentile or above. And if none are
  available, then the best one."

THE DATA is scripts/i18n/model_table.json. For each target language it holds
the published score of each model where a published number exists, with the
source, and the model the rule gives. A language with no published number says
so, and the rule gives the best model. This file never invents a number: a
score is read from the data file and nowhere else.

WHICH MODELS ARE IN USE. rule.not_used of the data file names models that may
not be chosen, and rule.best_model names the one that stands in when none
reaches the threshold. Those two fields are the one place. After a change of
them, --write sets the stored choice of every row again.

ONE OWNER. choose() is the only place the rule is computed. The data file
stores the chosen model per language so a person can read it; check() refuses a
stored choice that differs from what choose() gives.

Usage:
  python3 scripts/i18n/model_table.py                 # print the table
  python3 scripts/i18n/model_table.py --check         # exit 1 on any defect
  python3 scripts/i18n/model_table.py --write         # after a change of the rule block
  python3 scripts/i18n/model_table.py --json          # the resolved choices
  python3 scripts/i18n/model_table.py --locale sw     # one language
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
TABLE = HERE / "model_table.json"
ROOT = Path(os.environ.get("CGA_I18N_ROOT") or HERE.parents[1])


class TableError(ValueError):
    """The data file is wrong. The message says what and where."""


def load(path: Path | None = None) -> dict:
    """Read and validate the table. Raises TableError on any defect."""
    p = Path(path) if path else TABLE
    try:
        table = json.loads(p.read_text(encoding="utf-8"))
    except FileNotFoundError as exc:
        raise TableError(f"model table not found: {p}") from exc
    except json.JSONDecodeError as exc:
        raise TableError(f"model table is not valid JSON: {p}: {exc}") from exc
    problems = check(table)
    if problems:
        raise TableError("model table defects:\n  " + "\n  ".join(problems))
    return table


def model_ids(table: dict) -> list[str]:
    return [m["id"] for m in table.get("models", [])]


def model(table: dict, model_id: str) -> dict:
    for m in table.get("models", []):
        if m["id"] == model_id:
            return m
    raise TableError(f"model {model_id!r} is not in the table")


def cheapest_first(table: dict) -> list[str]:
    """Model ids ordered by price, cheapest first. Computed from the prices,
    then compared with the stored order by check()."""
    return [m["id"] for m in sorted(
        table.get("models", []),
        key=lambda m: (m["output_per_mtok"], m["input_per_mtok"]))]


def in_use(table: dict) -> list[str]:
    """The models the rule may choose, cheapest first: all but rule.not_used."""
    out = set(table["rule"].get("not_used") or [])
    return [mid for mid in cheapest_first(table) if mid not in out]


def choose(scores: dict, table: dict) -> tuple[str, str]:
    """
    THE RULE. Returns (model id, which branch):
      "threshold"  the cheapest model whose published score is at or above
                   the threshold
      "best"       no model reaches the threshold, so the best model
      "no_number"  no published number for the language, so the best model
    """
    rule = table["rule"]
    best = rule["best_model"]
    if not scores:
        return best, "no_number"
    for mid in in_use(table):
        score = scores.get(mid)
        if isinstance(score, (int, float)) and score >= rule["threshold"]:
            return mid, "threshold"
    return best, "best"


def chosen_for(locale: str, table: dict) -> str:
    """The model the rule gives for a language. A language that is not in the
    table has no published number, so the rule gives the best model."""
    row = table.get("languages", {}).get(locale)
    if row is None:
        return table["rule"]["best_model"]
    return choose(row.get("scores") or {}, table)[0]


def target_locales(root: Path | None = None) -> list[str]:
    """The target languages of the registry (target: true, English left out)."""
    js = (root or ROOT) / "resources" / "js" / "i18n" / "locales.generated.js"
    if not js.exists():
        return []
    src = js.read_text(encoding="utf-8")
    return [m.group(1) for m in re.finditer(r'\{ code: "([\w-]+)".*?target: (true|false)', src)
            if m.group(2) == "true" and m.group(1) != "en"]


def check(table: dict, registry_root: Path | None = None) -> list[str]:
    """Every defect of the table, as plain sentences. Empty means sound.
    With registry_root, the rows are also compared with the target languages
    of that tree's registry: the --check command does this for the
    repository. load() does not, so a tool pointed at another tree
    (CGA_I18N_ROOT) still reads the table."""
    out: list[str] = []
    rule = table.get("rule") or {}
    models = table.get("models") or []
    ids = [m.get("id") for m in models]
    sources = table.get("sources") or {}
    if not isinstance(rule.get("threshold"), (int, float)):
        out.append("rule.threshold is not a number")
        return out
    if not rule.get("operator_words"):
        out.append("rule.operator_words is empty")
    if not ids:
        out.append("no models")
        return out
    for m in models:
        for field in ("input_per_mtok", "output_per_mtok", "batch_input_per_mtok", "batch_output_per_mtok"):
            if not isinstance(m.get(field), (int, float)) or m[field] <= 0:
                out.append(f"model {m.get('id')}: {field} is not a positive number")
    if out:
        return out
    if rule.get("best_model") not in ids:
        out.append(f"rule.best_model {rule.get('best_model')!r} is not a model of the table")
    if rule.get("best_model") in (rule.get("not_used") or []):
        out.append("rule.best_model is also in rule.not_used")
    for mid in rule.get("not_used") or []:
        if mid not in ids:
            out.append(f"rule.not_used names {mid!r}, which is not a model of the table")
    if rule.get("cheapest_first") != cheapest_first(table):
        out.append("rule.cheapest_first does not match the order of the prices")
    for key, src in sources.items():
        if not str(src.get("url", "")).startswith("https://"):
            out.append(f"source {key}: no https link")
    tiers = (table.get("rate_limits") or {}).get("tiers") or {}
    default_tier = (table.get("rate_limits") or {}).get("default_tier")
    if default_tier not in tiers:
        out.append("rate_limits.default_tier is not one of the tiers")
    for tier, rows in tiers.items():
        for mid in ids:
            row = rows.get(mid) or {}
            if not all(isinstance(row.get(k), int) and row[k] > 0 for k in ("rpm", "itpm", "otpm")):
                out.append(f"rate_limits.tiers.{tier}.{mid}: rpm, itpm and otpm must be positive whole numbers")
    for code, row in (table.get("languages") or {}).items():
        scores = row.get("scores") or {}
        if row.get("published"):
            if set(scores) != set(ids):
                out.append(f"{code}: a published row must hold one score for each model")
            if row.get("source") not in sources:
                out.append(f"{code}: a published row must name a source of the table")
            if not row.get("table_row"):
                out.append(f"{code}: a published row must name the row of the source table")
        else:
            if scores:
                out.append(f"{code}: scores are present but published is false")
            if "no published number" not in str(row.get("reason", "")).lower():
                out.append(f"{code}: the reason must say that there is no published number")
        for mid, score in scores.items():
            if mid not in ids:
                out.append(f"{code}: score for unknown model {mid!r}")
            elif not isinstance(score, (int, float)) or not 0 < score <= 100:
                out.append(f"{code}: score {score!r} of {mid} is not a percentage")
        want = choose(scores, table)[0]
        if row.get("chosen") != want:
            out.append(f"{code}: stored choice {row.get('chosen')!r} differs from the rule, which gives {want!r}")
        if not row.get("reason"):
            out.append(f"{code}: no reason")
    targets = target_locales(registry_root) if registry_root else []
    if targets:
        have = set(table.get("languages") or {})
        for code in targets:
            if code not in have:
                out.append(f"{code}: a target language of the registry has no row")
        for code in sorted(have - set(targets)):
            out.append(f"{code}: a row for a language that is not a target of the registry")
    return out


def rewrite(table: dict) -> int:
    """Set the stored choice, and its reason, of every row from the rule. Gives
    the number of rows that changed."""
    changed = 0
    limit = f"{table['rule']['threshold']:g} percent"
    for row in (table.get("languages") or {}).values():
        mid, branch = choose(row.get("scores") or {}, table)
        reason = {"threshold": f"Cheapest model in use at {limit} or above in the published table.",
                  "best": f"No model in use reaches {limit} in the published table. The rule gives the best model.",
                  }.get(branch, row.get("reason"))
        changed += (row.get("chosen"), row.get("reason")) != (mid, reason)
        row.update({"chosen": mid, "reason": reason})
    return changed


# ─── Estimates (the dry run and the lane sizing; never a bill) ───────────────
def _ratio(table: dict, script: str) -> float:
    ratios = table["estimate"]["output_tokens_per_source_token"]
    return float(ratios.get(script, ratios["default"]))


def estimate_tokens(table: dict, *, chars: int, entries: int, script: str,
                    chunk_chars: int, chunk_strings: int, second_pass: bool = False,
                    current_chars: int = 0, measured: dict | None = None) -> dict:
    """
    Estimated requests and tokens of one language. Every factor comes from the
    table's estimate block (assumptions, said so there), or from a measured
    usage record of a bounded run when one exists.
      first pass    in = source + overhead per request; out = translation + thinking
      second pass   in = source + current translation + overhead per request;
                    out = the share of strings the reviewer changes + thinking
    """
    est = table["estimate"]
    if entries <= 0 or chars <= 0:
        return {"requests": 0, "input_tokens": 0, "output_tokens": 0, "basis": "nothing to do"}
    # A second-pass request carries the English and the translation, and its
    # chunk ends at the same budget, so both count toward the requests.
    carried = chars + (current_chars if second_pass else 0)
    requests = max(-(-carried // max(chunk_chars, 1)), -(-entries // max(chunk_strings, 1)))
    src = chars / float(est["english_chars_per_token"])
    ratio = _ratio(table, script)
    thinking = 1.0 + float(est["thinking_tokens_per_output_token"])
    overhead = requests * int(est["request_overhead_tokens"])
    if second_pass:
        tokens_in = src + src * ratio + overhead
        tokens_out = src * ratio * float(est["second_pass_change_share"]) * thinking
        basis = "assumptions"
    elif measured and measured.get("source_chars") and measured.get("output_tokens"):
        tokens_in = chars * measured["input_tokens"] / measured["source_chars"]
        tokens_out = chars * measured["output_tokens"] / measured["source_chars"]
        basis = "measured"
    else:
        tokens_in = src + overhead
        tokens_out = src * ratio * thinking
        basis = "assumptions"
    return {"requests": int(requests), "input_tokens": int(round(tokens_in)),
            "output_tokens": int(round(tokens_out)), "basis": basis}


def cost_usd(table: dict, model_id: str, input_tokens: int, output_tokens: int) -> dict:
    """Standard and Batch API cost of a token count, from the table's prices."""
    m = model(table, model_id)
    return {
        "standard": round(input_tokens / 1e6 * m["input_per_mtok"] + output_tokens / 1e6 * m["output_per_mtok"], 2),
        "batch": round(input_tokens / 1e6 * m["batch_input_per_mtok"]
                       + output_tokens / 1e6 * m["batch_output_per_mtok"], 2),
    }


def rate_limits(table: dict, model_id: str) -> dict:
    """
    The limits the lanes of one model are sized from: {"rpm", "itpm", "otpm",
    "basis"}. Order: CGA_TRANSLATE_LIMITS (JSON, model id -> limits, the
    operator's real numbers from the Console) wins; else the documented tier
    named by CGA_TRANSLATE_TIER; else the table's default tier.
    """
    env = os.environ.get("CGA_TRANSLATE_LIMITS")
    if env:
        try:
            row = json.loads(env).get(model_id)
            if row and all(int(row[k]) > 0 for k in ("rpm", "itpm", "otpm")):
                return {k: int(row[k]) for k in ("rpm", "itpm", "otpm")} | {"basis": "CGA_TRANSLATE_LIMITS"}
        except (ValueError, KeyError, TypeError, AttributeError):
            pass
    tiers = table["rate_limits"]["tiers"]
    tier = os.environ.get("CGA_TRANSLATE_TIER") or table["rate_limits"]["default_tier"]
    if tier not in tiers:
        tier = table["rate_limits"]["default_tier"]
    row = tiers[tier].get(model_id)
    if row is None:
        raise TableError(f"no rate limits for model {model_id!r}")
    return dict(row, basis=f"documented {tier} tier")


def lanes_for_model(table: dict, model_id: str, *, chunk_chars: int, chunk_strings: int) -> dict:
    """
    How many lanes one model's rate limits carry. A lane sends one request at
    a time. Its appetite per minute is one full chunk every seconds_per_request
    at the most expanding script; the limits, times rate_limit_share, divided
    by that appetite give the lanes. Never below one lane.
    """
    est = table["estimate"]
    limits = rate_limits(table, model_id)
    per_request = estimate_tokens(table, chars=chunk_chars, entries=1, script="default",
                                  chunk_chars=chunk_chars, chunk_strings=chunk_strings)
    per_minute = 60.0 / float(est["seconds_per_request"])
    share = float(os.environ.get("CGA_TRANSLATE_RATE_SHARE") or est["rate_limit_share"])
    by = {
        "rpm": limits["rpm"] * share / per_minute,
        "itpm": limits["itpm"] * share / (per_request["input_tokens"] * per_minute),
        "otpm": limits["otpm"] * share / (per_request["output_tokens"] * per_minute),
    }
    bound = min(by, key=by.get)
    return {"lanes": max(1, int(by[bound])), "bound_by": bound, "limits": limits}


def resolved(table: dict) -> dict:
    """locale -> {model, branch, scores, source link} for every row."""
    out = {}
    for code, row in sorted((table.get("languages") or {}).items()):
        scores = row.get("scores") or {}
        mid, branch = choose(scores, table)
        src = (table.get("sources") or {}).get(row.get("source") or "", {})
        out[code] = {"name": row.get("name", code), "model": mid, "branch": branch,
                     "scores": scores, "source_url": src.get("url"),
                     "in_global_mmlu": bool(row.get("in_global_mmlu")),
                     "reason": row.get("reason", "")}
    return out


def print_table(table: dict, only: str | None = None) -> None:
    ids = cheapest_first(table)
    short = {i: i.replace("claude-", "") for i in ids}
    head = f"{'code':<8} {'language':<22} " + " ".join(f"{short[i]:>11}" for i in ids) + "  chosen"
    print(head)
    print("-" * len(head))
    for code, row in resolved(table).items():
        if only and code != only:
            continue
        cells = " ".join(
            f"{(str(row['scores'][i]) + '%') if i in row['scores'] else 'no number':>11}" for i in ids)
        print(f"{code:<8} {row['name'][:22]:<22} {cells}  {short[row['model']]} ({row['branch']})")
    if not only:
        counts: dict[str, int] = {}
        for row in resolved(table).values():
            counts[row["model"]] = counts.get(row["model"], 0) + 1
        print("\nlanguages per model: " + ", ".join(f"{short[i]} {counts.get(i, 0)}" for i in ids))
        print(f"rule: {table['rule']['operator_words']}")
        print(f"threshold: {table['rule']['threshold']:g} percent on: {table['rule']['metric']}")


def main() -> int:
    ap = argparse.ArgumentParser(description="The per-language model table of the translation run.")
    ap.add_argument("--check", action="store_true")
    ap.add_argument("--write", action="store_true", help="set the stored choices from the rule block")
    ap.add_argument("--json", action="store_true")
    ap.add_argument("--locale")
    ap.add_argument("--table", help="another table file (for tests)")
    args = ap.parse_args()
    path = Path(args.table) if args.table else TABLE
    try:
        raw = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        print(f"cannot read the model table: {exc}")
        return 1
    if args.write:
        changed = rewrite(raw)
        problems = check(raw, registry_root=HERE.parents[1])
        if not problems:
            path.write_text(json.dumps(raw, ensure_ascii=False, indent=2) + "\n", encoding="utf-8", newline="\n")
        for line in problems:
            print(f"  defect: {line}")
        print("nothing written" if problems else f"{changed} rows changed")
        return 1 if problems else 0
    problems = check(raw, registry_root=HERE.parents[1])
    if args.check:
        for line in problems:
            print(f"  defect: {line}")
        print("model table: " + ("sound" if not problems else f"{len(problems)} defects"))
        return 1 if problems else 0
    if problems:
        for line in problems:
            print(f"  defect: {line}")
        return 1
    if args.json:
        rows = resolved(raw)
        if args.locale:
            rows = {args.locale: rows.get(args.locale) or {
                "model": chosen_for(args.locale, raw), "branch": "no_number", "scores": {}}}
        print(json.dumps(rows, ensure_ascii=False, indent=2))
        return 0
    print_table(raw, args.locale)
    return 0


if __name__ == "__main__":
    for _stream in (sys.stdout, sys.stderr):
        if hasattr(_stream, "reconfigure"):
            _stream.reconfigure(encoding="utf-8", errors="replace")
    raise SystemExit(main())
