# Accessibility

Accessibility means that people can use the software whatever their sight, hearing, movement, speech or way of thinking.
This page says what we test, how we test it, what the results were, and what is still open.

**The short answer**

- The target is [WCAG 2.2](https://www.w3.org/TR/WCAG22/), level AA. WCAG is the international guideline for accessible web pages.
- Programs did the testing. The records show no test by a person with a disability.
- We do not claim that the software conforms to WCAG or to any law. No outside party has checked it.
- This is an early version. Do not use it for real elections or real decisions.

## The standards

WCAG has three levels: A, AA and AAA. AA is the level that many laws ask for.

| Standard | What the records show |
|---|---|
| WCAG 2.1, levels A and AA | The rules of the test in September 2026. Programs tested every page that they could open. |
| WCAG 2.2, levels A and AA | The rules of the present test, since December 2026. The new and changed pages were tested. |
| EN 301 549, the European standard | The accessibility page in the software shows this name. No test here checks this standard. |

A program finds only some barriers. A page with no fault in these tests can still have one.

## What is built in

**Keyboard**

- On pages with the normal menu, the first link skips to the content.
- A visible mark shows which control is active.
- In television mode, the arrow keys move between controls. You can type text with a keyboard on the screen.

**Sight**

- You can choose light or dark colors, high contrast, one of four color schemes, and one of three text sizes. The largest is 1.3 times the normal size.
- The software also follows the contrast setting of your device.
- Hidden labels and messages give a screen reader the information that others see. A screen reader is a program that reads the screen aloud.

**Movement on the screen**

- If your device asks for less motion, the shared style rules cut animations to almost nothing.

**Hearing**

- The video player can show captions, when a video has a caption file.
- Calls and civic rooms can show live captions. The computer that runs the software (the node) needs a working speech service for this.

**Voice**

- The software can act on spoken words that name a button, a link or a field.
- It does not read or fill in passwords and keys by voice.
- A ballot is protected from the general page commands. A separate voice guide can rank candidates, read your ballot back and cast it.
- An action that files something needs your approval first.
- Voice use needs a microphone and a speech service.

**Languages**

- The software lists 76 languages. Five run from right to left: Arabic, Persian, Hebrew, Pashto and Urdu.
- Most translations are made by machine. See [the translation status](i18n/TRANSLATION_STATUS.md).

## What the programs test

The main test is called the sweep. It opens pages in a real browser and changes nothing. It checks these points:

1. **WCAG rules.** The tool axe-core checks each page against its rules for WCAG 2.0, 2.1 and 2.2, levels A and AA. It also checks headings and page regions.
2. **Keyboard.** The test presses the Tab key through the page. It looks for controls that it cannot reach, controls with no name, a missing focus mark, a covered control, and places where the keyboard gets stuck.
3. **Small screens.** The page must fit a width of 320 pixels with no sideways scrolling.
4. **Looks.** It checks the colors in light, dark and high contrast. It checks the layout with the largest text.
5. **Languages.** Test languages with long words, wide letters and right-to-left text show cut text and untranslated text. Some pages also run in Arabic, German and Chinese.
6. **Television and car screens.** The test can open a page at these two sizes.

Other tests read the source code. One looks for controls with no name in every screen file. Its list of known faults is empty.
Another measures the main text and background colors of the light and dark themes. It asks for a contrast of 7 to 1 for body text and 4.5 to 1 for secondary text. A run on 26 December 2026 found no color pair below its limit.

## Results

**September 2026.** Programs tested the pages against WCAG 2.1 A and AA at two widths, 1280 and 375 pixels. The keyboard test made at most 45 steps on a page. A page with more controls was not tested to its end.

- As a visitor with no account: 55 of 55 pages passed.
- As a signed-in person: 152 of 152 addresses passed.
- 12 types of page were not tested, because no record existed to open them. Examples are a court case and a petition.

Faults found on the way were repaired before the final count. The sources are the [final list](audits/2026-09-15/A11Y_FINAL_TALLY.txt), the [page list](audits/2026-09-15/A11Y_ROSTER.md) and the [report of the first day](audits/2026-09-14/A11Y_SWEEP_HOST.md).

**December 2026.** Many pages were added after September. The stricter sweep ran on 24 new and 32 changed page routes.

- The work record says that no open fault is left on the new pages.
- The repaired pages were checked in a local copy. The record says that they had not yet been seen on a running installation.
- This work is still open. The older pages were not all tested against WCAG 2.2.
- The September result does not cover the software as it is today.

## Known gaps

**Not tested by people**

- No test with a person who uses a screen reader, a switch or voice control is on record.
- In September 2026 the project decided to do no manual screen reader review in that round. That review is still missing.
- No test with a real television or a real car screen is on record for the December work.

**Not fully tested by programs**

- The present page list has 354 page routes. 64 of them have no address to open. In most cases, no suitable record was found.
- The older pages were not tested in the television and car views.
- These tests do not start automatically when the code on GitHub changes. A developer must start them.


**Known limits**

- Live captions come late. In a test on 22 December 2026, the delay was about 9 to 20 seconds.
- Machine-made captions and translations can be wrong. The status list shows no language that a native reader has approved.
- We found no audio description and no sign language in the video player.
- You must sign in to send a report from inside the software. A person who cannot sign in can use GitHub.

## Report a barrier

A barrier is a fault, even when every test passes. You do not need to know the technical words.

**Inside the software**

1. Open the page "Accessibility" (`/system/accessibility`) or the page `/support/report`.
2. Sign in.
3. Choose "Accessibility barrier" and describe the problem.

The report goes to the people who run that installation. It does not go to GitHub by itself.
The report page can also have a button that prepares a GitHub issue. That button needs no sign-in to the software, but it needs a GitHub account.

**On GitHub**

1. Open [the issue page of the project](https://github.com/CosmopolitanCoalition/fair-constitution-app/issues). You need a GitHub account.
2. Write a new issue with the word "accessibility" in the title.

An issue on GitHub is public. Do not write private or health information in it.

It helps to name the page, what you tried to do, what happened, and your device and browser.
You can also name the aid that you use, if you want to. We promise no time for an answer.

## For developers

| Part | Place |
|---|---|
| The sweep and its options | [`tests/browser/sweep/sweep.mjs`](../tests/browser/sweep/sweep.mjs) |
| The checks | [`tests/browser/sweep/checks.mjs`](../tests/browser/sweep/checks.mjs) |
| The page list | [`tests/browser/roster/page-list.json`](../tests/browser/roster/page-list.json) |
| Names of controls in the source | [`tests/js/a11yStaticScan.test.mjs`](../tests/js/a11yStaticScan.test.mjs) |
| Theme colors | [`scripts/style/theme-contrast.mjs`](../scripts/style/theme-contrast.mjs) |

The head of the sweep file explains how to start it. The open work is row W-1110 in [`work.json`](plans/ui/tools/work.json).
