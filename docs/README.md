# Documents

This page is the one entry point for the documents of this repository. It lists the current documents first. The archive follows in date order.

Rules for this folder (operator ruling of 2026-12-13, rubric key `gp-instructions-file`):

- Every document points to the latest one. This page is the latest index.
- An old document is moved to `docs/archive/<year-month>/`, by the month of its last change. It is never deleted.
- Each archived file starts with one line that says it is history, gives its date, and names what replaced it.
- The code is the authority on what is built. A document states intent or records a decision. See `CLAUDE.md`, "THE CODE IS THE AUTHORITY".

Dates on this page are git dates: the last commit that changed the file.

## 1. Start here

| Document | What it is | Last changed |
|---|---|---|
| [`../CLAUDE.md`](../CLAUDE.md) | The standing rules and rulings for every work session. | 2026-12-13 |
| [`../README.md`](../README.md) | The start page: what Statecraft is, how to install it, languages, links. | 2026-12-26 |
| [`INSTALL.md`](INSTALL.md) | The install guide for people who know little about computers: USB stick, Raspberry Pi card, one command, a second box. | 2026-12-26 |
| [`FEATURES.md`](FEATURES.md) | Every feature, grouped by the spaces of the app, with its state, and the ways to use it. | 2026-12-26 |
| [`HOW_IT_WORKS.md`](HOW_IT_WORKS.md) | The goals, the community flows from start to end, and how the boxes, the links and the data work. | 2026-12-26 |
| [`MISSION_AND_NAME.md`](MISSION_AND_NAME.md) | The mission, what cannot be changed, how the organizations are governed, and who may use the name and the seal. | 2026-12-26 |
| [`ACCESSIBILITY.md`](ACCESSIBILITY.md) | The accessibility standards, what is tested and how, and the known gaps. | 2026-12-26 |
| [`LICENSES.md`](LICENSES.md) | The licence of the software and of each package, model, map and other content. | 2026-12-26 |
| [`architecture/FRESH_NODE_SETUP_FLOW.md`](architecture/FRESH_NODE_SETUP_FLOW.md) | The first-run flow of a fresh node and of every new person: stages, steps, build list, the inventory of outside connections, guest calls, rehearsal mode. A design, not built. | 2026-12-14 |
| [`architecture/NODE_PARADIGM.md`](architecture/NODE_PARADIGM.md) | The node model: one node holds personal, household, organization and community tools. Rulings of 2026-11-02, 2026-12-12 and 2026-12-13. | 2026-12-13 |
| [`architecture/PACKAGES_AND_CREDENTIALS.md`](architecture/PACKAGES_AND_CREDENTIALS.md) | Packages for a node, and credentials as owned assets. Rulings of 2026-12-12. | 2026-12-13 |
| [`architecture/INSTITUTION_BREAKPOINTS.md`](architecture/INSTITUTION_BREAKPOINTS.md) | The population at which each institution of a place opens, with sources. Ruling of 2026-12-19. | 2026-12-19 |
| [`architecture/MEMBERSHIP_FUNCTIONS_MAP.md`](architecture/MEMBERSHIP_FUNCTIONS_MAP.md) | Each membership function of Paid Memberships Pro mapped to the node, with the functions not built (W-1045). | 2026-12-20 |
| [`architecture/BIOMETRIC_CONFIRMATION_OPTIONS.md`](architecture/BIOMETRIC_CONFIRMATION_OPTIONS.md) | Research: three ways to confirm an act with a second biometric check and no cloud service, compared, with the one named for the build (W-0977). | 2026-12-20 |
| [`architecture/VOICE_SPEAKER_METHODS.md`](architecture/VOICE_SPEAKER_METHODS.md) | Research with numbers: four speaker recognition methods measured on a Raspberry Pi 5, the one named, its thresholds, and a changing phrase against a recording (W-0976). | 2026-12-23 |
| [`architecture/SITE_PLUGIN_FUNCTIONS_MAP.md`](architecture/SITE_PLUGIN_FUNCTIONS_MAP.md) | Each shortcode of the helper plugin and each site operation of the WordPress plugins mapped to the node, with the functions not built (W-1051, W-1053). | 2026-12-20 |
| [`architecture/CIVIC_DATA_COMPARISON.md`](architecture/CIVIC_DATA_COMPARISON.md) | The civic data plugin of the Coalition site compared with the places and representatives of the node, with what is missing (W-1052). | 2026-12-22 |
| [`architecture/CODE_AGENTS_DECISION.md`](architecture/CODE_AGENTS_DECISION.md) | Research and decisions: several coding agents and developers on one node, with a working copy and a branch for each change, claims, reviews, the join queue and the offer to linked boxes (W-1111). | 2026-12-24 |
| [`../resources/js/lib/ownerGuide.js`](../resources/js/lib/ownerGuide.js) | The guide for a new node owner (W-0616). It is a page in the app, not a document: Learn & help, then "Guide for a new node owner" (`/learn?guide=new-owner`). The first-run page links to it. The text is in `resources/js/i18n/locales/en/c_personal.json` under `ogd_`. | 2026-12-13 |

## 2. The single list of work

The rubric in `docs/plans/ui/tools/` is the only list of work and the only place for open questions.

| File | What it is |
|---|---|
| `plans/ui/tools/work.json` | Every work item: phase, order, status, done-when, history. |
| `plans/ui/tools/gen_app_rubric.py` | The open questions (`QUESTIONS`) and the recorded answers (`_ANS`). It writes the page. |
| `plans/ui/tools/app_progress_rubric.html` | The generated page: Work, Questions and Archive tabs. |
| `plans/ui/tools/dispositions.json`, `work_overrides.json`, `apply_work_changes.py` | The record of rulings per source row and of status changes. |
| `plans/ui/v3_gap_data.json` | Data file that `gen_gap_dashboard.py` reads. |

## 3. Architecture (current)

| Document | What it is | Last changed |
|---|---|---|
| [`architecture/NODE_PARADIGM.md`](architecture/NODE_PARADIGM.md) | The node model, with state lines checked against the code. | 2026-12-13 |
| [`architecture/NODE_MESH_AND_DATA_SHARING.drawio`](architecture/NODE_MESH_AND_DATA_SHARING.drawio) | The mesh, address, sharing and replication diagrams. Pages 5 and 6 are the naming design. | 2026-12-09 |
| [`architecture/PACKAGES_AND_CREDENTIALS.md`](architecture/PACKAGES_AND_CREDENTIALS.md) | Packages, the credential model, connector templates. | 2026-12-13 |
| [`architecture/SECURITY_SWEEP_AND_CREDENTIALS_PLAN.md`](architecture/SECURITY_SWEEP_AND_CREDENTIALS_PLAN.md) | The multi-user security sweep and the owned-credential build, with its status. | 2026-12-13 |
| [`architecture/VOYAGER_INTERFACE_PLAN.md`](architecture/VOYAGER_INTERFACE_PLAN.md) | The interface between this project and the separate personal-assistant project, with state lines checked against the code. | 2026-12-23 |
| [`architecture/JARVIS_MERGE_PLAN.md`](architecture/JARVIS_MERGE_PLAN.md) | The port of the assistant features into this application. Section 8 is the ported feature inventory. | 2026-12-13 |
| [`architecture/FANOUT_PLAN.md`](architecture/FANOUT_PLAN.md) | The order of the remaining port work. | 2026-12-13 |

## 4. Operations and runbooks (current)

| Document | What it is | Last changed |
|---|---|---|
| [`operator/README.md`](operator/README.md) | Operator runbooks for the box: the index. | 2026-12-13 |
| [`operator/HOST_NOTES.md`](operator/HOST_NOTES.md) | Notes for hosts: the internet, map files, a host that changes its size, the film library, options for servers and developers. | 2026-12-26 |
| [`operator/federation.md`](operator/federation.md) | Federation settings. | 2026-07-29 |
| [`operator/tls.md`](operator/tls.md) | Certificates. | 2026-07-29 |
| [`operator/dns-broker.md`](operator/dns-broker.md) | The DNS broker. | 2026-07-29 |
| [`operator/livekit.md`](operator/livekit.md) | Calls (LiveKit). | 2026-12-01 |
| [`operator/matrix.md`](operator/matrix.md) | Chat (Matrix). | 2026-11-04 |
| [`operator/host-apply.md`](operator/host-apply.md) | How a host setting is applied. | 2026-06-30 |
| [`operator/multibox-ui-run.md`](operator/multibox-ui-run.md) | Joining nodes across machines from the interface. | 2026-12-13 |
| [`operations/PERSONAL_WORKSPACE_API.md`](operations/PERSONAL_WORKSPACE_API.md) | The personal workspace API for automation tools. | 2026-11-02 |
| [`operations/SECURITY_RUN.md`](operations/SECURITY_RUN.md) | The security run sheets: sign-in, permission rails, hidden instructions, hostile node, ports and containers, kiosk account, installer and packages, data at rest and restore. | 2026-12-14 |
| [`operations/BOX_CERTIFICATES_AND_PORTS.md`](operations/BOX_CERTIFICATES_AND_PORTS.md) | Which box holds the DNS token, the keys and the grants; what renews by itself; the exact ports to open. | 2026-12-23 |
| [`operations/CONNECTION_WALKTHROUGHS.md`](operations/CONNECTION_WALKTHROUGHS.md) | How to connect each outside service: the provider page, the values to paste, the exact page and button in Statecraft for a person and for an organization, the return address, the check, and the faults found in the app. | 2026-12-23 |
| [`operations/OLD_FLOWS_RECORD.md`](operations/OLD_FLOWS_RECORD.md) | The 71 flows of the earlier assistant, each with its purpose and with the routine template, tool or feature that does the job now (W-0677). | 2026-12-23 |
| [`operations/TRANSLATION_RUN.md`](operations/TRANSLATION_RUN.md) | The mass translation run: the road by files (agents, no key) and the road by the paid API, the catalogues it reads, the commands, the model of each language with its sources, the dry-run estimate, how lanes are sized, the second pass. | 2026-12-24 |
| [`operations/INSTALLABLE_APP.md`](operations/INSTALLABLE_APP.md) | The installable web app, location permission and notifications. | 2026-09-21 |
| [`guides/assistant/app.md`](guides/assistant/app.md), [`tv.md`](guides/assistant/tv.md), [`speaker.md`](guides/assistant/speaker.md), [`phone.md`](guides/assistant/phone.md) | Set-up guides for each way to reach the assistant (W-0520). Written by `scripts/learn/write_setup_docs.mjs` from the text the app shows at `/learn?guide=assistant-app` and the others. | 2026-12-14 |
| [`guides/assistant/modules/README.md`](guides/assistant/modules/README.md) | One document for each module of the assistant: what it is for, how to set it up, and what each tool reads, writes and asks (W-0520). Written by `php artisan assistant:module-docs` from the tool list. | 2026-12-20 |
| [`guides/setup/docker.md`](guides/setup/docker.md) | How to install Docker, for a box that has none (W-0770). The installer names this guide. Written by `scripts/learn/write_setup_docs.mjs` from the text the app shows at `/learn?guide=docker`. | 2026-12-16 |
| [`guides/install/windows.md`](guides/install/windows.md) | The one path that installs Statecraft on a Windows PC, from nothing to the first start screen, with the script `scripts/install/windows/install-windows.ps1` (W-1026). | 2026-12-24 |
| [`guides/install/cloud.md`](guides/install/cloud.md) | The one path that installs Statecraft on a rented machine at Azure, Google Cloud or AWS, from nothing to the first start screen, with its cost and its times (W-1040, W-1041, W-1042). | 2026-12-23 |
| [`../resources/referrals/_schema.md`](../resources/referrals/_schema.md) | How a changed copy of the software names its own receiver of the sign-up credits at outside services (W-1120). | 2026-12-25 |
| [`operations/release/PUBLISH.md`](operations/release/PUBLISH.md) | The order of steps for one public release, the two readers of a release, and the check of its file set (`scripts/release/release_set.py`, W-0816). Nothing is published before the operator's word. | 2026-12-23 |
| [`../scripts/install/pi/README.md`](../scripts/install/pi/README.md) | The Statecraft card for a Raspberry Pi: the two sets (Pi 5, Pi 3B+), how the image is made and written, and what only a real Pi proves (W-0815). | 2026-12-23 |
| [`operations/BACKUP_DEFIANT_TO_VOYAGER.md`](operations/BACKUP_DEFIANT_TO_VOYAGER.md) | Outline of the backup of the demo box to a second box. | 2026-11-03 |
| [`operations/SIMULATION_PHASE3_PERFORMANCE.md`](operations/SIMULATION_PHASE3_PERFORMANCE.md) | Step 5 simulation performance, with the operator communication protocol that `CLAUDE.md` names. | 2026-09-20 |
| [`DATA_ACQUISITION.md`](DATA_ACQUISITION.md) | How to get the map and population source data. | 2026-06-18 |
| [`i18n/METHODS.md`](i18n/METHODS.md) | How the text is translated and checked. | 2026-12-26 |
| [`i18n/TRANSLATION_STATUS.md`](i18n/TRANSLATION_STATUS.md) | One row for each language: translated or not, by which model, and the checks. Written by hand since 2026-12-26. | 2026-12-26 |

## 5. Source files

`extract_docs.py` reads the first four files and writes `docs/extracted/` (not in git). These files stay in `docs/`.

| File | What it is | Last changed |
|---|---|---|
| [`Fair_Constitution_Labeled.docx`](Fair_Constitution_Labeled.docx) | A Fair Constitution, the founding reference. Advisory since 2026-08-08: the code and the operator rulings are the authority. | 2026-02-21 |
| [`CGA_Architecture_Plan.docx`](CGA_Architecture_Plan.docx) | The first architecture plan. A historical planning record. | 2026-02-21 |
| [`CGA_Constitutional_Roles_Forms_Chart.xlsx`](CGA_Constitutional_Roles_Forms_Chart.xlsx) | The roles, forms and institutions chart. | 2026-02-21 |
| [`The_Chart.drawio`](The_Chart.drawio) | The principles diagram. | 2026-02-21 |
| [`App_Flows.drawio`](App_Flows.drawio) | Application flow maps. | 2026-02-21 |
| [`Topic_Knowledge.xlsx`](Topic_Knowledge.xlsx) | Topic knowledge table. | 2026-02-21 |
| [`extract_docs.py`](extract_docs.py) | The extraction script. | 2026-07-24 |
| [`fetch_geoboundaries.sh`](fetch_geoboundaries.sh) | Map boundary download (with `.ps1`). | 2026-06-18 |
| [`fetch_worldpop.sh`](fetch_worldpop.sh) | Population download (with `.ps1`). | 2026-02-23 |

Lesson source files stay in `docs/plans/education/` because `scripts/education/build_education_payload.mjs` and `tests/Unit/AchievementWiringTest.php` read them there: `K2_CONTENT_*.md`, `K2_ACHIEVEMENT_LIBRARY.md`, `K2_ACHIEVEMENT_WIRING.md`.

## 6. Dated records kept in place

These folders are already in date order. Scripts and the work list read them by their present paths, so they are not moved. They record what was found or handed over on a date. They are not statements of the present state.

| Folder | What it holds | Dates |
|---|---|---|
| [`audits/2026-09-12/`](audits/2026-09-12/) | Demo audit and review records, 26 files. | 2026-09-12 |
| [`audits/2026-09-13/`](audits/2026-09-13/) | Demo audit and review records, 41 files. | 2026-09-13 |
| [`audits/2026-09-14/`](audits/2026-09-14/) | Demo audit and review records, 6 files. | 2026-09-14 |
| [`audits/2026-09-15/`](audits/2026-09-15/) | Demo audit and review records, 2 files. | 2026-09-15 |
| [`audits/2026-09-16/`](audits/2026-09-16/) | Demo audit and review records, 1 files. | 2026-09-16 |
| `operations/STEP5_REPAIR_*.md` | Step 5 repair handoffs D013 to D023, 13 files. The newest is `STEP5_REPAIR_D023_HANDOFF.md`. | 2026-09-20 to 2026-09-20 |
| [`operations/step5-benchmarks/`](operations/step5-benchmarks/) | Step 5 benchmark reports D003 to D016, 12 files. | 2026-09-20 to 2026-09-20 |
| `operations/FORUM_LINEBREAKS_HANDOFF.md`, `JURISDICTION_MOBILE_HANDOFF.md`, `ONBOARDING_TESTER_FIXES.md`, `SUPPORT_REPORT_HANDOFF.md` | One-time fix handoffs. | 2026-09-21 |

## 7. Archive, in date order

Each file below is history. Its first line names what replaced it. The folder is the month of the last change. The path under the month folder is the old path under `docs/`.

### 2026-06 (52 files)

| Last changed | File (old path under `docs/`) | Title |
|---|---|---|
| 2026-06-12 | [`plans/institutions/DESIGN_frontend_port.md`](archive/2026-06/plans/institutions/DESIGN_frontend_port.md) | FRONTEND DESIGN-SYSTEM PORT + APP SHELL: Architecture Section |
| 2026-06-12 | [`plans/institutions/DESIGN_roadmap_phaseA.md`](archive/2026-06/plans/institutions/DESIGN_roadmap_phaseA.md) | CGA MASTER ROADMAP (A–F) + PHASE A IMPLEMENTATION PLAN |
| 2026-06-12 | [`plans/institutions/DESIGN_schema_engine.md`](archive/2026-06/plans/institutions/DESIGN_schema_engine.md) | CGA MASTER PLAN: SECTION: DATA ARCHITECTURE + CONSTITUTIONAL ENGINE |
| 2026-06-12 | [`plans/institutions/EXPLORE_architecture.md`](archive/2026-06/plans/institutions/EXPLORE_architecture.md) | CGA Authoritative Architecture + Institutions Requirements Map |
| 2026-06-12 | [`plans/institutions/EXPLORE_civic_electoral.md`](archive/2026-06/plans/institutions/EXPLORE_civic_electoral.md) | CGA Mockup Frontend Data Contracts: CIVIC + ELECTORAL Domains |
| 2026-06-12 | [`plans/institutions/EXPLORE_jud_org_jur_sys.md`](archive/2026-06/plans/institutions/EXPLORE_jud_org_jur_sys.md) | CGA Mockup Frontend Data Contracts: Judiciary, Organizations, Jurisdictions, System, Shared |
| 2026-06-12 | [`plans/institutions/EXPLORE_legislature_executive.md`](archive/2026-06/plans/institutions/EXPLORE_legislature_executive.md) | CGA Mockup Frontend Data Contracts: LEGISLATURE & EXECUTIVE Domains |
| 2026-06-12 | [`plans/institutions/EXPLORE_registry.md`](archive/2026-06/plans/institutions/EXPLORE_registry.md) | CGA Data-Model Registry (extracted from canonical spreadsheets) |
| 2026-06-12 | [`plans/institutions/MASTER_PLAN.md`](archive/2026-06/plans/institutions/MASTER_PLAN.md) | CGA: Institutions Master Architecture Plan + Phase A |
| 2026-06-12 | [`plans/institutions/PHASE_B_DESIGN_counting_engine.md`](archive/2026-06/plans/institutions/PHASE_B_DESIGN_counting_engine.md) | PHASE B: THE COUNTING ENGINE (PROTECTED): VoteCountingService |
| 2026-06-12 | [`plans/institutions/PHASE_B_DESIGN_frontend.md`](archive/2026-06/plans/institutions/PHASE_B_DESIGN_frontend.md) | PHASE B: ELECTORAL FRONTEND: 8 SCREENS + COMPONENT WI BREAKDOWN |
| 2026-06-12 | [`plans/institutions/PHASE_B_DESIGN_schema_lifecycle.md`](archive/2026-06/plans/institutions/PHASE_B_DESIGN_schema_lifecycle.md) | PHASE B: ELECTIONS SCHEMA + LIFECYCLE + CRYPTO + WORK ITEMS |
| 2026-06-12 | [`plans/institutions/PHASE_B_PLAN.md`](archive/2026-06/plans/institutions/PHASE_B_PLAN.md) | CGA: Phase B: Elections Engine (detailed plan) |
| 2026-06-12 | [`plans/institutions/PHASE_C_DESIGN_chamber_ops.md`](archive/2026-06/plans/institutions/PHASE_C_DESIGN_chamber_ops.md) | PHASE C DESIGN: CHAMBER OPERATIONS: Sessions · Speaker · Committees · Admin/Oversight · Board Transition · Va |
| 2026-06-12 | [`plans/institutions/PHASE_C_DESIGN_frontend.md`](archive/2026-06/plans/institutions/PHASE_C_DESIGN_frontend.md) | PHASE C FRONTEND: 16 SCREENS + COMPONENTS |
| 2026-06-12 | [`plans/institutions/PHASE_C_DESIGN_votes_laws.md`](archive/2026-06/plans/institutions/PHASE_C_DESIGN_votes_laws.md) | PHASE C DESIGN: CHAMBER VOTE ENGINE · BILLS/LAWS/ACTS · REFERENDUMS/PETITIONS/EMERGENCY POWERS |
| 2026-06-12 | [`plans/institutions/PHASE_C_PLAN.md`](archive/2026-06/plans/institutions/PHASE_C_PLAN.md) | CGA: Phase C: Legislature Operations (detailed plan) |
| 2026-06-12 | [`plans/institutions/PHASE_D_DESIGN_executive.md`](archive/2026-06/plans/institutions/PHASE_D_DESIGN_executive.md) | PHASE D DESIGN: THE EXECUTIVE BRANCH |
| 2026-06-12 | [`plans/institutions/PHASE_D_DESIGN_frontend.md`](archive/2026-06/plans/institutions/PHASE_D_DESIGN_frontend.md) | PHASE D FRONTEND: 11 SCREENS + COMPONENTS |
| 2026-06-12 | [`plans/institutions/PHASE_D_DESIGN_organizations.md`](archive/2026-06/plans/institutions/PHASE_D_DESIGN_organizations.md) | PHASE D DESIGN: SECTION: ORGANIZATIONS (registry · membership/workers · co-determination · board elections ·  |
| 2026-06-12 | [`plans/institutions/PHASE_D_PLAN.md`](archive/2026-06/plans/institutions/PHASE_D_PLAN.md) | CGA: Phase D: Executive & Organizations (detailed plan) |
| 2026-06-13 | [`plans/institutions/PHASE_E_DESIGN_cases_juries.md`](archive/2026-06/plans/institutions/PHASE_E_DESIGN_cases_juries.md) | PHASE E DESIGN: CASES, JURIES & ADVOCATES |
| 2026-06-13 | [`plans/institutions/PHASE_E_DESIGN_challenge_law.md`](archive/2026-06/plans/institutions/PHASE_E_DESIGN_challenge_law.md) | PHASE E DESIGN: THE CONSTITUTIONAL CHALLENGE & LAW |
| 2026-06-13 | [`plans/institutions/PHASE_E_DESIGN_frontend.md`](archive/2026-06/plans/institutions/PHASE_E_DESIGN_frontend.md) | PHASE E FRONTEND: 6 JUDICIARY SCREENS + COMPONENTS |
| 2026-06-13 | [`plans/institutions/PHASE_E_DESIGN_judiciary.md`](archive/2026-06/plans/institutions/PHASE_E_DESIGN_judiciary.md) | PHASE E DESIGN: THE JUDICIARY (STRUCTURE) |
| 2026-06-13 | [`plans/institutions/PHASE_E_PLAN.md`](archive/2026-06/plans/institutions/PHASE_E_PLAN.md) | CGA: Phase E: Judiciary & Law (detailed plan) |
| 2026-06-14 | [`plans/institutions/PHASE_G_IMPLEMENTATION_PLAN.md`](archive/2026-06/plans/institutions/PHASE_G_IMPLEMENTATION_PLAN.md) | PHASE G: Implementation Plan (Mirror Mesh · Earned Local Autonomy · Reach & Clients) |
| 2026-06-14 | [`plans/institutions/PHASE_G_MASTER_PLAN.md`](archive/2026-06/plans/institutions/PHASE_G_MASTER_PLAN.md) | CGA: Phase G Master Plan: Federated Adoption, Earned Autonomy & the Social Mesh |
| 2026-06-14 | [`plans/institutions/PHASE_G_PATRONI_HA_RUNBOOK.md`](archive/2026-06/plans/institutions/PHASE_G_PATRONI_HA_RUNBOOK.md) | Phase G: Patroni HA Runbook (the LEADERSHIP axis) |
| 2026-06-15 | [`plans/explorations/districting-toolkit-recalibration.md`](archive/2026-06/plans/explorations/districting-toolkit-recalibration.md) | Districting Toolkit & Autoseed Recalibration |
| 2026-06-17 | [`plans/phase-g-continuation/DECISIONS.md`](archive/2026-06/plans/phase-g-continuation/DECISIONS.md) | Phase G Continuation: Consolidated Operator Decisions |
| 2026-06-17 | [`plans/phase-g-continuation/ELEVATION-SECURITY-INPUTS.md`](archive/2026-06/plans/phase-g-continuation/ELEVATION-SECURITY-INPUTS.md) | Operator Vision: Elevation, HA, Adversarial Resistance & Mesh SSL (design inputs) |
| 2026-06-17 | [`plans/phase-g-continuation/G-OP-operator-mesh-identity.md`](archive/2026-06/plans/phase-g-continuation/G-OP-operator-mesh-identity.md) | DESIGN: Operator-to-Mesh Federated Identity Layer |
| 2026-06-17 | [`plans/phase-g-continuation/G-VER-legitimacy-gated-versioning.md`](archive/2026-06/plans/phase-g-continuation/G-VER-legitimacy-gated-versioning.md) | DESIGN: Peer Version Tracking & the Constitutional Upgrade-Agreement Protocol |
| 2026-06-17 | [`plans/phase-g-continuation/G3c-gui-adoption.md`](archive/2026-06/plans/phase-g-continuation/G3c-gui-adoption.md) | DESIGN: GUI-Driven Federation Adoption (Host + Join sides) |
| 2026-06-17 | [`plans/phase-g-continuation/G8b-transport-survival-mesh.md`](archive/2026-06/plans/phase-g-continuation/G8b-transport-survival-mesh.md) | Design: Multi-Transport "Survival Mesh" + Universal Bootstrap + Nearest-Node Routing |
| 2026-06-17 | [`plans/phase-g-continuation/IK-civic-org-powers-and-record.md`](archive/2026-06/plans/phase-g-continuation/IK-civic-org-powers-and-record.md) | Design: Legitimacy-Gated Civic Powers/Duties + Automated Maintenance of the Official Record |
| 2026-06-17 | [`plans/phase-g-continuation/INDEX.md`](archive/2026-06/plans/phase-g-continuation/INDEX.md) | Phase G Continuation: Design Round (synthesis) |
| 2026-06-17 | [`plans/phase-g-continuation/K3-social-layer-matrix.md`](archive/2026-06/plans/phase-g-continuation/K3-social-layer-matrix.md) | Social Layer as Matrix: Design Round (roadmap-letter recommendation: **Phase K-M, "The Mesh Commons"**) |
| 2026-06-17 | [`plans/phase-g-continuation/LM-fiscal-civic-stipend.md`](archive/2026-06/plans/phase-g-continuation/LM-fiscal-civic-stipend.md) | Design: A Player-Controllable Civic Stipend ("thank-you bump") for Operators, Moderators & Office-Holders |
| 2026-06-18 | [`plans/phase-g-continuation/G8b-CROSS-WAN-TWO-WAY-RUNBOOK.md`](archive/2026-06/plans/phase-g-continuation/G8b-CROSS-WAN-TWO-WAY-RUNBOOK.md) | G8b: Cross-WAN Two-Way Mesh Runbook (rig procedure) |
| 2026-06-18 | [`plans/phase-g-continuation/G8b-OVERLAY-EGRESS.md`](archive/2026-06/plans/phase-g-continuation/G8b-OVERLAY-EGRESS.md) | G8b: Container ⇄ Host ⇄ Overlay Egress (the two-way datapath) |
| 2026-06-19 | [`plans/phase-g-continuation/G-RIG-CAMPAIGN.md`](archive/2026-06/plans/phase-g-continuation/G-RIG-CAMPAIGN.md) | Phase G: Rig-Certification Campaign (roles · order · handoffs · halts) |
| 2026-06-19 | [`plans/phase-g-continuation/K1-IMPLEMENTATION-PLAN.md`](archive/2026-06/plans/phase-g-continuation/K1-IMPLEMENTATION-PLAN.md) | Phase K-1: The Civic Record Plane: Implementation Plan |
| 2026-06-19 | [`plans/phase-g-continuation/K3-IMPLEMENTATION-PLAN.md`](archive/2026-06/plans/phase-g-continuation/K3-IMPLEMENTATION-PLAN.md) | Phase K-3 "The Mesh Commons": Implementation Plan |
| 2026-06-19 | [`plans/phase-g-continuation/K3-MATRIX-RESEARCH-AND-DESIGN.md`](archive/2026-06/plans/phase-g-continuation/K3-MATRIX-RESEARCH-AND-DESIGN.md) | Matrix as the CGA Social Engine: Research & Design Round (Phase K-3 deepening) |
| 2026-06-19 | [`plans/phase-g-continuation/K3-N-RIG-CAMPAIGN.md`](archive/2026-06/plans/phase-g-continuation/K3-N-RIG-CAMPAIGN.md) | Phase K-3 (K3-N): Matrix Mesh Rig-Certification Campaign |
| 2026-06-19 | [`plans/phase-g-continuation/K3I-CARVEOUTS-FLIP-DESIGN.md`](archive/2026-06/plans/phase-g-continuation/K3I-CARVEOUTS-FLIP-DESIGN.md) | K3-I: The Carve-outs + the Legitimacy Flip + the Legal-Compliance Floor (build spec) |
| 2026-06-20 | [`plans/phase-g-continuation/MULTIBOX-CAMPAIGN-GK.md`](archive/2026-06/plans/phase-g-continuation/MULTIBOX-CAMPAIGN-GK.md) | Multibox Campaign: Phase G + Phase K (the coordinated three-actor runbook) |
| 2026-06-21 | [`plans/institutions/PHASE_G_V2_TAILNET_RUNBOOK.md`](archive/2026-06/plans/institutions/PHASE_G_V2_TAILNET_RUNBOOK.md) | Phase G: Headscale / Tailscale tailnet: the overlay-transport runbook |
| 2026-06-27 | [`plans/phase-g-continuation/MESH-ROLES-AND-CHANNELS-OF-TRUST.md`](archive/2026-06/plans/phase-g-continuation/MESH-ROLES-AND-CHANNELS-OF-TRUST.md) | Mesh Roles & Channels of Trust: Design Doc |
| 2026-06-27 | [`plans/phase-g-continuation/OPERATOR-ROLES-AND-CONSOLE-DESIGN.md`](archive/2026-06/plans/phase-g-continuation/OPERATOR-ROLES-AND-CONSOLE-DESIGN.md) | Operator Roles & Mesh Reach: Consolidated Design (2026-06-21) |

### 2026-07 (60 files)

| Last changed | File (old path under `docs/`) | Title |
|---|---|---|
| 2026-07-01 | [`plans/mockups-v3-wiring/WIRING_PLAN.md`](archive/2026-07/plans/mockups-v3-wiring/WIRING_PLAN.md) | v3 Mockup Wiring: Gap Matrix + Phased Plan |
| 2026-07-02 | [`plans/mockups-v3-wiring/MASTER_PLAN.md`](archive/2026-07/plans/mockups-v3-wiring/MASTER_PLAN.md) | MASTER PLAN: from the v3 contract to a testable World of Statecraft |
| 2026-07-02 | [`plans/mockups-v3-wiring/OVERNIGHT_RUN_2026-07-02.md`](archive/2026-07/plans/mockups-v3-wiring/OVERNIGHT_RUN_2026-07-02.md) | Overnight run: 2026-07-02 (Phases 0–4 built) |
| 2026-07-02 | [`plans/mockups-v3-wiring/PHASE_4_DESIGN_peerage.md`](archive/2026-07/plans/mockups-v3-wiring/PHASE_4_DESIGN_peerage.md) | Phase 4 design note: one process to peerage |
| 2026-07-05 | [`plans/mockups-v3-wiring/PHASE_5_DESIGN_mapper.md`](archive/2026-07/plans/mockups-v3-wiring/PHASE_5_DESIGN_mapper.md) | Phase 5 design note: the manual district mapper, operational |
| 2026-07-25 | [`FRESH-NODE-START-CLOUD.md`](archive/2026-07/FRESH-NODE-START-CLOUD.md) | Run a node in the cloud |
| 2026-07-25 | [`plans/CGA_PHASE_G_AND_BEYOND_ROADMAP.md`](archive/2026-07/plans/CGA_PHASE_G_AND_BEYOND_ROADMAP.md) | CGA: Phase G and Beyond: Roadmap & Architecture Charter |
| 2026-07-25 | [`plans/docs-recon/BUILT_INVENTORY_EVIDENCE.md`](archive/2026-07/plans/docs-recon/BUILT_INVENTORY_EVIDENCE.md) | BUILT INVENTORY: Evidence Appendix (machine-generated, 2026-07-25) |
| 2026-07-25 | [`plans/docs-recon/DELTA_DELIVERABLES_MASTER.md`](archive/2026-07/plans/docs-recon/DELTA_DELIVERABLES_MASTER.md) | Delta Deliverables Master: delegation & orchestration ledger |
| 2026-07-25 | [`plans/docs-recon/DELTA_INVENTORY.md`](archive/2026-07/plans/docs-recon/DELTA_INVENTORY.md) | Delta Inventory: The Three Authorities vs Built Reality |
| 2026-07-25 | [`plans/docs-recon/PHASE_LEDGER_A_TO_O.md`](archive/2026-07/plans/docs-recon/PHASE_LEDGER_A_TO_O.md) | Phase Ledger A → O: the complete recounting (2026-07-24) |
| 2026-07-25 | [`plans/docs-recon/REVIEW_ROUND_2.md`](archive/2026-07/plans/docs-recon/REVIEW_ROUND_2.md) | Review Round 2: plan deliverables (2026-07-25) |
| 2026-07-25 | [`plans/economy/ECONOMY_AUDIT_PLAN.md`](archive/2026-07/plans/economy/ECONOMY_AUDIT_PLAN.md) | Economy Engine (Phases L + M): Audit Plan |
| 2026-07-25 | [`plans/economy/ECONOMY_ENGINE_PLAN.md`](archive/2026-07/plans/economy/ECONOMY_ENGINE_PLAN.md) | Economy Engine: Phases L + M: Design |
| 2026-07-25 | [`plans/education/K2_CURRICULUM.md`](archive/2026-07/plans/education/K2_CURRICULUM.md) | K2: Curriculum Map |
| 2026-07-25 | [`plans/education/K2_FACTION_CORRECTION.md`](archive/2026-07/plans/education/K2_FACTION_CORRECTION.md) | K2: Teaching Corrections (the fleet's corrected-wording list) |
| 2026-07-25 | [`plans/i18n/EXTRACTION_AUDIT.md`](archive/2026-07/plans/i18n/EXTRACTION_AUDIT.md) | Extraction audit: hardcoded user-facing strings |
| 2026-07-25 | [`plans/i18n/TRANSLATION_SCALING_PLAN.md`](archive/2026-07/plans/i18n/TRANSLATION_SCALING_PLAN.md) | Translation Scaling Plan: Phase N string layer (2026-07-25) |
| 2026-07-25 | [`plans/launch/AZURE_BRINGUP_PLAN.md`](archive/2026-07/plans/launch/AZURE_BRINGUP_PLAN.md) | Azure Bring-Up Plan: GitHub to an online node |
| 2026-07-25 | [`plans/scaling/INSTITUTION_SCALING_PLAN.md`](archive/2026-07/plans/scaling/INSTITUTION_SCALING_PLAN.md) | Institution Scaling Plan: provisioning the planet's institutions and rooms |
| 2026-07-25 | [`plans/simworld/SIM_SCALING_PLAN.md`](archive/2026-07/plans/simworld/SIM_SCALING_PLAN.md) | Simulated World Scaling Plan: the Attained instance (Phase O) |
| 2026-07-25 | [`plans/ui/TOUR_ACT_COVERAGE.md`](archive/2026-07/plans/ui/TOUR_ACT_COVERAGE.md) | What you'll actually see if you walk the tour today |
| 2026-07-26 | [`FRESH-NODE-START.md`](archive/2026-07/FRESH-NODE-START.md) | Start a fresh node and join the mesh: the simple guide |
| 2026-07-26 | [`plans/TWO_INSTANCES_AND_THE_ROAD_TO_ALPHA.md`](archive/2026-07/plans/TWO_INSTANCES_AND_THE_ROAD_TO_ALPHA.md) | Two instances, and the road to alpha |
| 2026-07-26 | [`plans/coalition/PHASE_J_PLAN.md`](archive/2026-07/plans/coalition/PHASE_J_PLAN.md) | Phase J: The Coalition as Organization: build plan |
| 2026-07-26 | [`plans/docs-recon/BUILT_INVENTORY.md`](archive/2026-07/plans/docs-recon/BUILT_INVENTORY.md) | BUILT INVENTORY: The Definitive Code-Level Audit (2026-07-25) |
| 2026-07-26 | [`plans/docs-recon/OPERATOR_QUEUE.md`](archive/2026-07/plans/docs-recon/OPERATOR_QUEUE.md) | Operator Queue: open decisions |
| 2026-07-26 | [`plans/fleet/GIT_WORKTREES_PROPOSAL.md`](archive/2026-07/plans/fleet/GIT_WORKTREES_PROPOSAL.md) | Per-lane git worktrees: proposal |
| 2026-07-26 | [`plans/playtest/DEV_TIME_AND_ROLE_CONTROLS.md`](archive/2026-07/plans/playtest/DEV_TIME_AND_ROLE_CONTROLS.md) | Dev time and role controls: the spec |
| 2026-07-26 | [`plans/playtest/PLAYTEST_WORKSHEET.md`](archive/2026-07/plans/playtest/PLAYTEST_WORKSHEET.md) | The Playtest Worksheet |
| 2026-07-28 | [`plans/docs-recon/WHAT_IS_ACTUALLY_BUILT.md`](archive/2026-07/plans/docs-recon/WHAT_IS_ACTUALLY_BUILT.md) | What is actually built: the honest inventory |
| 2026-07-28 | [`plans/playtest/DEMO_MODE_D4_D5_NOTES.md`](archive/2026-07/plans/playtest/DEMO_MODE_D4_D5_NOTES.md) | Demo mode: D4/D5 design notes + the D6 re-scope |
| 2026-07-28 | [`plans/playtest/WALK_FINDINGS.md`](archive/2026-07/plans/playtest/WALK_FINDINGS.md) | Walk findings: the operator's walk, digital log |
| 2026-07-28 | [`plans/ui/V3_GAP_MATRIX.md`](archive/2026-07/plans/ui/V3_GAP_MATRIX.md) | V3 Gap Matrix: the app measured against the 107-screen specification |
| 2026-07-28 | [`plans/ui/V3_SYNTHESIS_CHARTER.md`](archive/2026-07/plans/ui/V3_SYNTHESIS_CHARTER.md) | V3 Synthesis Charter: make the app BE the v3 mockups |
| 2026-07-29 | [`plans/docs-recon/FLEET_CONTEXT.md`](archive/2026-07/plans/docs-recon/FLEET_CONTEXT.md) | Fleet Context: the standing brief |
| 2026-07-29 | [`plans/economy/DESIGN_ROUND_2.md`](archive/2026-07/plans/economy/DESIGN_ROUND_2.md) | The Economy Design Round: Round 2 |
| 2026-07-29 | [`plans/education/K2_ENGINE_PLAN.md`](archive/2026-07/plans/education/K2_ENGINE_PLAN.md) | K2: Education Engine Plan (the graded half) |
| 2026-07-29 | [`plans/i18n/waves/flows.md`](archive/2026-07/plans/i18n/waves/flows.md) | Wave doc: wiring registry/flows.js to i18n (lane 6 / lane 15) |
| 2026-07-29 | [`plans/i18n/waves/video-player-port.md`](archive/2026-07/plans/i18n/waves/video-player-port.md) | Wave 4: the multi-track video player, app-ported (lane 5) |
| 2026-07-29 | [`plans/launch/CLOUD_REHEARSAL_RUNBOOK.md`](archive/2026-07/plans/launch/CLOUD_REHEARSAL_RUNBOOK.md) | Cloud bring-up rehearsal: dry checklist |
| 2026-07-29 | [`plans/launch/DEMO_MESH_TIME_COORDINATION.md`](archive/2026-07/plans/launch/DEMO_MESH_TIME_COORDINATION.md) | Demo-mesh time coordination: design note (NOT BUILT) |
| 2026-07-29 | [`plans/launch/DNS_BROKER_FUTURES.md`](archive/2026-07/plans/launch/DNS_BROKER_FUTURES.md) | DNS broker futures: budget rails · DDNS · wildcard (design notes, NOT BUILT) |
| 2026-07-29 | [`plans/scaling/ACTIVATION_SCALE_REDESIGN.md`](archive/2026-07/plans/scaling/ACTIVATION_SCALE_REDESIGN.md) | Activation & scale: the R-B redesign (DESIGN ONLY) |
| 2026-07-29 | [`plans/scaling/AMEND_SETTING_WALK.md`](archive/2026-07/plans/scaling/AMEND_SETTING_WALK.md) | Walk journey: amend a constitutional setting (R-C) |
| 2026-07-29 | [`plans/scaling/B4_HULL_ISLAND_VALIDATION.md`](archive/2026-07/plans/scaling/B4_HULL_ISLAND_VALIDATION.md) | B4 hull-island method: technical validation (lane 1, Wave 3) |
| 2026-07-29 | [`plans/scaling/LIVE_ROOM_STORE_CONTRACT.md`](archive/2026-07/plans/scaling/LIVE_ROOM_STORE_CONTRACT.md) | The live-room freshness store: CONTRACT (desk review BEFORE composition) |
| 2026-07-29 | [`plans/scaling/RANKEDBALLOT_LIVEAGGREGATE_SPEC.md`](archive/2026-07/plans/scaling/RANKEDBALLOT_LIVEAGGREGATE_SPEC.md) | RankedBallot liveAggregate: build spec (hand-off, cold-start ready) |
| 2026-07-29 | [`plans/scaling/TYPE_B_DISTRICT_MAPPER_DESIGN.md`](archive/2026-07/plans/scaling/TYPE_B_DISTRICT_MAPPER_DESIGN.md) | Type B District Mapper: Wave 3 design brief (lane 1) |
| 2026-07-29 | [`plans/simworld/ATLAS_DESIGN.md`](archive/2026-07/plans/simworld/ATLAS_DESIGN.md) | ATLAS_DESIGN: the public world-metrics surface |
| 2026-07-29 | [`plans/simworld/R_A_OBSERVANCE.md`](archive/2026-07/plans/simworld/R_A_OBSERVANCE.md) | R-A observance in the simulated-world engine |
| 2026-07-29 | [`plans/simworld/SERVICE_SCALE_FORMULA.md`](archive/2026-07/plans/simworld/SERVICE_SCALE_FORMULA.md) | SERVICE_SCALE_FORMULA: how much institution a place gets, and how it grows into it |
| 2026-07-29 | [`plans/ui/DESK_LEDGER.md`](archive/2026-07/plans/ui/DESK_LEDGER.md) | The desk ledger: rolling fleet record (formerly WAVE2_QUEUE.md) |
| 2026-07-29 | [`plans/ui/L6W4_SCREEN_GAP_PLAN.md`](archive/2026-07/plans/ui/L6W4_SCREEN_GAP_PLAN.md) | L6W4: screen gap analysis & build plan |
| 2026-07-29 | [`plans/ui/L6W5_ATLAS_A11Y_FINDINGS.md`](archive/2026-07/plans/ui/L6W5_ATLAS_A11Y_FINDINGS.md) | Atlas a11y review: L6W5 ③ (findings for lane 4) |
| 2026-07-29 | [`plans/ui/UI_CLI_PARITY_INVENTORY.md`](archive/2026-07/plans/ui/UI_CLI_PARITY_INVENTORY.md) | UI <-> CLI Parity Inventory: the standing order's debt, sized |
| 2026-07-29 | [`plans/ui/UI_PUNCHLIST.md`](archive/2026-07/plans/ui/UI_PUNCHLIST.md) | UI punchlist: findings held for after the walk |
| 2026-07-29 | [`plans/ui/V3_SYNTHESIS_PLAN.md`](archive/2026-07/plans/ui/V3_SYNTHESIS_PLAN.md) | V3 Synthesis Plan: making the app BE the v3 mockups |
| 2026-07-29 | [`plans/ui/WAVE4_STANDING_ORDERS.md`](archive/2026-07/plans/ui/WAVE4_STANDING_ORDERS.md) | Wave 4 standing orders: the road to a tested, playable game |
| 2026-07-29 | [`plans/ui/WAVE5_STANDING_ORDERS.md`](archive/2026-07/plans/ui/WAVE5_STANDING_ORDERS.md) | Wave 5 standing orders: the finish line to a tested, playable game |

### 2026-08 (8 files)

| Last changed | File (old path under `docs/`) | Title |
|---|---|---|
| 2026-08-01 | [`plans/etl/GEODATA_PULL_ENGINE_PLAN.md`](archive/2026-08/plans/etl/GEODATA_PULL_ENGINE_PLAN.md) | Geodata Pull Engine: Design Plan (2026-07-20) |
| 2026-08-04 | [`plans/scaling/INSTITUTION_SCALING_COURTS_ADDENDUM.md`](archive/2026-08/plans/scaling/INSTITUTION_SCALING_COURTS_ADDENDUM.md) | Institution Scaling: Courts, the Map Question, and the Type B Constitutional Options |
| 2026-08-04 | [`plans/scaling/SETUP_SCALING_PARADIGM_AUDIT.md`](archive/2026-08/plans/scaling/SETUP_SCALING_PARADIGM_AUDIT.md) | Setup-Scale Systems: ETL Paradigm Audit and Integration Plan |
| 2026-08-04 | [`plans/scaling/SETUP_WIZARD_FIELD_NOTES.md`](archive/2026-08/plans/scaling/SETUP_WIZARD_FIELD_NOTES.md) | Setup Wizard: Field Notes (captured bugs for the integration refactor) |
| 2026-08-04 | [`plans/scaling/TYPE_A_MAPPER_PERFORMANCE_PLAN.md`](archive/2026-08/plans/scaling/TYPE_A_MAPPER_PERFORMANCE_PLAN.md) | Type A Mapper: Cheap Equivalence Plan |
| 2026-08-04 | [`plans/scaling/TYPE_B_MAPPER_PLAN.md`](archive/2026-08/plans/scaling/TYPE_B_MAPPER_PLAN.md) | Type B Mapper: Integration Plan and Cheap-Equivalence Review |
| 2026-08-29 | [`plans/launch/CLOUD_BURST_SCALING.md`](archive/2026-08/plans/launch/CLOUD_BURST_SCALING.md) | Cloud Burst Scaling (research record, 2026-08-29) |
| 2026-08-29 | [`plans/launch/RESOURCE_DERIVATION_AUDIT.md`](archive/2026-08/plans/launch/RESOURCE_DERIVATION_AUDIT.md) | Resource Derivation Audit (2026-08-29) |

### 2026-09 (5 files)

| Last changed | File (old path under `docs/`) | Title |
|---|---|---|
| 2026-09-10 | [`plans/education/K2_RETIRED_candidate-profile.md`](archive/2026-09/plans/education/K2_RETIRED_candidate-profile.md) | K2: RETIRED copy: elections/candidate-profile |
| 2026-09-12 | [`ASTRA_INITIAL_REVIEW_2026-09-12.md`](archive/2026-09/ASTRA_INITIAL_REVIEW_2026-09-12.md) | World of Statecraft: initial review |
| 2026-09-13 | [`plans/economy/ECONOMY_PROP_CONTRACT.md`](archive/2026-09/plans/economy/ECONOMY_PROP_CONTRACT.md) | Economy: Inertia prop contract (v1) |
| 2026-09-14 | [`demo/D1_REHEARSAL_PLAN.md`](archive/2026-09/demo/D1_REHEARSAL_PLAN.md) | D1: Final rehearsal plan (prepare-only) |
| 2026-09-14 | [`plans/i18n/MASTER_EXPORT.md`](archive/2026-09/plans/i18n/MASTER_EXPORT.md) | Master string export and import (LG-0) |
