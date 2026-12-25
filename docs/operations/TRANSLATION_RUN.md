# The mass translation run

Last changed 2026-12-24 (lane plan-run).

This page describes the tooling of the mass translation run and the research behind the model of each language.
The run itself is the operator's order. No command on this page was run against a paid model.

There are two roads. Both use the same masks, the same checks and the same writer.

| Road | Who translates | What it needs | Section |
|---|---|---|---|
| By files | Agents of the operator's Claude plan. They only read files and write files. | No key | 2 |
| By the paid API | The Claude API, called by the tool | A key and `--yes-spend` | 3 |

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

Measured on 2026-12-24 with the dry-run report: 137 catalogues, 57,159 English entries, 75 target languages, 2,862,268 entries to translate.

A text is open when the language does not hold it, or when its English changed after its translation (section 7, source marks).

## 2. The road by files

`scripts/i18n/plan_run.py` writes work files and reads answer files. It calls no model.

### The steps for one language

Example: Spanish, every text new. Run from the repository root.

1. Write the work files.
   `python3 scripts/i18n/plan_run.py export --locale es --force --out storage/app/i18n-plan/es`
   `--force` takes every text a person has not reviewed, also the texts the language holds now. Without it only the open texts are taken.
2. Start the translators. Each one reads `instructions.md` once. Then it takes work files. It reads `work/0002.txt` and writes `answers/0002.txt`, and so on. Give each translator its own range of numbers. The model for Spanish is Claude Sonnet 5.6 (section 4).
3. Take the answers. This can be done at any time and as often as wanted, also while translators write.
   `python3 scripts/i18n/plan_run.py take --locale es --out storage/app/i18n-plan/es`
4. Read the state.
   `python3 scripts/i18n/plan_run.py status --locale es --out storage/app/i18n-plan/es`
5. `take` writes the refused texts into new work files with the name `NNNN-retry.txt`. Each text has the reason in front of it. Give them to a translator and take again. Repeat until `status` shows open 0 and refused 0.
6. Read the lists in `reports/`: `english.txt` (text that looks English), `glossary.txt` (a settled term was not found), `button.txt` (a button that grew: look at it on a phone), `refused.txt` (refused three times). They are lists for a person. Nothing in the first three was refused. The glossary list holds many correct texts, because a term can have another meaning in a sentence.
7. Second reading. It is a new folder.
   `python3 scripts/i18n/plan_run.py export --locale es --pass second --out storage/app/i18n-plan/es-second`
   The translators answer with the changes only. A file without a change holds only `END`.
   `python3 scripts/i18n/plan_run.py take --locale es --out storage/app/i18n-plan/es-second`
   The proposals go to `storage/app/i18n-review/es/`. No catalogue is written.
8. Apply the proposals: `python3 scripts/i18n/second_pass.py --locale es --apply --accept-all`, or set `accept` on each one first (section 8).
9. Do the steps after a run (section 9).

### The files

A full Spanish export was measured on 2026-12-24: 57,060 texts, 288 work files (0002 to 0289), about 5 KB of instructions. 99 texts hold only codes and signs. `take` copies them and no translator sees them.

- A work file holds at most 200 texts and at most a number of characters. The number comes from the script of the language and the token estimates in `model_table.json`, for an answer of about 8,000 tokens. `--chunk` and `--chars` change both.
- A work line is `17kf Text ## place`. An answer line is `17kf Translated text`. The last line is `END`. The two letters of an id come from the text, so an answer on the wrong line is refused.
- The part after `##` is the place of the text, for a text of one or two words also its key, and a `NOTE` on its meaning. Translators follow the note and do not write it.
- Word lists (`spoken_words_*`) are in their own files and have their own rules.
- The folder is under `storage/app`. It is not in git.

### Notes on the meaning

The first four languages misread 325 English texts (`storage/app/i18n-plan/grade/multi.txt`), mostly because a word had two meanings or a sentence could be read two ways. Most of these texts were reworded. The others have a note.

The notes are in `resources/js/i18n/glossary/notes.json`, in English, for all languages:

| Part | What it holds | Where a translator sees it |
|---|---|---|
| `words` | A word of the app and what it means here | `instructions.md`, section Meanings |
| `rules` | Rules of writing for every language, for example the gender of an inserted name | the same section |
| `texts` | The note of an exact English text | behind the text |
| `keys` | The note of one place, `namespace:key` | behind the text. It wins over a note in `texts` |

The settled terms in `instructions.md` have their `context` of `term-base.json` behind them.
The paid road and its second pass get `words` and `rules`. They do not get the notes of single texts.
`tests/js/i18nNotes.test.mjs` fails when a note has lost its text.

### What a fault costs

| Event | Result |
|---|---|
| An answer file is missing | The file stays open. `status` names it. |
| A translator stops in the middle of a file | The texts before the last line count. The last line and the rest go to a retry file. In a second reading the whole file is read again. |
| An id is missing, doubled, changed or not of the file | Only that text is refused. |
| In a second reading a line cannot be placed (the answer of another file, or no id) | The whole file is read again. A text that a second-reading answer does not name counts as read, so such a file cannot be trusted. |
| A file is empty or not text | All its texts go to a retry file. No catalogue changes. |
| `take` is killed | Each file is written whole. The next `take` reads the file in work again. |
| `take` runs twice | The second one finds nothing new and changes nothing. |
| `export` runs twice into one folder | Only texts the folder does not hold are written. A changed English text comes in as new. |
| A second `take`, or a run of the paid road, on the same language | The second one starts nothing and says so. |
| A person changed or reviewed a text after the export | The person's text stays. `status` counts it as left alone. |
| The English changed after the export | The answer is left alone. Run `export` again. |

## 3. The commands of the paid road

All commands run from the repository root.

| Purpose | Command | Spends |
|---|---|---|
| The model table | `python3 scripts/i18n/model_table.py` | nothing |
| Check the model table | `python3 scripts/i18n/model_table.py --check` | nothing |
| The dry-run report | `python3 scripts/i18n/translate_plan.py` | nothing |
| The lanes of a run | `python3 scripts/i18n/translate_run.py --plan --provider claude` | nothing |
| A bounded test of one language | `python3 scripts/i18n/translate_catalog.py --locale es --provider claude --limit 200 --yes-spend` | a little |
| The first pass, every text new | `python3 scripts/i18n/translate_run.py --provider claude --force --yes-spend` | yes |
| The first pass, open texts only | `python3 scripts/i18n/translate_run.py --provider claude --yes-spend` | yes |
| Continue a run | `python3 scripts/i18n/translate_run.py --resume --yes-spend` | yes |
| The second pass, all languages | `python3 scripts/i18n/translate_run.py --pass second --provider claude --yes-spend` | yes |
| Apply accepted second-pass proposals | `python3 scripts/i18n/second_pass.py --locale es --apply` | nothing |
| Watch a run | `python3 scripts/i18n/translate_run.py --status --verbose` | nothing |
| Stop a run | `python3 scripts/i18n/translate_run.py --halt` | nothing |

A paid provider needs `--yes-spend` on the command the operator types. The orchestrator passes it to each worker.
Without the flag the orchestrator starts nothing and says so. The flag is never stored in a file. A resume needs it again.

The credentials are the operator's. The Anthropic SDK reads them from the environment. No script holds or prints a key.

Without `--force` a run leaves the translations a language holds as they are. A reviewed or locked text is never changed.

## 4. The model of each language

### The rule

The operator's words: "the cheapest model that is a 99 percentile or above. And if none are available, then the best one."

The tooling reads the rule this way:

1. A model qualifies for a language when its published score for that language is 99.0 percent or above.
2. The cheapest qualifying model is chosen.
3. When no model qualifies, the best model is chosen.
4. When no number is published for the language, no model is known to qualify. The best model is chosen.

**Models in use.** By the operator's order of 2026-12-24 no Mythos or Fable model is used for now. The best model is Claude Opus 5.6.
Two fields of the `rule` block hold this: `best_model` and `not_used`. To change it back, set `best_model` to `claude-fable-5-2`, empty `not_used`, and run `python3 scripts/i18n/model_table.py --write`. The command sets the choice of every row again.

The data file is `scripts/i18n/model_table.json`. The one owner of the rule is `choose()` in `scripts/i18n/model_table.py`.
The threshold, the price order and the best model are fields of the data file. After a change of a field run `--write`. The check refuses a table with choices that do not fit the rule.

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
| Bengali | bn | 99.2 | 98.8 | 98.0 | 95.4 | Opus 5.6 |
| Swahili | sw | 99.2 | 98.4 | 97.7 | 94.0 | Opus 5.6 |

Haiku 5.5 reaches 99.0 percent in no published row. The rule chooses it for no language.

### The languages with no published number

62 of the 75 target languages have no published number for these four models. The rule gives Claude Opus 5.6 for each of them.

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
| Claude Opus 5.6 | 71 | `claude-opus-5-6` |
| Claude Fable 5.2 | 0 (not in use) | `claude-fable-5-2` |

`--model <id>` on `translate_run.py` or `translate_plan.py` sets one model for every language instead of the table.

## 5. Prices and the dry-run estimate

Source of the prices: [Pricing, Claude Platform documentation](https://platform.claude.com/docs/en/about-claude/pricing), read on 2026-12-23. US dollars per million tokens.

| Model | Input | Output | Batch input | Batch output |
|---|---|---|---|---|
| Claude Haiku 5.5 (prompts up to 100,000 tokens) | 0.10 | 0.50 | 0.05 | 0.25 |
| Claude Sonnet 5.6 | 2 | 10 | 1 | 5 |
| Claude Opus 5.6 | 4 | 20 | 2 | 10 |
| Claude Fable 5.2 | 8 | 40 | 4 | 20 |

The dry-run report (`translate_plan.py`) gave these totals on 2026-12-24. They hold for the paid road. It read files only.

| Pass | Entries | Requests | Tokens in | Tokens out | Standard price | Batch price |
|---|---|---|---|---|---|---|
| First pass, open texts | 2,862,268 | 71,620 | 72,676,012 | 123,764,186 | 2,706.75 | 1,353.45 |
| Second pass, on what the languages hold today | 1,408,865 | 35,256 | 83,547,990 | 10,220,038 | 526.27 | 263.19 |

| Model | Languages | First pass, standard price |
|---|---|---|
| Claude Opus 5.6 | 71 | 2,647.64 |
| Claude Sonnet 5.6 | 4 | 59.11 |

The entry counts are exact. The token counts and the costs are estimates.
The factors of the estimate are in the `estimate` block of `model_table.json`. They are assumptions, and the block says so:
characters per token of English, output tokens per source token by script, thinking tokens per output token, overhead tokens per request, and the share of strings a second pass changes.
A bounded real run of a language writes its measured token use to `storage/app/i18n-run/usage/<code>.json`. The report then uses the measured ratio for that language and marks the row `measured`.

After a first pass the second pass reads every entry of every language. Its cost is then higher than the row above.

The run tooling sends standard requests. The batch column shows the price of the same tokens through the Message Batches API. A batch mode is not built.

## 6. How a run of the paid road is sized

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

## 7. Chunked, resumable, visible

**Source marks.** `resources/js/i18n/source/<code>/<catalogue>.txt` keeps one line of 12 characters for each text a tool wrote: a short hash of the key, of the English and of the translation. The lines are sorted, so a change in git shows only the changed texts. When the English of a text changes later, the text is open again without `--force`. A reviewed or locked one is reported and not opened. A text a person wrote since then is left alone. The server text needs no mark, because its key is the English. Translations made before the marks existed have no mark, so a change of their English is not seen until they are translated once more. An import on the translation board of the app writes no mark.

The points below describe the paid road.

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

## 8. The second pass

`second_pass.py` reads each held translation again with its English.
It reads a string when the language holds it, a person has not reviewed or locked it, and it differs from the English.
The model returns only the entries it would change, each with a reason.

The pass writes no catalogue. It writes proposals to `storage/app/i18n-review/<code>/<catalogue>.json`. Each proposal holds the English, the current text, the proposed text, the reason, the result of the quality gate, and an `accept` field.
A reviewer sets `accept` to `true` or `false`. A proposal that fails the quality gate is written with `accept: false`.

The road by files uses the same reading marks and the same place for proposals.

`second_pass.py --locale <code> --apply` writes the accepted proposals. `--accept-all` takes every proposal that passes the gate. The apply step calls no model.
The apply step skips a proposal when the string changed after the proposal was made.

The pass is resumable. It records what it read in `<catalogue>.read.json`. A second run skips those pairs.
A reply that cannot be used splits the chunk. A pair that gets no usable reply alone goes to the `no_answer` list of the proposals file, for a person.

## 9. After a run

1. `node scripts/i18n/check.mjs --locale es`: the gate for one language, pages and server text. Without `--locale` it reads every language and writes `coverage.json`.
2. `node scripts/i18n/awaiting.mjs`: writes the list of waiting texts again. The new translations leave the list. A language that lacks no text enters the part `finished` of the list, by name.
   - The part `finished` names what a finished language lacks since its pass: new English text, by key.
   - The follow-up run takes exactly those texts, and texts whose English changed: `python scripts/i18n/plan_run.py export --locale es --out <folder>`, without `--force`.
   - `node scripts/i18n/drop_orphans.mjs` deletes translations whose English text no longer exists. Run it after English text was removed or renamed.
3. `node scripts/i18n/installer_text.mjs`: writes the texts of the installers (`scripts/install/setup_text.<code>.env`) from the translated `c_installer` catalogue. An installer runs before the app, so it cannot read a catalogue.
4. `node --experimental-vm-modules --test tests/js/i18n*.test.mjs`.
5. `npm run build`. The interface shows the new text after a build and an update of the box.
6. Look at the buttons of `reports/button.txt` on a phone.
7. Commit the catalogues, `meta/`, `source/`, `awaiting_translation.json`, `coverage.json` and `scripts/install/` together.

### Plurals in English text

- A text with a count is one text with its forms. On a page: `{n} seat | {n} seats`, called with `t('ns.key_n', { n }, n)`. On the server: `{1} :count seat|[2,*] :count seats`, called with `trans_choice(text, count)` or `StoredText::choice(text, count)`. Use `[0,*]` when the count can be 0.
- A text with two counts is two texts, or a sentence without a plural.
- `tests/js/i18nPlurals.test.mjs` finds a plural that is built from pieces.

## 10. The checks of a text

`qa()` of `translate_catalog.py` with `text_checks.py` holds the checks. Every provider, the road by files, the import and the second pass use them.

| Refused | Reported only |
|---|---|
| A lost or changed `{name}`, `:name`, code or citation | The text is the same as the English, or English words are left |
| Lost plural forms, or a wrong number of forms for the language | A settled term was not found |
| Text vue-i18n cannot read: a raw `@`, an open brace, a bar that makes a plural | A button that grew |
| Lost or changed HTML tags, or a `<` that opens broken markup | |
| A `{brace}` or an `@:link` the English does not have | |
| A control character, a direction override, a direction sign that does not close | |
| A marker such as `[0]` that was not put back | |
| Far too short or far too long | |
| A button of more than 40 characters and more than four times the English | |

The place of a text (button, link, column) is read from the `.vue` templates. A text the reading does not find has no place, and then the two button checks do not see it.

## 11. Facts for the operator before a paid run

- A model can refuse a request. The worker treats a refusal as a failed batch. The batch is split, and a string that still fails is marked for review. The worker sets no fallback model, because a fallback would use a model the rule did not choose.
- A string that fails a check of section 10 is not written.
- A reviewed or locked string is never changed by either pass.
- When the account reaches its monthly spend cap, requests fail until the next month or a higher limit (source: the rate limits page above). Each language then stops after three errors and is recorded as failed. `--resume` continues when the account has access again.

## 12. What is not built

- A Message Batches mode. It would halve the price and would not use the per-minute limits.
- A second pass through the local Ollama provider. The second pass has the stub provider and the Claude provider.
- The language package import of the app (`LanguagePackageCatalog.php`) has its own copy of the older checks. It does not have the checks added on 2026-12-24.
- `awaiting.mjs` lists missing texts. It does not list texts whose English changed. `plan_run.py status` and the dry-run report count them.
- The language package export (`export_master.py`) does not include the root dictionary. The export keeps its own layout.

## 13. Tests

`tests/js/i18nPlanRun.test.mjs` pins the road by files: the whole road with a double, broken answers, a kill, a second take, the second reading, the source marks, the vue-i18n reading against the real compiler, `check.mjs` on the server text, and the way back to another best model.

`tests/js/i18nRunTooling.test.mjs` pins the table loader, the rule, the dry run, the catalogue join, the resume, the `--yes-spend` path, the second pass, the lock, the halt, and the whole-file writes. Every test uses the stub provider, a recording worker, a client double, or no provider.
`python3 scripts/i18n/translate_run.py --self-test` pins the lane logic. `translate_catalog.py`, `import_translated.py` and `plan_run.py` have a `--self-test` too.
