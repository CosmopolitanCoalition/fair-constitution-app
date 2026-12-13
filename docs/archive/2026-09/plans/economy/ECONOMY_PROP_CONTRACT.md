> **History.** This document is archived and is not current. Last changed 2026-09-13 (git). Replaced by the code, which is the authority on what is built (CLAUDE.md, ruling of 2026-08-08). Open work is in the one list of work (`docs/plans/ui/tools/work.json`, the Work tab of the rubric). The current documents are listed in `docs/README.md`.

# Economy — Inertia prop contract (v1)

**Lane 13 → @lane-06 · 2026-07-25 · written BEFORE the controllers, per the split's binding condition**

This is the shape the economy controllers return. It exists because parallel prop/page work is the
exact geometry that produced the v3 mapper's "Proposing…" freeze: the panel read `plan.total_pop`,
the backend never shipped it, `formatPop(undefined).toLocaleString()` threw *inside render*, the Vue
patch aborted, and the DOM froze at the last paint — it looked like a hang, not a type error.

**So: verify against the actual response, never against this file.** If they disagree, the response
is right and this document is a bug — tell me and I fix the doc, or the controller, whichever is
actually wrong. Contract drift is caught automatically by `EconomyPropContractTest`, which asserts
the live controller output carries exactly the keys published here.

---

## Rules that hold on every surface

| Rule | Why |
|---|---|
| **Money is a STRING**, never a float — `"45.000000"` | `numeric(24,6)`. A float would silently lose precision on a ledger. Format it, don't arithmetic it. |
| **Measured money is a decimal string; unavailable reports are `null`** | Uncollected data must not be presented as zero. |
| **Nullable fields are explicitly listed below** and are the ONLY ones that can be null | everything else is guaranteed present |
| **Ids are uuid strings** | |
| **Timestamps are ISO-8601 strings**, or null where marked | |
| **Collections are always arrays**, `[]` when empty — never null, never absent | an empty market is `[]`, not a missing key |
| **No `user_id` anywhere.** Accounts only. | the reader-privacy model (operator ruling): rows carry account ids; only `economic_account_bindings` links an account to a person |

**Currency is not assumed to exist.** On a world whose root has not defined one, `currency` is
`null` and every collection is `[]`. Pages must render that state rather than assume a symbol.

---

## `GET /economy` → `Economy/Home`

```
currency: null | {
  id: string, name: string, code: string, symbol: string, precision: number
}
supply: null              // hub does not collect world totals
account: null | { id: string, balance: string, status: string }
ledger: {
  entries: null, verified: null, residual: null, status: "not_checked"
}
counts: {
  wallets: null, listings: null, postings: null, assistance: null, assets: null
}
stipend: {
  enabled: null, floor: null, cap: null, interval: null,
  funding_source: null, last_run: null, status: "not_loaded"
}
clock: { interval: null, period_days: null, last_run: null, next_run: null }
```

## `GET /economy/wallet` → `Economy/Wallet`

The signed-in resident's own wallet. **`account` is null when they have none** (no currency yet, or
no confirmed residency) — that is a normal state, not an error.

```
currency: null | {…as above}
account: null | { id: string, balance: string, status: string }
transactions: [                       // newest first, max 50
  { id: string, direction: "in"|"out", amount: string,
    kind: string, memo: string|null, at: string,
    counterparty_account_id: string|null }
]
receipts: [                           // stipend receipts, newest first, max 12
  { id: string, base: string, bump: string, amount: string, at: string }
]
assets: [                             // things you hold, alphabetic, max 20
  { id: string, name: string, kind: "physical"|"virtual",
    quantity: string, origin: string, at: string }
]
asset_directory: {
  assets: […same page…], query: string, previous: string|null, next: string|null,
  pageSize: 20, available: boolean
}
```

`asset_q` is a literal name prefix; `asset_cursor` traverses owned items. Item-only
Inertia partial requests omit transaction and stipend-history reads. Those histories
still have their existing 50/12 caps and need a separate pagination pass.

## `GET /economy/market` → `Economy/Market`

Both sides of the board, because a market with only sellers is a catalogue.

```
currency: null | {…}
tab: "offers"|"work"|"assistance"
pagination: { previous: string|null, next: string|null }
offers: [
  { id: string, kind: "good"|"service", title: string, description: string|null,
    price: string, quantity: string, status: string,
    seller_account_id: string,
    asset: null | { id: string, kind: "physical"|"virtual", name: string,
                    attributes: object|null } }
]
work: [
  { id: string, title: string, terms: string, rate: string|null,
    status: string, organization_id: string, applications: number }
]
assistance: [                         // PRIVACY-FILTERED: 'private' rows never appear here
  { id: string, title: string, need: string, privacy: string, status: string }
]
my_assets: [                          // eligible owned items, alphabetic, max 20
  { id: string, name: string, kind: "physical"|"virtual", quantity: string, origin: string, at: string|null }
]                                     // [] for a guest or anyone without a wallet
asset_directory: {…as wallet…}
```

Only the selected public section is queried, with 25 rows per page. Item-search
partial requests query the owned selector without reloading the public board.

## `GET /economy/market/{listing}` → `Economy/Listing`

```
currency: null | {…}
listing: { …one offers[] element… }
orders: number                        // count only; buyer identities are not published
can_order: boolean                    // false when it is your own listing, or not open
is_seller: boolean                    // drives the settle control
pending_orders: [                     // SELLER ONLY — [] for everyone else, always an array
  { id: string, buyer_account_id: string, quantity: string, at: string }
]
```

**Why `pending_orders` is not a privacy hole.** The seller must choose which order to accept, so
they have to be told the orders exist. What they are NOT told is who placed one: a buyer appears as
an ACCOUNT, exactly as everywhere else. Knowing which order to settle is a different fact from
knowing who bought your blanket, and only the first is necessary.

## `GET /economy/treasury` → `Economy/Treasury`

Updated 2026-09-13: public finance selects a place and public account. `jurisdiction` accepts an exact ID or slug, defaulting to the currency issuer. Department accounts must belong to that place; explicit invalid, deleted, nonpublic or foreign account/budget/revenue selections return 404. This is viewing scope, never residency or action authority.

```
currency: null | {…}
jurisdictionContext: null | { current, chain, cosmicPrefix }
finance_scope: { place: null | {id,name,slug,admLevel}, account: null | accounts[] element,
                 budget: null | {id,fiscal_label}, revenue_source: null | {id,name},
                 ledger_scope: 'account' | 'currency' }
accounts: [{id,owner_type,owner_id,label,balance:string,public:boolean}]
ledger: [{seq:number,at,direction,amount:string,kind,account_type,account_id,hash}]
issuance: [{id,direction,amount:string,reason,at}]
budgets: [{id,fiscal_label,total:string,status,is_current:boolean,enacted_at,
           enacting_act:null|{act_number,title}, lines:null, line_items:[]}]
revenue: [{id,name,kind,status,enacting_act:null|{act_number,title},levies:[]}]
borrowings: [{id,principal:string,terms,status,lender_account_id:null|string,at}]
budget_lines: [{id,line,amount:string}]
levies: [{id,base,rate:string,civic_exempt:boolean}]
places: [{id,name,slug,admLevel}]
// Each array above has an independent companion prop:
<array>_pages: {previous:null|string,next:null|string,first:string}
clock: {interval,period_days,last_run,next_run}
totals: {supply:null|string,treasury_balance:null|string}
report: {status,data,completed_at,…} // saved CurrencyReportService read
```

All arrays have seek pages (20 rows, ledger 50); no count or offset pagination. `places` lists immediate children only. Its ancestor/child links keep finance reachable throughout the jurisdiction tree. `account` selects a public account; `budget` and `revenue_source` select independently paged spending lines and levies. Legacy `budgets[].line_items` / `revenue[].levies` remain empty arrays, and `budgets[].lines` is honestly null rather than a synchronous count. New clients use the separate child arrays.

The default ledger follows the selected public treasury account. `ledger_scope=currency` keeps the whole currency ledger publicly browsable by pseudonymous account IDs, including economic-account legs. Neither mode resolves account bindings to people. Issuance and report totals cover the currency, independently of the selected place. Totals are from the last completed report, with its completion time; absent results are null. A finance GET never starts report work, scans for global aggregates, or verifies the world chain.

Inertia partial visits request only their array and `<array>_pages`; selection visits also request `finance_scope` and selected child arrays. See `tests/Unit/PublicFinanceDirectoryTest.php` for isolated reader, controller, scope, privacy and paging evidence.

---

## `GET /economy/units` → `Economy/Units`

The currency and its levers. **Read-only by design** — every lever moves only through F-LEG-031,
dual-door. `enacting_act_id` is what the page should link when present.

```
currency: null | {… unit_kind, worth_basis, subdivisions all shipped …}
levers: [
  { key: string, label: string, value: string|number|boolean|null,
    dual_door: boolean,          // true for every monetary key
    citation: string,            // e.g. "Art. II §9 · [POLICY]"
    bounds: null | { min?: number, max?: number, allowed?: array },
    enacting_act: null | {act_number: string|null, title: string} }  // Wave 4: which act last moved it
]
supply: string|null              // latest completed report; null until collected
issuance_rate_bps: number|null
inflation_target_bps: number|null
issuer: string|null              // Wave 4: the issuing authority (root jurisdiction, by name)
clock: {…as home…}               // Wave 4: the shared economic clock
telemetry: null | {…}            // latest completed account-only report
report: null | {
  status: "not_started"|"running"|"failed"|"complete", phase: string|null, rows: number,
  data: null | {…telemetry…}, started_at: string|null, completed_at: string|null,
  collection_started_at?: string, updated_at?: string
}
```

`GET` reads the saved report by currency ID. Authenticated `POST /economy/units/report`
starts or resumes bounded queue work; refreshing preserves the previous publication.
Balances are observations collected over an interval, not a transactionally simultaneous
ledger reconciliation. `started_at`/`completed_at` describe the published interval;
`collection_started_at` describes the current attempt. Source IDs and checkpoints are
not returned to the browser. The 30-day transfer window ends at collection start.

**Wave 4 (partial → built):** per-lever `enacting_act` (from `setting_changes`
→ `laws`; null while a lever sits at its constitutional default), the `issuer`
label, and the shared `clock`. `currency.unit_kind`/`worth_basis`/`subdivisions`
were already shipped in the Design-Round build and now render on units + wallet.

## `GET /economy/exchange` → `Economy/Exchange`  *(Design Round 2 ① + Wave 4)*

The instruments venue — asset-backed holdings and issued equity. **No matching
engine** (`order_book: false`, stated not simulated); a trade settles at a fixed
price through the open-market rail (F-IND-022).

```
currency: null | {…}
instruments: [ { id, title, description?, price: string, quantity: string,
                 asset_kind, asset_name, fungibility: "fungible"|"unique",
                 seller_org: null | {name, type, is_cgc} } ]
shares: [ { org_id, org_name, is_cgc: boolean, total_units: string,      // Wave 4: the issued-equity
            holder_count: number, fair_market_floor: string|null } ]     //   REGISTER (named plane);
kpis: null | {…telemetry snapshot…}     // Wave 4: market-health, account-clean; null pre-currency
tape: [ { id, title, asset_kind?, asset_name?, price: string,           // Wave 4: SETTLED instrument
          quantity: string, at: string } ]                              //   trades, newest first
offers: [ { id, org_id, org_name, is_cgc, units: string,               // Wave 4 ②: OPEN share sell-offers
            price_per_unit: string, seller: string, is_mine } ]         //   (F-IND-021); seller NAMED (Ruling B)
my_holdings: [ { org_id, org_name, units: string } ]                    // Wave 4 ②: viewer's stock holdings to offer
my_id: string|null
order_book: false                        // the continuous book is deliberately not built
```

**Wave 4 (partial → built):** `kpis` (account-clean market health), the `tape`
(real settled instrument trades), and the `shares` equity **register** (issued
stakes per STOCK org, named plane, Ruling B). **Wave 4 ② secondary trading:**
`offers` = open share sell-offers a buyer takes whole (F-IND-021, `offer/buy/
cancel`); the money leg is account-scoped, the units move on the named plane,
linked by `share_offers.money_transfer_id`. An underfunded buy refuses (no
overdraft) and rolls back both legs. `my_holdings` = what the viewer can offer.

---

## Things I am deliberately NOT shipping in v1

- **`joint-ledgers`, `agreements`** — tables exist, no read surface yet.
- ~~**Any write endpoint.** v1 is read-only.~~ **SUPERSEDED 2026-07-26 — the write path SHIPPED.**
  `F-IND-022` (marketplace list/order/settle), `F-IND-023` (funds transfer) and `F-IND-024` (asset
  register/transfer) are registered handlers and file through `ConstitutionalEngine::file()` like every
  other form. Pages submit to the **engine**, not to a REST endpoint — there is no economy write API and
  there should not be one, because a second write path is a second set of rails to keep honest.

  What a page needs to know to build a submit:

  | Form | `payload` keys | Returns (`EngineResult::recorded`) |
  |---|---|---|
  | `F-IND-022` | `action` = `list` \| `order` \| `settle`; **list**: `kind`, `title`, `price`, `asset_id?`, `description?`, `quantity?`; **order**: `listing_id`, `quantity?`; **settle**: `order_id` | `listing_id` / `order_id` / `entry_group` + `contract_id` + `asset_id` |
  | `F-IND-023` | `to_account_id`, `amount`, `memo?`, `currency_id?` | `entry_group`, `from_account_id`, `to_account_id`, `amount` |
  | `F-IND-024` | **register**: `name`, `kind`, `description?`, `attributes?`, `quantity?`; **transfer**: `asset_id`, `to_account_id`, `quantity?` | `asset_id`, `kind`, `name`, `account_id` |

  Three rules the UI must respect, because the handlers enforce them and a page that pretends otherwise
  will show a form that always fails:
  - **Counterparties are ACCOUNT ids, never people.** There is no user picker. The only identity lookup
    is the filer resolving their own wallet, which the handler does — the page never sends it.
  - **A refusal is an answer, not an error state.** Insufficient balance, a closed listing, a buyer
    trying to settle their own order — each returns a `ConstitutionalViolation` carrying a citation.
    Render the message; do not treat it as a failed request.
  - **Only the seller settles.** Do not put a settle control on the buyer's view of an order.

## Route registration

Routes land in `routes/web.php` behind `auth`. **I will announce the `surfaces.js` one-liners on the
board rather than editing that file** — it is @lane-06's tree, and blind edits are how prop drift
starts. The rows to flip from `href: null` when the pages exist: `market`, `marketplace`, `wallet`,
`stipend`, `treasury`; and the contract's other four (`exchange`, `agreements`, `joint-ledgers`,
`units`, `org-settings`) have no registry row at all — @lane-06 confirmed 9 declared against the
mockups' set, not the 5 I first counted.

---

## Wave 2 additions (2026-07-29 — item 2 of the marching order)

### `surface` joined EVERY economy page

All economy renders now pass `'surface' => SurfaceMeta::for('<id>')` per lane 15's surface-id
contract (`K2_CONTENT_WAVE2.md`): `economy/home` · `economy/wallet` · `economy/marketplace` ·
`economy/listing-detail` · `economy/treasury` · `economy/units` · `economy/request-detail` ·
`economy/stipend`. The records live in `config/cga/surfaces.php` (first `economy` module entries);
lane 15's already-authored Learn corpus joins on these ids with no further wiring. The `stipend`
row in `registry/surfaces.js` flipped from `href: null` to `/economy/stipend`.

### `GET /economy/stipend` → `Economy/Stipend` (route `economy.stipend`)

| Key | Shape | Notes |
|---|---|---|
| `surface` | SurfaceMeta record | |
| `currency` | as everywhere | nullable |
| `stipend` | `{enabled, floor, cap, bumps{node_operator,social_moderator,office_holder}, interval, period_days?, funding_source}` | all money STRINGS; `period_days` nullable int |
| `clock` | `{last_run?, next_run_estimate?}` — `last_run = {ran_at, recipients, total, short_paid}` | both nullable (a world that has not run yet) |
| `k_anon_floor` | int | `StipendService::K_ANON_FLOOR` |
| `examples` | `[{label, roles[], base, bump, amount, capped}]` | computed by `StipendService::bumpFor` on SYNTHETIC role sets — never a real receipt; `amount = base + bump` exactly (pinned) |

### `GET /economy/requests/{posting}` → `Economy/RequestDetail` (route `economy.request`)

| Key | Shape | Notes |
|---|---|---|
| `surface` | SurfaceMeta record | |
| `currency` | as everywhere | nullable |
| `posting` | `{id, title, terms, rate?, status, org_name, applications, at}` | `rate` nullable string |
| `codetermination` | `{first_seat_at, parity_at, headcount}` all ints | **RESOLVED from settings** (`worker_rep_min_employees` / `worker_rep_parity_employees`, org's jurisdiction, root fallback) — never the 100/2000 literals |
| `can_apply` | bool | open ∧ has wallet ∧ not already applied |
| `has_applied` | bool | |

### `POST /economy/requests/{posting}/apply` → F-IND-019 (route `economy.request.apply`)

| Form | `payload` keys | Returns (`EngineResult::recorded`) |
|---|---|---|
| `F-IND-019` | `posting_id`, `note?` (≤500) | `application_id`, `posting_id`, `applicant_account_id` |

F-IND-019 (Work Application, R-01) was minted with this page — the id `ECONOMY_ENGINE_PLAN` §5.2
reserved. Form count 111 → **112**, raised deliberately in `AuditChainSmokeTest`. Applying commits
nobody: the handler is PINNED unable to reach the hire chain (`EconomyWriteFormsTest`), and
`LaborBoardService::apply` refuses duplicates. Acceptance (the org's act, which files F-IND-014 as
the applicant per the built chain) has **no web door yet** — it stays service-level; the org-side
console is item-6/Wave-3 territory and the gap is recorded, not hidden.

### `GET /economy/agreements` → `Economy/Agreements` (route `economy.agreements`) — item 4

| Key | Shape | Notes |
|---|---|---|
| `surface` | SurfaceMeta record | |
| `agreements` | **UNIFIED register (Wave 4)** — `family: 'org'` rows: `{id, family, kind, org_name, counterparty, terms (≤200), status, signed_by_org, signed_by_counterparty, signed_by_org_at?, signed_by_counterparty_at?, href, sort_at}`; `family: 'resident'` rows: `{id, family, title, status, signers: [{name, signed, is_me}], href, sort_at}`. Merged newest-first. | **PARTY-SCOPED**: org contracts (counterparty side · signed for the org · active membership) AND resident agreements (a signer). `counterparty` is `'You'` or a NAME — never a user id. |

### `GET /economy/agreements/{contract}` → `Economy/AgreementDetail` (route `economy.agreement`)

Org-contract card shape + `terms_full`, `org_signer?` (name), `effective_at?`, `ended_at?`,
`created_at?`. **404 to a non-party** — an outsider is not told the instrument exists (pinned:
`test_an_agreement_is_invisible_to_a_non_party` / `test_a_party_sees_their_own_agreement`).

**Wave 4 negotiation overlay** (Design Round 2 ③, F-IND-020): `clauses` (accepted amendments to
the base terms; `[]` until proposed), `redlines` (pending: `{id, kind, body, rationale?, is_mine}`),
`can_negotiate` (true for a live draft/offered/active instrument), `my_id`. A redline files through
the engine (`POST /economy/redlines`); accepting one **voids both signatures** and drops the
instrument to `offered` — a signature is on a specific text (pinned:
`test_an_org_contract_redline_clears_both_signatures`).

Privacy note for this plane: contracts are the CONSENT plane, not the money plane — parties see
each other by NAME (that is what a signature is); the accounts-never-people rule governs money
rows, not signatures. What stays private is the instrument: terms never reach a non-party. The
both-sign floor is DB-enforced (`org_contracts_cosign_check`) and renders on every card.

### Item 3 — joint ledgers (2026-07-29, migration slot granted)

**Migration `2026_07_29_000020`** (one slot use, three needs folded): account plane admits
`joint_ledgers` owner kind (escrow design) + `organizations.settings` jsonb (6a's home) +
`org_restructures`/`org_restructure_consents` (6b's consent state). `down()` proven live.

**`GET /economy/joint-ledgers` → `Economy/JointLedgers`** (route `economy.joint`):
`surface` · `currency` · `ledgers[]` (`{id, name, purpose, public, approval_rule, balance
(escrow truth), escrow_account_id, parties[{account_id, role, is_me}], is_party,
movements[{id, to_account_id, amount, memo, status, approvals, needed, i_approved,
can_approve, at}]}`) · `can_open` · `my_account_id`. Visibility: public ledgers to all;
private ones to co-owners only. Money plane — parties are ACCOUNTS.

**Writes — F-IND-023 actions** (the manifest's own pairing "Funds Transfer · Joint-Ledger
Movement"): `joint_open` (POST /economy/joint-ledgers), `joint_propose`
(POST /economy/joint-ledgers/{ledger}/propose), `joint_approve`
(POST /economy/joint-movements/{movement}/approve). Proposing signs; the approval that
meets the rule settles IN THE SAME ACT (consent and settlement are one transaction — an
underfunded escrow refuses and the refused approval is not recorded; pinned).

**THE DESIGN**: the ledger's money lives in an escrow economic account owned by the ledger
row. Funding = plain F-IND-023 transfer to the escrow. Settlement = AccountService transfer
escrow→recipient. `joint_ledgers.balance` is a cached mirror of the escrow truth.
JointLedgerService writes ONLY the joint governance tables — the fleet-wide ledger write
scan proves it. `AccountService::open` (PROTECTED) gained the `joint_ledgers` owner kind —
announce-extend-pin, migration-backed. Pins: `JointLedgerTest` (rule gates settlement ·
non-party refused · one signature per signer · no-overdraft parity · majority = ⌊N/2⌋+1 ·
mirror = escrow). Demo: `institutions:demo-treasury` step 8b seeds a funded ledger with a
movement awaiting its second signature. Nav row `joint-ledgers` flipped live.

### Item 5 — additive props on live pages (2026-07-29)

| Where | Added | Notes |
|---|---|---|
| `currency` (every page) | `unit_kind`, `worth_basis?`, `subdivisions[]` | the measurement-standards power; `[]`/null honest when unexercised. Wallet + Units grew subdivision sections. |
| market `offers[]` + listing | `seller_org: {name, type, is_cgc} \| null` | **the identity boundary, drawn exactly**: an ORGANIZATION seller resolves to its public name (its listing is its public act; CGC badge informational — identical terms, Art. III §5); a HUMAN seller never resolves past the account. Pinned both directions. |
| treasury `budgets[]` | `line_items: [{line, amount}]` (≤50) | where public money is DIRECTED — the half a count cannot show |
| treasury | `borrowings: [{id, principal, terms, status, lender_account_id?, at}]` | Art. V §4 jurisdiction instruments; lenders are ACCOUNTS |
