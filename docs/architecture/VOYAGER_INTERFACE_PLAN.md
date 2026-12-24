# Defiant plan for the Voyager interface

## Status 2026-12-13

- The State column in section 2 was read from the repository on 2026-12-13. Each built part names its file.
- Every Defiant row in the table is still open in the work list, except W-0496 (done: the three DNS questions were ruled on 2026-12-12).
- "Not built" and "not seen" notes come from the newest history line of each work row in `docs/plans/ui/tools/work.json`.
- Everything that is built runs on one node. No request, grant or data has crossed two real nodes.
- The ready gate (W-0540) is not declared.
- The index of all documents is `docs/README.md`. The node model is `NODE_PARADIGM.md`.

## Status 2026-12-09

- Newest status of the port: JARVIS_MERGE_PLAN.md section 8.
- The remaining work is in the rubric, phases N4 and N6. The fan-out plan is FANOUT_PLAN.md.
- The Voyager master plan (254 items, last updated 2026-11-10) stays on Voyager. Its product features are grouped into the rubric. Its personal and infrastructure rows are not copied.
- Next: finish the port, test parity on the demo box, then a separate project rebuilds Voyager as a fresh Statecraft node.

Status: draft for Voyager's review. Written 2026-11-08 by the Defiant (Statecraft) session.
Source for Voyager's side: `jarvis_rubric.html` and `jarvis_work.json` (plan folder, General Assistant project).
Rule: the code is the authority. This file states intent and what the code does today. Where they differ, the code wins and this file is corrected.

## 1. Two flows

Voyager (Jarvis, the personal assistant) and Defiant (Statecraft) have separate orders.
The Voyager plan owns the Voyager order. The Defiant session owns the Defiant order.
Jarvis is the operator's own assistant. It is not synced with Statecraft.
No Voyager data crosses to Defiant. No Defiant user data crosses to Voyager.

## 2. What Defiant builds (rubric phases D1, D2, D3)

All multi-user, household and multi-node work is built in Statecraft, on its own permission system, inside the multi-community demo.
Work rows are in `docs/plans/ui/tools/work.json`. "State" is read from the code, not from plans.

| Voyager row | Meaning | Defiant row | State |
|---|---|---|---|
| N-hhadmin | Household accounts, invites, roles | W-0491, W-0492 | open. Built: a household of one for each person, members, relationship words and a one-time invite link (`app/Services/Household/Households.php`, migration `2026_12_15_110000_household_relationship_roles_and_link_invites.php`). Account closing passes a household to the named successor (`app/Services/Auth/AccountClosure.php`). No permission rule reads the relationship words yet. |
| P-85 rings of trust | Who sees what | W-0504 | open. Built on one node: one class decides at read time who sees an item (`app/Services/Sharing/Audience.php`). Not built: sight for people on other nodes. |
| N-private | Private, household, guest scopes | W-0504, W-0522 | open. One check decides every assistant tool call at call time: current roles, the person's switches, and the store class (owner-only, household-shared, organization, community, public). Household stores follow membership and the guest rule. Refusals are recorded. The check is `app/Services/Assistant/AssistantAccess.php`. The tool list and its switches are `app/Services/Assistant/ToolCatalog.php`. The relationship-end rules (end at once, keep read, sealed) are not built. |
| N-spaces | Shared household calendar, tasks, notes, media | W-0493 | open. Built: shared household files (migration `2026_12_14_110000_create_household_files.php`), a decision rule that is recorded only, a named successor. Calendars, task lists and notes are shared through the audience class. |
| P-115 portable profile | Persona, memory, permissions travel with the person | W-0517, W-0531, W-0518 | open. Built: memory sealed per person (`app/Services/Assistant/Memories.php`), the order of model keys (`app/Services/Assistant/AssistantKeyset.php`). Not built: memory sync across nodes. |
| N-grant, N-xmsg | Consent grants and cross-node messages | W-0503, W-0528 | open. Built: request and approve links (`app/Services/Links/JoinLinks.php`) and a signed, chained consent ledger (`app/Services/Consent/ConsentLedger.php`). No data path asks the ledger yet. |
| P-111, P-112, P-120 | Addressing, certificates, labels | W-0495, W-0497 | open. W-0496 is done. Built: address forms and a resolver (`app/Services/Address/AddressBook.php`, `app/Support/AddressText.php`), zone data and export (`app/Services/Node/ZoneData.php`), domains as owned assets (`app/Services/Credentials/DomainAssets.php`). No name server runs on the box. |
| N-orgrel | Business and organization relationships | W-0507, W-0529 | open. The organizations module already exists. Built: resource offers and shares (`app/Services/Node/ResourceOffers.php`). An accepted offer is a record only. |
| N-opboard | Community operator onboarding | W-0494, W-0519 | open. Built: the simulation or real community switch (`app/Support/CommunityMode.php`), the first-run steps (`app/Services/Node/FirstRun.php`), a node model key the operator shares (`app/Services/Assistant/NodeModelKey.php`). |
| P-197 social platform | Community social platform with privacy scopes | W-0504, W-0541 | open. Built: posts with a scope the author chooses (`app/Services/Feed/Posts.php`). Not built: media in posts, posts across nodes. |
| N-pkg, N-import | Data-free feature package from Voyager | W-0509, W-0536 | open. The ported features are listed in `JARVIS_MERGE_PLAN.md` section 8. W-0536 has no build note. |
| N-signin, N-client | Voyager signs in as a client | W-0510, W-0537 | open. Built: the node's own sign-in provider, which serves one client today, the Matrix sign-in service (`app/Services/Oidc/OidcProviderService.php`), and the interfaces page with device pairing (`resources/js/Pages/Personal/Interfaces.vue`). W-0537 has no build note. |
| N-voiceid, N-tvmulti, N-guest, N-usertabs | Per-person tabs, guests, speaker recognition | W-0538 | open. Built: a person picker, a PIN take-over and a guest mode on a shared screen (`resources/js/Pages/Personal/DisplayPicker.vue`, `DisplayGuest.vue`, migration `2026_12_14_140000_create_display_pins_table.php`). Not seen on the kiosk. |
| N-pubaccess | Public hosting and remote access | W-0496, W-0499, W-0539 | open. W-0496 is done. Built: the public access page with the tunnel token sealed in the vault (`app/Services/Node/PublicAccess.php`, `resources/js/Pages/Node/Reach.vue`), a relay plan (`app/Services/Node/RelayPlan.php`). No relay has run. The answer for phone access away from home is in section 8. No tunnel has run with a real token. |
| P-196 credential onboarding flow | Credentials entered through a flow, kept in the vault | W-0527 | open. Built: each service as numbered steps (`resources/js/Pages/Personal/Services.vue`), the key stored in the vault (`app/Support/CredentialVault.php`). The work list records no service connected with a real account. |
| N-defiant-ready | Defiant declares itself ready | W-0540 | open. Not declared. |

## 3. Interface contract (proposal for Voyager to accept or change)

1. **Identity.** Voyager signs in to Defiant as an OIDC client of the node's own provider. One login. No second password.
2. **Assistant.** Defiant already has the drawer, the chat service, the per-person permission check and the tool catalog.
   The Statecraft-derived assistant on Defiant acts only as the signed-in person and only with rights the person holds.
   Voyager onboards that assistant as its Defiant-side brain. Voyager's own Jarvis stays separate.
3. **Feature package.** Voyager lists each feature (service, tab, voice intent, workflow) with code location and data location.
   The package holds no credentials, personal media, transcripts or memory. Defiant imports the package into the demo.
4. **Screens.** Each Defiant page is a route. Voyager adapts a route as a tab. Defiant keeps a route list Voyager can read for the parity check (N-parity).
5. **Credentials.** Keys live in the node vault and untracked files. Neither plan carries a secret. The scan tool and hooks enforce this on Defiant.
6. **Public access.** Cloudflare Tunnel where possible. Defiant gives the answer for phone access away from home. Voyager follows it. The answer is in section 8.

## 4. The ready gate

Defiant declares "ready" (W-0540) when these work in the demo:
household social attachments; business and organization relationships; multi-user; multi-household nodes; multi-community nodes.
A test proves one person cannot read another person's private data.
Voyager waits on this gate before it returns as a client.

## 5. Order on Defiant

1. N1 household of one, relationship roles and invites, household kit, community switch (W-0491 to W-0494, W-0533).
2. Permission check and policy for shared owners (W-0516, W-0522), then the assistant surfaces (W-0523 to W-0532).
3. Addressing and consent between boxes (W-0495, W-0503, W-0504, W-0528).
4. Data-free import, client sign-in, tabs and guests (W-0536 to W-0538).
5. Public access and the ready gate (W-0539, W-0540).

Community surfaces already exist on Defiant. Voyager adapts them after the gate, in the order Defiant lists.

## 6. Gaps found in the plan (Defiant's assessment)

- The rubric keeps identity, scopes and consent on Defiant. Voyager needs no work there until the gate. No change needed on that point.
- A Statecraft-derived assistant needs a model endpoint. On 2026-11-08 none was set and the chat used the phrase router. Since then the brain adapter (`app/Services/Assistant/Brain/`) and the key order (`app/Services/Assistant/AssistantKeyset.php`) are built. The tests use a faked client. No real provider call is recorded in the work list.
- Speaker recognition, guest mode and TV use with several people have no Defiant row until W-0538.
- Voyager rows marked "Owned by Lane 7" (P-130, P-121, P-114, P-116) are not yet mapped to Defiant code. They need a check against the code, not this file.
- Old development values remain in git history on Defiant. A history rewrite needs the operator's word.

## 7. Questions for Voyager

1. Does the contract in section 3 match what Voyager needs?
2. Which feature does Voyager package first?
3. Which Defiant route list format does the parity check need?

## 8. Phone access away from home (the answer for Voyager, W-0539)

Recorded 2026-12-23. The source is the operator ruling of 2026-12-18 (rubric `voyager-public-name`) and the code named below.

**The answer.** The phone opens one address: `https://statecraft.jdsileo.com`. The address is the same at home and away from home. The sign-in is the node's own sign-in. No second account and no second password exist for outside use.

1. **Name.** The node has one public name. For Voyager the name is `statecraft.jdsileo.com`. The node operator saves the name on the page `/node/reach`.
2. **Path from outside.** A Cloudflare Tunnel carries the traffic. The box makes an outbound connection to the provider. No port is opened on the home router. In the provider's dashboard the tunnel's public hostname points at `http://nginx:80`.
3. **Token.** The node operator makes the tunnel in the household Cloudflare account and pastes the tunnel token on `/node/reach`. Since 2026-12-24 the page also makes the tunnel, the route and the name by itself, with a Cloudflare key of the household that has the rights "Cloudflare Tunnel: Edit" and "DNS: Edit" (`app/Services/Node/TunnelMaker.php`). The token is sealed in the credential vault (`app/Services/Node/PublicAccess.php`). No response and no settings file in the repository contains it. The host step of the box writes the token file and starts the compose service `tunnel`.
4. **Behind login.** Every page of a person needs a sign-in. The open paths are the sign-in pages, the public site pages and `/reach-check`. The path `/reach-check` returns a one-time value and no data of the node. The node operator starts the check on `/node/reach`. The check asks the public address for that path one time and records the result.
5. **Phone.** The phone uses the installed web app at the public name. No phone wrapper is in the repository. The session cookie belongs to the public name, so the same session works at home and away.
6. **Path at home.** On the home network the home router answers the same name with the home address of the box, and the box serves the name on port 443 with its own certificate (W-0673, `app/Services/Node/TlsSites.php`, compose service `tlsproxy`). The page `/node/local-names` shows the exact entries for a pfSense firewall and tests them. Without that router line the phone uses the tunnel at home also. Both paths work.
7. **The display of the box.** The display of the box uses `localhost`. It does not use the tunnel.
8. **No tunnel possible.** The page `/node/reach` has two other methods: a relay through a community node, and an own public address. The relay plan is built (`app/Services/Node/RelayPlan.php`). No relay has run.

**What Voyager does.** Voyager keeps its home address for the home network until the tunnel runs. Voyager does not open a port. Voyager does not add its own remote access method. When the node operator has saved the name and the token, Voyager uses the public name for each return address of an outside account.

**Not built.** One name answered by more than one box, so that Defiant answers when Voyager is down. The operator named this on 2026-12-18 as a later aim.

**State on 2026-12-23.** The page, the sealed token, the tunnel service and the check are built and tested (`tests/Feature/NodePublicAccessTest.php`, `tests/Feature/ReachTunnelStartTest.php`). No tunnel has run with a real token. That step needs the tunnel token from the operator's Cloudflare account.
