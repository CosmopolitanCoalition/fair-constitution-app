# Translation status

**No person has checked any language from start to end. Every translation in this software was written by a machine.** Expect faults. If a text matters to you, compare it with the English.

This page shows the state on 2026-12-26. The software is an early version. Do not use it for real elections or real decisions.

## Summary

- The software lists 76 languages. English is the source: a text is written in English first and then translated.
- **41 languages are translated.** The run that finished them was in December 2026. When it ended, no text was missing. Since then the USB installer got 5 new texts. These 5 texts show in English for now.
- **34 languages have older machine text.** It is from September 2026. About 23 of each 100 texts exist in these languages. The other texts are newer and show in English. A page in one of these languages is therefore often a mix of two languages.
- All 76 languages can be selected in the software. The language menu does not mean that a language is complete.

English has 41,072 page texts and 17,801 server texts. A page text is part of a screen. A server text is a sentence that the computer behind the screen sends, for example an error message.

## Who made the translations

A language model wrote them. A language model is a computer program that writes text.

| Run | Languages | Model |
|---|---|---|
| December 2026, batch 0 | 4: Spanish, Portuguese, French, Italian | Claude. The records in the repository name Claude Sonnet for almost all texts, and Claude Opus for a few hundred texts or fewer in each language. |
| December 2026, batches 1 to 3 | 27 | Claude Opus |
| December 2026, batch 4 | 10: Ukrainian, Uzbek, Malayalam, Sundanese, Azerbaijani, Nepali, Dutch, Zulu, Romanian, Somali | Claude Sonnet. Claude Opus made the word lists. |
| September 2026 | all 75 | An open model, Gemma 4, for almost all texts. The records name Claude for up to about 80 texts in each language. They name another open model, NLLB, for about 500 texts in Arabic, Chinese and Hindi. |

Each language has a word list. It gives one fixed word for each important word of the software, and it sets the polite form of address. For the translated languages the list was made before the translation.

**The older texts are weaker.** In 37 of the 41 translated languages (batches 1 to 4), about 11,000 to 12,400 texts are still from September 2026. The December run wrote about 46,000 to 47,600 texts in each of these languages. In Spanish, Portuguese, French and Italian the December run also replaced the older texts.

## What the machine checked

A program (`scripts/i18n/check.mjs`) reads every text of every language. It checks these points:

- **Coverage.** Each English text has a translation.
- **Placeholders.** A placeholder is a gap that the software fills, for example with a name or a number. No gap may be lost.
- **Plural forms.** Languages have different numbers of forms for "one", "two" and "many". Each needed form must be there.
- **Codes.** Form numbers and references to articles of the constitution must be the same as in English.
- **Format.** The software can read the text, the text is not empty, and formatting marks are not lost.

The tool that takes in new translations (`scripts/i18n/plan_run.py`) makes similar checks before it writes a text. It also refuses a text that is far too short or far too long.

On 2026-12-26 the program found faults in the 41 translated languages only in the texts of the USB installer. In each language 5 new texts are missing, and 4 old texts remain that English no longer has.

In the 34 other languages it reports the missing texts. In 32 of them it also reports 142 to 144 plural texts with too few forms. Khmer and Lao do not have this fault. Most of the 34 languages also have a few other faults, for example a lost formatting mark. No language has more than 9 of these.

These checks do not understand meaning. A sentence can pass every check and still be wrong. The program also does not check that a text uses the correct writing system. Letters of a wrong script were found and repaired in some older texts during the December run.

## The spot check of 2026-12-26

A second language model read 80 texts in each of 18 languages. It gave each language a number as a grade. A higher number is better. The result file does not say what the highest possible grade is. A person did not do this check.

| Group | Languages | Texts read | Serious faults | Minor faults |
|---|---|---|---|---|
| Batch 4 | 10 | 800 | 58 | 151 |
| Batches 1 to 3 | 8 | 640 | 28 | 80 |

A serious fault can mislead a reader. A minor fault is awkward or not exact.

The table above was counted from the result file of the check. The project also counted the faults by the age of the text. Those shares are below. The result file does not hold them, so they could not be counted again for this page.

| Texts | Serious | Minor |
|---|---|---|
| New texts by Claude Sonnet (batch 4) | 1.3 percent | 16 percent |
| New texts by Claude Opus (batches 1 to 3) | 0.8 percent | 8 percent |
| Older texts in the batch 4 languages | 27 percent | not given |
| Older texts in the 8 other languages | 16 percent | not given |

Zulu has the lowest grade: 11 of the 80 texts had a serious fault.

80 texts are a small sample. The grade is an estimate. It is not a promise for the whole language. The other languages were not in this check.

An earlier check in September 2026 gave the letters A, B and C. It read 10 to 100 texts of each language. Most of today's texts did not exist then. Its letters are therefore not in the table below. You find them in [the report of that check](../audits/2026-09-16/L10N_SPOTCHECK.md).

## All 76 languages

- **Translated**: the December run is complete for this language.
- **Older machine text, newer texts in English**: only the September texts exist.
- **Yes, faults open** in the column "Machine checked": the program read the language and reports missing texts. In most of these languages it also reports missing plural forms and a few other faults.

| Language | Own name | Code | State | Run | Machine checked | Spot check grade | Checked by a person |
|---|---|---|---|---|---|---|---|
| Afrikaans | Afrikaans | af | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Albanian | Shqip | sq | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Amharic | አማርኛ | am | translated | December 2026, batch 3 | yes | none | no |
| Arabic | العربية | ar | translated | December 2026, batch 1 | yes | none | no |
| Armenian | Հայերեն | hy | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Azerbaijani | Azərbaycan | az | translated | December 2026, batch 4 | yes | 7 | no |
| Basque | Euskara | eu | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Bengali | বাংলা | bn | translated | December 2026, batch 1 | yes | none | no |
| Bosnian | Bosanski | bs | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Bulgarian | Български | bg | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Burmese | မြန်မာ | my | translated | December 2026, batch 3 | yes | none | no |
| Catalan | Català | ca | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Chinese (Simplified) | 中文（简体） | zh-Hans | translated | December 2026, batch 1 | yes | none | no |
| Croatian | Hrvatski | hr | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Czech | Čeština | cs | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Danish | Dansk | da | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Dutch | Nederlands | nl | translated | December 2026, batch 4 | yes | 7 | no |
| English | English | en | source language | none, written in English | yes | none | not a translation |
| Estonian | Eesti | et | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Filipino | Filipino | fil | translated | December 2026, batch 2 | yes | none | no |
| Finnish | Suomi | fi | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| French | Français | fr | translated | December 2026, batch 0 | yes | none | no |
| Galician | Galego | gl | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Georgian | ქართული | ka | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| German | Deutsch | de | translated | December 2026, batch 2 | yes | 8 | no |
| Greek | Ελληνικά | el | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Gujarati | ગુજરાતી | gu | translated | December 2026, batch 3 | yes | none | no |
| Hebrew | עברית | he | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Hindi | हिन्दी | hi | translated | December 2026, batch 1 | yes | 8 | no |
| Hungarian | Magyar | hu | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Icelandic | Íslenska | is | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Indonesian | Bahasa Indonesia | id | translated | December 2026, batch 1 | yes | 8 | no |
| Irish | Gaeilge | ga | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Italian | Italiano | it | translated | December 2026, batch 0 | yes | none | no |
| Japanese | 日本語 | ja | translated | December 2026, batch 2 | yes | none | no |
| Javanese | Basa Jawa | jv | translated | December 2026, batch 3 | yes | none | no |
| Kannada | ಕನ್ನಡ | kn | translated | December 2026, batch 3 | yes | 8 | no |
| Kazakh | Қазақша | kk | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Khmer | ភាសាខ្មែរ | km | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Korean | 한국어 | ko | translated | December 2026, batch 2 | yes | none | no |
| Lao | ລາວ | lo | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Latvian | Latviešu | lv | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Lithuanian | Lietuvių | lt | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Macedonian | Македонски | mk | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Malay | Bahasa Melayu | ms | translated | December 2026, batch 3 | yes | 7 | no |
| Malayalam | മലയാളം | ml | translated | December 2026, batch 4 | yes | 7 | no |
| Maltese | Malti | mt | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Marathi | मराठी | mr | translated | December 2026, batch 2 | yes | none | no |
| Mongolian | Монгол | mn | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Nepali | नेपाली | ne | translated | December 2026, batch 4 | yes | 7 | no |
| Norwegian | Norsk | no | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Pashto | پښتو | ps | translated | December 2026, batch 3 | yes | none | no |
| Persian | فارسی | fa | translated | December 2026, batch 2 | yes | none | no |
| Polish | Polski | pl | translated | December 2026, batch 3 | yes | 8 | no |
| Portuguese | Português | pt | translated | December 2026, batch 0 | yes | none | no |
| Romanian | Română | ro | translated | December 2026, batch 4 | yes | 6 | no |
| Russian | Русский | ru | translated | December 2026, batch 1 | yes | none | no |
| Serbian | Српски | sr | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Sinhala | සිංහල | si | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Slovak | Slovenčina | sk | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Slovenian | Slovenščina | sl | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Somali | Soomaali | so | translated | December 2026, batch 4 | yes | 6 | no |
| Spanish | Español | es | translated | December 2026, batch 0 | yes | none | no |
| Sundanese | Basa Sunda | su | translated | December 2026, batch 4 | yes | 6 | no |
| Swahili | Kiswahili | sw | translated | December 2026, batch 2 | yes | 8 | no |
| Swedish | Svenska | sv | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Tamil | தமிழ் | ta | translated | December 2026, batch 2 | yes | none | no |
| Telugu | తెలుగు | te | translated | December 2026, batch 2 | yes | none | no |
| Thai | ไทย | th | translated | December 2026, batch 3 | yes | none | no |
| Turkish | Türkçe | tr | translated | December 2026, batch 2 | yes | 8 | no |
| Ukrainian | Українська | uk | translated | December 2026, batch 4 | yes | 7 | no |
| Urdu | اردو | ur | translated | December 2026, batch 1 | yes | none | no |
| Uzbek | Oʻzbek | uz | translated | December 2026, batch 4 | yes | 7 | no |
| Vietnamese | Tiếng Việt | vi | translated | December 2026, batch 2 | yes | none | no |
| Welsh | Cymraeg | cy | older machine text, newer texts in English | September 2026 | yes, faults open | none | no |
| Zulu | isiZulu | zu | translated | December 2026, batch 4 | yes | 5 | no |

## Which parts are translated

| Part | In the 41 translated languages | In the 34 other languages |
|---|---|---|
| Pages: menus, buttons, guides, help and lessons on the screen | yes | in part, the rest is English |
| Server texts: error messages and notices | yes | about 13 of each 100, the rest is English |
| Installer: the program that sets up a computer | yes, except 5 new texts of the USB installer. A plain text screen that cannot draw the letters of a language shows English. | no, English |
| Words of the assistant: the sentences it says and the commands it understands | yes | no, English |

**Voices.** A translated sentence is not the same as a voice. The software names one computer voice (Piper) for English and for 32 other languages: Arabic, Catalan, Chinese, Czech, Danish, Dutch, Finnish, French, Georgian, German, Greek, Hungarian, Icelandic, Italian, Kazakh, Nepali, Norwegian, Persian, Polish, Portuguese, Romanian, Russian, Serbian, Slovak, Slovenian, Spanish, Swahili, Swedish, Turkish, Ukrainian, Vietnamese and Welsh. The voice service must run on the computer. It downloads the voice of a language when that voice is first used. For the other languages the voice of the web browser speaks, if the browser has one. This page does not say how well each voice sounds or how well the assistant understands each language.

**Films.** The software lists 61 films. For each film it lists captions and a sound track in 77 language versions. English is one of them, and Bengali has two. The languages of the films are counted separately from the languages of the pages. The films, the captions and the sound tracks are not in this repository. The owner of a computer must add them. They were made outside this project's translation run, and this page makes no statement about their quality.

**Texts that people write.** Messages and public records that people write in the software are not part of this page. The software has separate tools for them.

## How to correct a text

### In the software: the translation board

You need an account on a computer that runs the software.

1. Sign in.
2. Open your record (`/civic/record`). Add the language to the languages you read. You can skip this step if the software already shows in that language.
3. Open the translation board (`/system/translations`).
4. Select your language. The review page opens (`/system/translations/review/` and the language code, for example `/system/translations/review/es`).
5. Read the English and the translation. Accept the text, write a better text, or mark it as wrong.

Know these limits:

- **Your correction is saved, but it does not change the screen by itself.** A maintainer must put the better text into the language file.
- A text counts as verified when three readers of the language agree.
- The board covers the page texts. It does not cover the server texts.
- The review page shows about 50 open texts at one time. You cannot search it for one text.
- You can correct a language only if you use the software in it or name it on your record. The operator, the person who runs the computer, can correct every language.

### On GitHub

You can also change the language file and propose the change. Replace `<code>` with the code from the table.

- Page texts: `resources/js/i18n/locales/<code>/`
- Menu and frame texts: `resources/js/i18n/<code>.json`
- Server texts: `lang/<code>.json`

Change only the translation. Do not change the name on the left side. Do not change text in braces such as `{name}` or words that start with a colon such as `:name`.

Developers can check one language with `node scripts/i18n/check.mjs --locale <code>`. It needs the packages of `package.json`. After a change to `c_installer.json`, run `node scripts/i18n/installer_text.mjs`.

The languages where a reader helps most are those with a low grade, and the 34 languages with older text.

## Where the numbers come from

- The list of languages: [`config/locales.php`](../../config/locales.php).
- Coverage: `resources/js/i18n/coverage.json`, written by `scripts/i18n/check.mjs`. The file of 2026-12-26 is a little older than the 5 new installer texts.
- Texts that wait for a translation: `resources/js/i18n/awaiting_translation.json`, written by `scripts/i18n/awaiting.mjs`.
- Which model wrote a text: the files in `resources/js/i18n/meta/<code>/`. For batch 4 these files name Claude Opus. The commit of that batch says Claude Sonnet, and this page follows the commit.
- The spot check: its working files are not in the repository. The numbers above were copied from them.

This page was written by hand on 2026-12-26. The script `scripts/i18n/status_table.py` writes a page with the same file name in an older layout, with the letters of September. Do not run it before it is changed, because it replaces this page.

How the translation works: [METHODS.md](METHODS.md). The commands of a run: [TRANSLATION_RUN.md](../operations/TRANSLATION_RUN.md).
