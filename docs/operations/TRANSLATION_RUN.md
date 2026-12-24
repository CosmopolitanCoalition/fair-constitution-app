# The mass translation run

Last changed 2026-12-23 (wave R, lane run-tooling).

This page describes the tooling of the mass translation run and the research behind the model of each language.
The run itself is the operator's order. No command on this page was run against a paid model.
The page that describes how the app is translated and checked is [`docs/i18n/METHODS.md`](../i18n/METHODS.md).

## 1. What the run reads

One command covers every English catalogue.

| Catalogue | English file | File of a language |
|---|---|---|
| Browser namespaces | `resources/js/i18n/locales/en/<namespace>.json` | `resources/js/i18n/locales/<code>/<namespace>.json` |
| Server text | `lang/en.json` | `lang/<code>.json` |
| Root dictionary (`_root`) | `resources/js/i18n/en.json` | `resources/js/i18n/<code>.json` |

The root dictionary was outside the run before wave R. It is now a row of `scripts/i18n/run_catalogues.json`.
A new English JSON catalogue joins the run with one more row in that file. The row gives the name, the English file, the file of a language, and the shape (`flat` or `nested`).
A text that is in no catalogue file is not in the run. The run reads catalogue files, not code.

Measured on 2026-12-23 at commit `0261478ec` with the dry-run report: 131 catalogues, 50,216 English entries, 75 target languages, 2,341,318 entries to translate.

## 2. The commands

All commands run from the repository root.

| Purpose | Command | Spends |
|---|---|---|
| The model table | `python3 scripts/i18n/model_table.py` | nothing |
| Check the model table | `python3 scripts/i18n/model_table.py --check` | nothing |
| The dry-run report | `python3 scripts/i18n/translate_plan.py` | nothing |
| The lanes of a run | `python3 scripts/i18n/translate_run.py --plan --provider claude` | nothing |
| A bounded test of one language | `python3 scripts/i18n/translate_catalog.py --locale es --provider claude --limit 200 --yes-spend` | a little |
| The first pass, all languages | `python3 scripts/i18n/translate_run.py --provider claude --yes-spend` | yes |
| Continue a run | `python3 scripts/i18n/translate_run.py --resume --yes-spend` | yes |
| The second pass, all languages | `python3 scripts/i18n/translate_run.py --pass second --provider claude --yes-spend` | yes |
| Apply accepted second-pass proposals | `python3 scripts/i18n/second_pass.py --locale es --apply` | nothing |
| Watch a run | `python3 scripts/i18n/translate_run.py --status --verbose` | nothing |
| Stop a run | `python3 scripts/i18n/translate_run.py --halt` | nothing |

A paid provider needs `--yes-spend` on the command the operator types. The orchestrator passes it to each worker.
Without the flag the orchestrator starts nothing and says so. The flag is never stored in a file. A resume needs it again.

The credentials are the operator's. The Anthropic SDK reads them from the environment. No script holds or prints a key.

## 3. The model of each language

### The rule

The operator's words: "the cheapest model that is a 99 percentile or above. And if none are available, then the best one."

The tooling reads the rule this way:

1. A model qualifies for a language when its published score for that language is 99.0 percent or above.
2. The cheapest qualifying model is chosen.
3. When no model qualifies, the best model is chosen.
4. When no number is published for the language, no model is known to qualify. The best model is chosen.

The best model is Claude Fable 5.2. The data file is `scripts/i18n/model_table.json`. The one owner of the rule is `choose()` in `scripts/i18n/model_table.py`.
The threshold, the price order and the best model are fields of the data file. A change of one field changes every choice.

### The published numbers

Source: [Multilingual support, Claude Platform documentation](https://platform.claude.com/docs/en/build-with-claude/multilingual-support), read on 2026-12-23.

The page shows zero-shot scores on Global-MMLU. Each score is a percentage of the same model's English score.
The page says Global-MMLU extends the MMLU test set to 42 languages. The page shows 14 languages and English. Thirteen of the 14 are target languages of this app. Yoruba is not a target.
All scores use adaptive thinking at the `max` effort level.

| Language | Code | Fable 5.2 | Opus 5.6 | Sonnet 5.6 | Haiku 5.5 | Chosen by the rule |
|---|---|---|---|---|---|---|
| Spanish | es | 99.8 | 99.6 | 99.2 | 98.1 | Sonnet 5.6 |
| Portuguese (Brazil) | pt | 99.4 | 99.3 | 99.1 | 98.1 | Sonnet 5.6 |
| Italian | it | 99.5 | 99.3 | 99.0 | 97.7 | Sonnet 5.6 |
| French | fr | 99.6 | 99.2 | 99.0 | 97.7 | Sonnet 5.6 |
| Indonesian | id | 99.4 | 99.2 | 98.6 | 97.1 | Opus 5.6 |
| German | de | 99.5 | 99.1 | 98.8 | 97.4 | Opus 5.6 |
| Arabic | ar | 99.6 | 99.2 | 98.7 | 96.6 | Opus 5.6 |
| Chinese (Simplified) | zh-Hans | 99.6 | 99.2 | 98.9 | 97.7 | Opus 5.6 |
| Korean | ko | 99.6 | 99.0 | 98.5 | 97.0 | Opus 5.6 |
| Japanese | ja | 99.5 | 99.0 | 98.7 | 97.4 | Opus 5.6 |
| Hindi | hi | 99.4 | 99.2 | 98.8 | 96.6 | Opus 5.6 |
| Bengali | bn | 99.2 | 98.8 | 98.0 | 95.4 | Fable 5.2 |
| Swahili | sw | 99.2 | 98.4 | 97.7 | 94.0 | Fable 5.2 |

Haiku 5.5 reaches 99.0 percent in no published row. The rule chooses it for no language.

### The languages with no published number

62 of the 75 target languages have no published number for these four models. The rule gives Claude Fable 5.2 for each of them.

21 of the 62 are in the Global-MMLU dataset, and the published table does not show their rows:
Amharic, Czech, Greek, Persian, Filipino, Hebrew, Lithuanian, Malay, Nepali, Dutch, Polish, Romanian, Russian, Sinhala, Somali, Serbian, Swedish, Telugu, Turkish, Ukrainian, Vietnamese.
Source of the list of 42 subsets: [the Global-MMLU dataset card](https://huggingface.co/datasets/CohereForAI/Global-MMLU).

41 of the 62 are not in the Global-MMLU dataset:
Afrikaans, Azerbaijani, Bulgarian, Bosnian, Catalan, Welsh, Danish, Estonian, Basque, Finnish, Irish, Galician, Gujarati, Croatian, Hungarian, Armenian, Icelandic, Javanese, Georgian, Kazakh, Khmer, Kannada, Lao, Latvian, Macedonian, Malayalam, Mongolian, Marathi, Maltese, Burmese, Norwegian, Pashto, Slovak, Slovenian, Albanian, Sundanese, Tamil, Thai, Urdu, Uzbek, Zulu.

The field `in_global_mmlu` of each row of the data file holds this fact.

### Other benchmarks that were read

No number from these sources is in the table. None of them holds a score for Claude Haiku 5.5, Sonnet 5.6, Opus 5.6 or Fable 5.2.

| Source | What it holds | Why no number was taken |
|---|---|---|
| [Global MMLU paper, Singh et al.](https://arxiv.org/abs/2412.03304) | The benchmark, 42 languages. | It predates the four models. |
| [WMT24++, Deutsch et al.](https://arxiv.org/abs/2502.12404) | English into 55 languages and dialects, automatic metrics. | The Claude model in it is `claude-3-5-sonnet-20241022`. |
| [From LLM to NMT, Claude 3 Opus on FLORES-200](https://arxiv.org/abs/2404.13813) | Claude 3 Opus against translation baselines. | An older model. The authors report signs that FLORES-200 was in the training data. |

A web search on 2026-12-23 found no published per-language translation score (WMT or FLORES) for the four models.

### Limits of the numbers

These are facts of the source. They are not a recommendation.

- Global-MMLU measures question answering in a language. It does not measure translation into a language.
- The source page says to use the table to compare languages within a model, not to rank models.
- The source page says differences of less than about 1 percentage point are within measurement noise. The threshold of 99.0 is inside that margin for several rows. Example: Italian and French, Sonnet 5.6 at 99.0.
- The source page says each score excludes up to 1.7 percent of the questions.

### The result of the rule

| Model | Languages | Model id |
|---|---|---|
| Claude Haiku 5.5 | 0 | `claude-haiku-5-5` |
| Claude Sonnet 5.6 | 4 | `claude-sonnet-5-6` |
| Claude Opus 5.6 | 7 | `claude-opus-5-6` |
| Claude Fable 5.2 | 64 | `claude-fable-5-2` |

`--model <id>` on `translate_run.py` or `translate_plan.py` sets one model for every language instead of the table.

## 4. Prices and the dry-run estimate

Source of the prices: [Pricing, Claude Platform documentation](https://platform.claude.com/docs/en/about-claude/pricing), read on 2026-12-23. US dollars per million tokens.

| Model | Input | Output | Batch input | Batch output |
|---|---|---|---|---|
| Claude Haiku 5.5 (prompts up to 100,000 tokens) | 0.10 | 0.50 | 0.05 | 0.25 |
| Claude Sonnet 5.6 | 2 | 10 | 1 | 5 |
| Claude Opus 5.6 | 4 | 20 | 2 | 10 |
| Claude Fable 5.2 | 8 | 40 | 4 | 20 |

The dry-run report (`translate_plan.py`) gave these totals on 2026-12-23. It read files only.

| Pass | Entries | Requests | Tokens in | Tokens out | Standard price | Batch price |
|---|---|---|---|---|---|---|
| First pass | 2,341,318 | 58,573 | 58,788,875 | 99,235,282 | 4,066.48 | 2,033.29 |
| Second pass, on what the languages hold today | 1,409,090 | 35,267 | 83,560,296 | 10,221,149 | 984.96 | 492.40 |

| Model | Languages | First pass, standard price |
|---|---|---|
| Claude Fable 5.2 | 64 | 3,788.10 |
| Claude Opus 5.6 | 7 | 231.00 |
| Claude Sonnet 5.6 | 4 | 47.38 |

The entry counts are exact. The token counts and the costs are estimates.
The factors of the estimate are in the `estimate` block of `model_table.json`. They are assumptions, and the block says so:
characters per token of English, output tokens per source token by script, thinking tokens per output token, overhead tokens per request, and the share of strings a second pass changes.
A bounded real run of a language writes its measured token use to `storage/app/i18n-run/usage/<code>.json`. The report then uses the measured ratio for that language and marks the row `measured`.

After a first pass the second pass reads every entry of every language. Its cost is then higher than the row above.

The run tooling sends standard requests. The batch column shows the price of the same tokens through the Message Batches API. A batch mode is not built.

## 5. How a run is sized

No fixed worker count. A lane is one worker process. A worker takes one language through every catalogue.

- **Host ceiling.** The smaller of two numbers: cores times lanes per core, and 60 percent of the free memory divided by the memory of one worker. For the local NLLB model on a GPU: free GPU memory divided by the memory of one model copy. The floor is one lane. `--workers N` only lowers the ceiling.
- **Rate ceiling of a model.** The rate limits of the model, times a share (0.8), divided by what one lane sends per minute. The limits come from `CGA_TRANSLATE_LIMITS` (the real numbers of the account, as JSON), else from the documented tier named by `CGA_TRANSLATE_TIER`, else from the Start tier.
- **Piles.** The languages of one model are one pile, ordered by the entries left. A pile is drained from both ends: one lane takes the largest language, the next lane takes the smallest.
- **Sibling piles.** Models are sibling piles. Lanes are split evenly between them. A pile that ends gives its lanes to the others. A pile at its rate ceiling does not block another pile.
- **Ramp.** For a paid provider, lanes start one at a time over about one minute.
- **Rate-limit answers.** The SDK waits the time of the `retry-after` header and sends the request again.

Source of the limits: [Rate limits, Claude Platform documentation](https://platform.claude.com/docs/en/api/rate-limits), read on 2026-12-23. Start tier, per minute:

| Model | Requests | Input tokens | Output tokens |
|---|---|---|---|
| Claude Fable 5.2 | 4,000 | 500,000 | 100,000 |
| Claude Opus 5.6 | 4,000 | 2,000,000 | 400,000 |
| Claude Sonnet 5.6 | 4,000 | 2,000,000 | 400,000 |
| Claude Haiku 5.5 | 4,000 | 2,000,000 | 400,000 |

The same page gives a monthly spend cap per tier: Start 500, Build 1,000, Scale 200,000 US dollars.
The estimated first pass at the standard price is above the Start cap and the Build cap.
The same page says a new organization can start in an Evaluation tier with lower limits.

`translate_run.py --plan --provider claude` prints the ceilings of this host and this tier before any run.

## 6. Chunked, resumable, visible

- **Chunk.** A request carries at most 40 strings and at most a character budget of English text. The budget is derived from the reply limit of a request. `CGA_TRANSLATE_CHUNK_CHARS` overrides it. Each chunk is written to the catalogue before the next chunk starts. A write replaces the file whole, so a stopped worker never leaves a half-written catalogue. A write that cannot be done ends the worker with an error.
- **Resume, worker.** A worker skips every key the language holds. A stopped worker loses one chunk at most.
- **Resume, run.** The ledger `storage/app/i18n-run/run.json` records each language: queued, running, done, failed or halted, with the exit code and the log file. `--resume` runs the languages that are not done. An option typed on the resume command wins over the ledger.
- **Resume, forced run.** `--force` translates again what a language holds. The run keeps a mark of each string it finished in `storage/app/i18n-run/forced/`. A resume skips those strings.
- **One worker for a language.** A lock of the operating system holds each language. A second worker on the same language starts nothing and says so.
- **A start replaces the run before it.** `translate_run.py`, with or without `--resume`, ends a run that is still alive and the workers it left on the same languages. This costs at most one chunk for each lane. Do not start a second run beside a live one.
- **Broken file.** A catalogue file that is not valid JSON stops the language with the file name. It is not read as empty and it is not overwritten.
- **Visible.** `--status` prints, per language: state, model, done, left, review, elapsed, estimate. `--verbose` adds the same per catalogue. The page `/system/translations` reads the same files.
- **Failure.** Worker output goes to `storage/app/i18n-run/logs/<code>.log`. A worker that ends with a code other than zero marks its language failed. The run then ends with status failed and exit code 1. A worker stops after three provider errors in a row.
- **Halt.** `--halt` writes a file. Workers stop at the next chunk boundary. No new lane starts. Queued languages stay queued for `--resume`. A parked worker ends with code 75, and its language is recorded as halted.

## 7. The second pass

`second_pass.py` reads each held translation again with its English.
It reads a string when the language holds it, a person has not reviewed or locked it, and it differs from the English.
The model returns only the entries it would change, each with a reason.

The pass writes no catalogue. It writes proposals to `storage/app/i18n-review/<code>/<catalogue>.json`. Each proposal holds the English, the current text, the proposed text, the reason, the result of the quality gate, and an `accept` field.
A reviewer sets `accept` to `true` or `false`. A proposal that fails the quality gate is written with `accept: false`.

`second_pass.py --locale <code> --apply` writes the accepted proposals. `--accept-all` takes every proposal that passes the gate. The apply step calls no model.
The apply step skips a proposal when the string changed after the proposal was made.

The pass is resumable. It records what it read in `<catalogue>.read.json`. A second run skips those pairs.
A reply that cannot be used splits the chunk. A pair that gets no usable reply alone goes to the `no_answer` list of the proposals file, for a person.

## 8. Facts for the operator before a paid run

- A model can refuse a request. The worker treats a refusal as a failed batch. The batch is split, and a string that still fails is marked for review. The worker sets no fallback model, because a fallback would use a model the rule did not choose.
- The quality gate of each string is the same as before: placeholders, tokens, citations and length. A string that fails is not written.
- A reviewed or locked string is never changed by either pass.
- When the account reaches its monthly spend cap, requests fail until the next month or a higher limit (source: the rate limits page above). Each language then stops after three errors and is recorded as failed. `--resume` continues when the account has access again.

## 9. What is not built

- A Message Batches mode. It would halve the price and would not use the per-minute limits.
- A second pass through the local Ollama provider. The second pass has the stub provider and the Claude provider.
- The language package export (`export_master.py`) does not include the root dictionary. The export keeps its own layout.

## 10. Tests

`tests/js/i18nRunTooling.test.mjs` pins the table loader, the rule, the dry run, the catalogue join, the resume, the `--yes-spend` path, the second pass, the lock, the halt, and the whole-file writes. Every test uses the stub provider, a recording worker, a client double, or no provider.
`python3 scripts/i18n/translate_run.py --self-test` pins the lane logic.
