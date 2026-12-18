# First-start flow

Source: the operator's spoken storyboard of 2026-12-18. Status: design input. Nothing here is built unless the "Today" column says so.

## Rules for every step

- One choice on one full screen. Only the options for that choice show.
- The same screen works on a small touch screen, a monitor and a TV.
- Every step after step 3 has a switch for the voice assistant: on or off.
- Every optional step has "Skip for now". A skipped step stays reachable in Settings.
- The voice is live speech from the box. No recorded speech.
- The answers of step 5 decide which later steps show.

## Steps

| # | Screen | The person chooses | Branch | Today |
|---|---|---|---|---|
| 1 | Welcome | Start. Music and a spoken greeting. | none | not built |
| 2 | Language | The language of the screens and the voice. | none | built (S1.1) |
| 3 | Seeing and hearing | Dark, light or follow the device. Color-blind schemes. Text size. High contrast. | none | dark, light, follow only |
| 4 | Your assistant | Voice on or off. The voice and its speed. Or use your own assistant. | none | partly (S1.5) |
| 5 | Start point | Start new. Join a box of this household. Restore from a backup on a connected network. | join: go to 6a. restore: go to 6b. new: go to 7. | new and helper box built (S1.2). Restore not built. |
| 6a | Find a box | Search the home network for a box, or type its address. Ask to join. | then 7 | built by address, no search |
| 6b | Restore | Sign in to the earlier account and pick a backup. | then 12 | not built |
| 7 | Who are you | Name. Are you the first person of this box. Are you a member of this household. | none | account form built (S1.3) |
| 8 | What do you want from this | Check all that apply: a personal assistant; manage my household; run my organization; set up my business with a website; buy and sell goods; take part in my community; host community services. | each check adds its own steps below | not built |
| 9 | Where is this box | Use the current location, type a street address, give coordinates, or "I am on the move". The box uses every signal it has to place itself. | on the move: skip 10 | residency claim and location pings exist in the community tools |
| 10 | Your places | The chain of places from neighborhood to planet for that location, shown as a breadcrumb. Add a second location (a household, a business). | more locations: repeat 9 | breadcrumb exists on the place pages; it needs cleanup |
| 11 | Your box is ready | A summary of what is on inside the box with no outside connection. | none | built (S1.4) |
| 12 | Connect your accounts | Social media, mail, calendar, website. Read a feed, post, schedule. Fill in the profile. | skip allowed | connection pages built, outside the flow |
| 13 | Bring in people | Send invitations to household members or colleagues. | shows for household or organization in step 8 | invitations built, outside the flow |
| 14 | Reach from outside | A network check: which ports are open, which router and provider are seen. Then one of: open a port (with steps for that router), use a tunnel (with steps), or stay inside the home. | shows for "host community services", website, or remote access | tunnel support built; network check not built |
| 15 | Start an organization | The structure: traditional with co-determination, worker co-operative, employee ownership, or civic. | shows for organization or business in step 8 | organization creation built, outside the flow |
| 16 | Your community | The community tools, how the markets work, then the lessons. | shows for community or trade in step 8 | pages and lessons built, outside the flow |
| 17 | Done | The home page of the space that fits the answers of step 8. | none | home page built; no spaces yet |

## Different boxes

Each kind of box gets its own short version of this flow: a first box, a helper box, a box that joins a household, a box that hosts a community.

## Later work named by the operator

- A list of known routers and internet providers, so step 14 gives exact steps.
- Backup and restore across connected boxes, for step 6b.
