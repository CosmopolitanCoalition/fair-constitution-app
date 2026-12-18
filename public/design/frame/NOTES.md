# One frame for every screen: notes for the builder

Mockup: `public/design/frame/index.html` (one static file, no network). Press R for the reviewer bar.
Facts about today's screens come from the 2026-12-18 code audit. Sample people and places are invented.

## Navigation model

- One navigation component: **spaces and their pages**. No second bar, no Menu flyout, no screen bar.
- Five spaces: Me, Household, Organizations, Community, This box (owner only).
- Each space has one home and a short list of pages. Me home is where a person starts.
- The header always shows the space (mark and name), the page name, the assistant, Accounts and keys, and the person (name and picture). It never shows a civic role.
- Civic roles appear in Community under "Your offices", each with its tasks.
- Accounts and keys is one page. Every space has it as a page, pre-filtered to that space's owner. The header key button opens it in one step from any page.
- Settings is one page in groups with a search. "Box settings" opens the same page at the This box group.
- One notice slot under the header. One notice at a time.
- Back: the header back button goes to the space home. On a TV, Backspace or Escape goes back.

## Screen classes

| Class | Size | Navigation | Rules |
|---|---|---|---|
| Small touch | 1024 x 600 | Bottom bar of five spaces | Targets 3 rem (48 px). Tap the current space again for a sheet with its pages. Slim header. |
| Phone upright | 390 x 844 | Bottom bar, short names | One column. Avatar only in the header. Tables become stacked rows. |
| Monitor | 1920 x 1080 | Side rail | Rail lists the five spaces. The current space opens its pages under it. Cards in a grid; wide cards span two columns. |
| TV | 3 metres | Focus row of spaces under the header | Scale 1.5. Three cards per row. Lists show at most three rows. Cards marked "skip on TV" are hidden. Arrows move focus to the nearest item in that direction; Enter activates; a thick gold focus ring. |

Detection in the mockup follows `resources/js/lib/deviceMode.js`, plus: under 900 px wide, or under 560 px high, uses the bar.
The mockup sizes everything from one base (`--base` = 16 px x screen scale x text size). The product does the same with `--ui-scale` on the root.

## Colours and text

- Token values are copied from `resources/css/cga/tokens.css` and `theme-light.css`. Purple and gold stay.
- Themes: dark, light, colour-blind safe dark and light (status colours move to the Wong blue, orange and vermilion), high contrast.
- Text size: small, normal, large, largest (0.9, 1, 1.15, 1.3).
- Status never uses colour alone: every chip has an icon and a word.
- Each space has a mark colour with a white sign (each above 3:1). The name always goes with it.
- `prefers-reduced-motion`: no pulse, spin, typing or countdown. The confirmation card then stays until closed.

## Components

| Component | What it is | Existing shared component to build from |
|---|---|---|
| Frame | Header, space navigation, notice slot, main, assistant presence | `Layouts/AppShellV2.vue` (replaces its header chip, `MenuNav`, `CmdBar`, `JarvisBar`, `TabGroupBar`, the six banners) |
| Space switcher | The one navigation: rail, bar or focus row, same entries | `Components/ShellV2/MenuNav.vue` + `Layouts/shellMenu.js`; entries from `registry/surfaces.js` regrouped by space |
| Page header | Eyebrow with space dot, one h1, intro, actions | `Components/Surface/PageScaffold.vue` |
| Card | Titled section with a space mark and an Open link | `Components/Surface/FormCard.vue` styling; no plain card exists yet |
| List row | Lead mark or avatar, title, sub line, end chip or button | `Components/Ui/DataTable.vue` rows; settings list rows in `SettingsNav.vue` |
| Status chip | Icon and word in four tones | `Components/Ui/StatusBadge.vue` (retire page-own `pill` and `badge` classes) |
| Timeline | Done, now, later steps | One of `Ui/StateStrip.vue`, `Ui/Stepper.vue`, `Ui/LifecycleTracker.vue`, `Judiciary/CaseLifecycle.vue`, `Electoral/PhaseBanner.vue`, `Legislature/AgendaStrip.vue`; keep one |
| Empty state | Mark, one-line title, one sentence, optional action | None exists; new shared component |
| Form step | One question per screen with Skip and a step count | `Pages/Node/AssistantStart.vue` get-to-know flow; `Pages/Personal/ServiceSetup.vue` recipes |
| Stage card | Setup stage with progress bar, Continue, steps on demand | Replaces the list in `Components/Setup/FinishCard.vue` |
| Owner tag | Mark and owner name on every account row | Owner types from `app/Services/Credentials/AssetOwners.php` |
| Assistant presence | Header mark with states; bubble with words | `Components/Jarvis/JarvisOverlay.vue`, `VoiceLoopChip.vue`, `Node/AssistantDrawer.vue` (one state machine) |
| Confirmation card | What was made, Open, Undo, closes after 12 s | New; needs the tool `result` block named in audit 5 section 3 |
| Sheet | Page list of a space on bar and TV classes | None; new |
| Filter chips | Owner filter on Accounts and keys | None; new |

## Assistant states

Ready, Listening (live words), Got it (writing down your words), Thinking, Speaking, then the card.
"Got it" is the state the voice loop lacks today (audit 5 section 2). Each state has its own mark, word and colour.

## What I could not settle in a mockup

- Where the four menus' 150 pages land inside the five spaces needs a page-by-page sort of `surfaces.js`.
- Car stays its own four-page shell; it is not drawn here.
