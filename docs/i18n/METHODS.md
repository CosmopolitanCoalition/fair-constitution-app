# How the app is translated and how that is checked

This page says how the text of the app was translated, with which tools, and what the checks prove and do not prove. It is written for two groups: people who read one of the languages, and developers. The table with the state of each language is [TRANSLATION_STATUS.md](TRANSLATION_STATUS.md).

Last changed 2026-12-26.

## The short version

- **No person has checked any language from start to end.** Every translation was written by a machine.
- English is the source. On 2026-12-26 the English lists hold 41,072 page texts and 17,801 server texts. A page text is part of a screen. A server text is a sentence from the computer behind the screen, for example an error reply.
- 75 other languages are enabled in the language menu. 41 of them were translated in full in December 2026 by Claude models. The other 34 hold machine text of September 2026. Newer texts show in English there.
- Programs check each text for form: gaps for names and numbers, plural forms, codes, formatting. They do not check meaning. A sentence can pass every check and still be wrong.
- People who read a language can judge and correct texts on the translation board of the app. A correction is recorded. It does not change the screen until a maintainer writes it into the language file.

## 1. How a text becomes translatable

**Lists of texts.** A page asks for a text by its key: `t('<namespace>.<key>', 'English default')`. The English texts are in JSON files under `resources/js/i18n/locales/en/`. `scripts/i18n/extract.mjs` reads the pages and writes such files. Server text uses the function `__('English line')` of Laravel, the server framework. The command `php artisan i18n:lang-flatten` collects these lines into `lang/en.json`. Tests look for text that is on a page and in no list (`tests/js/i18nRawScan.test.mjs`, `tests/js/i18nScriptText.test.mjs`).

**The list of languages.** `scripts/i18n/languages.py` is the only source. For each language it holds the code, the name, the own name, the script, the direction and the plural rule. It writes `config/locales.php` and `resources/js/i18n/locales.generated.js`. Do not edit these two files by hand.

**The language of a person.** The menu in the header and the page "My record" set the same choice. Numbers, dates and lists follow it (`useLocaleFormat`). The page also turns around for languages that are written from right to left: Arabic, Hebrew, Pashto, Persian and Urdu.

**A missing translation shows in English.** `scripts/i18n/awaiting.mjs` writes the list of texts that wait for a translation: `resources/js/i18n/awaiting_translation.json`.

## 2. How the translations were made

**Fixed words.** Two kinds of files keep the words the same on every page:

- `resources/js/i18n/glossary/term-base.json` holds 117 terms with their meaning, for example quorum, ballot and residency. 52 of them have a fixed word in all 75 languages. The other 65 have no fixed word in this file yet.
- `resources/js/i18n/glossary/usage/<code>.json` is the word list of one language. It holds the form of address and the fixed words of the app. There is one for each of the 75 languages. A model made these lists before the translation of the language.

A wrong word in these files repeats in many texts. A reader of the language helps most when they check these words first. `resources/js/i18n/glossary/notes.json` holds notes on the meaning of difficult English texts.

**The two runs.**

| Run | Languages | Model | Way |
|---|---|---|---|
| September 2026 | 75 | Gemma 4 (31B), an open model | `scripts/i18n/translate_catalog.py` |
| December 2026 | 41 | Claude models, see the [status page](TRANSLATION_STATUS.md) | `scripts/i18n/plan_run.py` |

In 37 of the 41 languages the December run kept about 11,000 to 12,400 texts of September. In Spanish, Portuguese, French and Italian it replaced them.

**The September way.** The tool sends texts to a model in groups. It hides gaps and codes behind marks such as `[1]`, so the model cannot damage them, and puts them back later.

**The December way.** `plan_run.py` writes work files. Model agents read them and write answer files. The tool then checks each answer and writes the good ones into the language files. A refused text goes back to the translator with the reason. The steps, the rule for the choice of the model and all commands are in [TRANSLATION_RUN.md](../operations/TRANSLATION_RUN.md).

**What is recorded.** `resources/js/i18n/meta/<code>/` says for each text that a machine made it and names the tool and the model. The model name in it is the name the tool was given. For batch 4 of December it names Claude Opus, but the commit of that batch says that Claude Sonnet wrote the texts.

## 3. What the programs check

`scripts/i18n/check.mjs` reads the finished files of all languages. A fault makes the program fail.

| Check | What is a fault |
|---|---|
| Coverage | A text is missing, or a translation has no English text any more |
| Placeholders | A gap such as `{name}` or `:name` is lost, changed or added |
| Codes | A form number or a reference such as `Art. II §2` differs from the English |
| Format | The page cannot read the text, or the text is empty |
| Plural forms | A plural has fewer forms than the language needs |
| Formatting marks | An HTML tag is lost, changed or added |
| Control characters | The text holds an invisible control character that the English does not have |
| List of languages | The server list and the page list differ |

It also gives warnings that are not faults: a text that is the same as the English, and a fixed term that was not found.

`plan_run.py` makes similar checks before it writes a text (`qa()` in `translate_catalog.py`, with `text_checks.py`). It also refuses a text that is far too short, far too long, or too long for a button. The full list is in section 10 of [TRANSLATION_RUN.md](../operations/TRANSLATION_RUN.md).

No check in these tools tests the writing system of a text. A letter of a wrong script can pass.

On 2026-12-26 the 41 languages had no fault except in the texts of the USB installer that were new on that day. The 34 other languages have open faults: missing texts, and plural forms that are missing in older texts.

## 4. The reading checks

A reading check looks at meaning. A second model reads a sample and names the faults. Two such checks exist. A person did neither of them.

**September 2026.** Claude Opus 4.8 read a sample of the September texts:

- 100 texts in 9 languages, and 60 texts in Chinese.
- About 30 texts in 20 languages.
- About 10 texts in 45 languages.

For the first two groups a second reader tested each finding. The result is a letter from A to C. It is in [the report](../audits/2026-09-16/L10N_SPOTCHECK.md). The letters describe the September texts only. They say nothing about the texts of December.

**December 2026.** A model read the same 80 texts in 18 languages and gave each language a number. The numbers and their limits are on the [status page](TRANSLATION_STATUS.md).

A grade comes from a small sample. It is an estimate for the language and not a promise.

## 5. How people correct a text

The translation board is at `/system/translations`. The review page of a language is at `/system/translations/review/<code>`. You must be signed in. A person can judge a language when they use the app in it or name it on their record. The operator, the person who runs the computer, always can.

- The page shows the English beside the translation. A reader accepts it, writes a better text, or marks it as wrong.
- A text counts as verified when three readers agree. When the English changes, the earlier judgements no longer count.
- The judgement is stored in the database of that computer. No code of the app writes the better text into the language file. A maintainer must do this.
- The board covers the page texts. Server texts are not on it.

The operator can also export a language as a zip file, have it translated elsewhere, and import it again. The import has its own copy of the checks. It does not have the checks that were added in December 2026.

Developers and readers can also change a language file and propose the change on GitHub. The status page explains how.

## 6. Accessibility

Accessibility has its own page: [ACCESSIBILITY.md](../ACCESSIBILITY.md). It says what was tested, the results and the known gaps.

## 7. What "checked by a machine" means here

The programs find the faults that programs are good at: a missing text, a broken gap, a lost plural form. They do not find a sentence that reads well and is wrong. Only a person who reads the language can settle that. If you read one of these languages, your help counts there.
