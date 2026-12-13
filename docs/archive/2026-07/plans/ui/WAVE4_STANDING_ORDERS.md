> **History.** This document is archived and is not current. Last changed 2026-07-29 (git). Replaced by the one list of work (`docs/plans/ui/tools/work.json`, the Work tab of the rubric). The current documents are listed in `docs/README.md`.

# Wave 4 standing orders — the road to a tested, playable game

*Prepared by the desk (lane 7) 2026-07-29 · operator goal: as close to GREEN as possible across UI Screens AND Capabilities. All open questions ANSWERED (folded below as RULED = …). PREPARED, awaiting the operator's go/no-go to dispatch. Mirror of the rubric's Fleet & Waves tab.*

## Waves

- **W1** — Shell · demo · learn · *done*
- **W2** — ~22 screens · parity UIs · forms→113 · *done*
- **W3** — Type B mapper · keystone · K-2 · economy · coordinator · tour · forms→117 · *done*
- **W4** — To GREEN: Type B race fix, screen+capability closes, debt paydown, the walk · *next*

## Standing orders per lane

### Lane 1 — GeoData & District Maps

- **W2** (done): Fixture family green on a founded box · jurisdiction-browser S-adds · autoscale/maps UI↔CLI parity.
- **W3** (done): Type B DISTRICT MAPPER: grouping engine + B3 combined cap + B6/B7 pins + Step-3 mapper UI · Niue = first cleared chamber · 30 pins · adversarial pass fixed 3 latent defects.
- **W4** (next): ① THE TYPE B RACE FIX — SEATING HALF (joint w/ lane 3 counting): racePlan/createRaces emit one at-large race PER CHILD, or PER CLUMP when clumped; add a clump/grouping key to election_races. Then re-activate Niue's draft grouping + clear the flag in the CORRECT shape. ② GAME-BOX MASS PASS — RULED GO (operator A): after the race fix, coordinate with the operator to pull lane 1's commits to the game box and run the ~9,708 flagged chambers (ETL-chunked). ③ B2 = COMPACT-FIRST confirmed (operator A, Type B clumping). ④ Own LegalComplianceTest + MyProfileTabsTest (fixture reds). ⑤ AutoscaleResizeRepair SQL-clamp CHECK constraint. UNBLOCKS: Type B elections + all bicameral acts at scale.

### Lane 2 — Cloud Launch – Multibox

- **W2** (done): One-command internet node · disintermediation→constituents · declared_class/game_mode keyless queue · operator pages.
- **W3** (done): Demo-mesh time coordinator (service/CLI/UI, idempotent replay, refusal matrix) · schema queue closed · cloud-rehearsal runbook · fixed the 7 pre-existing federation reds (a Wave-2 route move).
- **W4** (next): ① Operator/system screen partials → built: operator/setup, operator/dns (Identity Broker), system/setup, system/amendments, system/term-sync. ② Cross-class handshake 500 → graceful 409/422 — RULED FIX (operator A; PeerController catch). ③ Demo-mesh handshake game_mode field + coordinating node + adoption instance_class. ④ Federation-console route divergence (/operator/federation vs mesh spec) — reconcile or log. ⑤ Own MatrixCarveoutEmitter red (Matrix federation plane).

### Lane 3 — Institution Scaling

- **W2** (done): All 5 §10 rulings · parity CLIs+UIs · docket · R-A guard · RankedBallot cold-start spec.
- **W3** (done): THE LIVE CIVIC ROOM keystone: poll-first store (Q1/Q2 ruled) · composed committee-hearing room · operable floor (raise-hand→recognize) · oversight-public fold · per-institution provisioning · behavioral pin.
- **W4** (next): ① THE TYPE B RACE FIX — COUNTING HALF (joint w/ lane 1 seating): VoteCountingService counts per-child/per-clump. ② FINISH THE KEYSTONE EXIT WALK (post-compaction): the AUTOMATED committee-hearing end-to-end test (the operator's MANUAL walk waits until all-green). ③ Wire lane 4's service-scale formula into InstitutionScaleService (R-B). ④ Agenda per-item schema (keystone). ⑤ Electoral partials → built: ranked-ballot, department-reporting. ⑥ RankedBallot liveAggregate — RULED BUILD, DAILY-BATCHED (operator A; secrecy-safe, no in-request decrypt — standings are invisible-until-count today). ⑦ Consolidate the 9 hand-rolled pollers onto useLiveRoom. ⑧ Own ModerationFlipTest red. ⑨ OVERSIGHT LIVE console → PUBLIC for government proceedings (operator B; government public by default incl. in-progress vs named members; orgs decide their own — SETTLED).

### Lane 4 — Simulated World Engine

- **W1** (done): Demo mode D1–D7 · /simworld drive controls · all parity rows.
- **W3** (done): C3 services-per-population study → SERVICE_SCALE_FORMULA.md (cited) · ATLAS_DESIGN.md · R-A un-flag pin (pins the sim to schedule the Type B race the instant a flag clears).
- **W4** (next): ① BUILD THE ATLAS (atlas.html absent → built; design approved) — the public world-metrics surface, nightly world_stats rollup, CI-1 gauge-never-lever. ② Wire the service-scale formula into provisioning (operator signed off). ③ R-A un-flag as Type B chambers clear (coordinate with lane 1's race fix). ④ Demo-world sizing partial → built. UNBLOCKS: the Atlas front-door screen + capability.

### Lane 5 — Translation Scaling

- **W2** (done): NLLB pass · flows sweep · i18n:review CLI · zh-Hans rail held.
- **W4** (next): ① INTEGRATE THE OPERATOR'S EXISTING MULTI-TRACK VIDEO PLAYER into shared/video-player.html (absent → built): the player already EXISTS (operator-built; the v3 mockups are based on it; the Cosmopolitan Coalition site uses it). REFERENCE: fleet-11 video-translate pipeline + the coalition site — NOT a from-scratch build. Lane 15's lessons consume it. ② flows.js action-string i18n extraction. ③ zh-Hans QA (95 flagged skips → Chinese reader). ④ translation-home partial → built (verifier-section props + add-a-language CTA). ⑤ Full i18n capability (6 non-English locales) partial → working. Continuous: translate what lane 15 authors.

### Lane 6 — UI Design + A11y Audit

- **W1** (done): Shell S1–S9 · AppShellV2 dock/tour/menu.
- **W3** (done): A2 tour toggle (mode armed in place) · stops → 47/117 · /coverage + /coverage-ops instruments (proven failable) · nav-drift ruling (7 aligned, translations allowlisted) · launchpad + tour + department-detail built.
- **W4** (next): ① CIVIC partials → built: join (live presence), today (feed breadth), my-profile (office tab), advocate-registration, identity-verification, relocation. ② SOCIAL/GROUPS partials → built: org-profile, social-home, groups-home, group-create, group-detail. ③ BUILD bill.html (absent → built — a bill as a conversation). ④ Tour-nav placement fix (/tour index, not straight into stop 1). ⑤ /judiciary/docket 302 fix. ⑥ DELETE the orphan surfaces (operator ruled A — settled). ⑦ THE WALK: 54 journey cards + the 117-stop tour + the consolidated pixel-capture pass (operator-present). Biggest screen-count lever to green.

### Lane 13 — Economy Engine

- **W2** (done): Engine-only writes · reader-privacy accounts-never-people · F-IND-019 + F-ORG-009 minted.
- **W3** (done): Design Round 2 (11 decisions ruled) then the build: dues, telemetry, exchange (over assets), F-ORG-008 share issuance, redlines (both adapters), person-to-person agreements · forms → 117.
- **W4** (next): ① ECONOMY partials → built: exchange trading-floor (order book / trade tape / KPIs — or ruled honest-empty), org-settings economy (org-ledger card, taxes/levies table, fair-market/conversion), agreements + agreement-detail, marketplace, listing-detail, wallet, units, treasury. ② SECONDARY SHARE TRADING — RULED IN (operator A): build share resale on the exchange; new schema, flag the desk for the slot. ③ FOUNDING-STAKE structure-aware (100% stake only for stock orgs; touches F-IND-012). 12 economy partials — the second-biggest screen lever to green.

### Lane 15 — Education + Achievements

- **W1** (done): Learn + K-2 revision · flatJson catalogs.
- **W3** (done): K-2 engine: SENSITIVE_KEYS, F-EDU-001/002 (→115), education schema, act-gate LIVE (acquiring free / acting asks), 3 Learn pages (server-side keys), e2e proof.
- **W4** (next): ① EDUCATION ARMING = PRE-TRAIN (operator A): the demo/fixture seeders that seat members also file F-EDU-001 (a 'seated members are trained' pass), THEN education:seed arms the game box. Gates the operator's walk (when all-green). ② Profile-edit door (F-IND-002 extension) + person-to-person DM (two absent Identity capabilities) — on a design decision. ③ Journey + social-home partials (co-owned). ④ seat_training_window_days amendable setting (registration-day review).

### Lane 14 — Coalition Organization (Phase J)

- **W4** (held): HELD by the operator. Foundation = 501(c)(3) parent; Coalition = a PROJECT (child); Action Fund = DO NOT BUILD. Resumes on the operator's word.

