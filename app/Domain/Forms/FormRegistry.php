<?php

namespace App\Domain\Forms;

use InvalidArgumentException;

/**
 * Canonical registry of the constitutional forms — 133 total (pinned in tests/Feature/AuditChainSmokeTest.php): the 103 Template forms +
 * F-ELB-008 (Manual District Draw, Phase H) + the Phase K-1 civic-commons trio
 * F-SOC-001/002/003 (public square / halls testimony / carve-out removal) + the Phase K-3
 * F-SOC-004 (M-5 physical-law legal-compliance removal, operator-plane) + the Phase M
 * economy write path F-IND-022/023/024 + F-IND-019 (Work Application) + F-ORG-009
 * (Internal Restructuring) + the Phase K-2 education pair F-EDU-001/002 (training
 * completion / material publication, operator ruling 6) + the Economy Design
 * Round 2 build: F-ORG-008 (Organization Market Participation — share issuance)
 * + F-IND-020 (Resident Agreement — person-to-person / N-party agreements +
 * clause redlines) + the Wave 4 economy build F-IND-021 (Share Trade —
 * holder-to-holder secondary share resale on the exchange), F-CHR-005/006
 * (committee meeting lifecycle), F-ORG-010 (joint board-chair participation), F-LEG-037/038 (judicial nomination authorization and committee designation), the EO-5 individual-endorsement pair F-IND-025/026 (an individual's own public endorsement of a candidacy, and its withdrawal — distinct from the secret approval vote and from the organization endorsement handshake), and the IO-1 case-lifecycle quartet F-JDG-011/012/013/014 (hearing order, deliberation order, dismissal order, motion/evidence ruling — operator ruling 2026-09-13, case-lifecycle-controls-shape A; the VERDICT stays a CaseService transition, not a form), and the IO-2 appeal form F-IND-027 (Appeal Filing — a party appeals a decided/sentenced judgement to the parent judiciary or the same court en banc; the appellate outcome rides on the appeal panel's F-JDG-003 opinion; operator ruling 2026-09-13, appeals-workflow-rules = B), and the IO-5 form F-ORG-011 (Staff Delegation — the organization agent grants/revokes a coarse task bucket to a named person; the delegate derives R-31 and holds no constitutional office; operator ruling 2026-09-13, org-staff-delegation-model = A).
 *
 * Source of truth: CGA_Constitutional_Roles_Forms_Chart.xlsx sheet
 * "3. Forms Catalog" (transcribed in docs/archive/2026-06/plans/institutions/
 * EXPLORE_registry.md §B), counts: IND 17 · CAN 3 · ORG 7 · ELB 6 ·
 * LEG 36 · SPK 9 · CHR 4 · EXE 5 · BOG 2 · JDG 10 · ADV 4 = 103.
 *
 * The registry is a constitutional artifact versioned with code (like the
 * hardened rules) — a plain PHP array, never a DB table. `audit_log.ref`
 * always stores the canonical ID; aliases are resolved on the way in.
 *
 * ALIAS RESOLUTION (mockups/MANIFEST.md §1). Two distinct classes:
 *
 * 1. PURE ALIASES — IDs that do not exist in the canonical catalog at all
 *    (prefix drift in the Workflows Catalog). These resolve automatically
 *    in canonical(): F-COM-001..004 → F-CHR-001..004, F-GOV-001/002 →
 *    F-BOG-001/002.
 *
 * 2. CATALOG DRIFT — stale references where the drifted ID is ITSELF a
 *    different canonical form (e.g. workflows cite "F-LEG-034" for the
 *    removal vote, which is canonically F-LEG-022, while F-LEG-034 is
 *    canonically Referendum Act Modification). These can NEVER be
 *    auto-rewritten: canonical() must not silently turn a valid filing of
 *    one form into a filing of another (resolving the chain F-LEG-022 →
 *    023 → 024 → 025 would collapse four distinct forms into one). They
 *    are recorded in CATALOG_DRIFT, scoped to where the Workflows Catalog
 *    uses them, and surfaced via meta()['catalog_drift'] for display —
 *    matching the mockups' "form name first, ID second" rule so drift can
 *    never mislead a reader.
 *
 * canonical() therefore resolves: canonical ID → itself; pure alias →
 * canonical target; anything else → InvalidArgumentException.
 */
class FormRegistry
{
    /**
     * All 133 canonical forms: id => [name, roles allowed to file].
     * Roles per the catalog's "Filed by" column; 'roles' lists the role
     * codes whose holders may file (any one suffices). F-IND-006 is
     * additionally system-filed (see its handler's systemOnly()).
     */
    public const FORMS = [
        // Operator-set nomination authority, 2026-09-13. F-LEG-021 remains consent.
        'F-LEG-037' => ['name' => 'Judicial Nomination Proposal', 'roles' => ['R-09', 'R-10', 'R-11']],
        'F-LEG-038' => ['name' => 'Judicial Committee Designation', 'roles' => ['R-09', 'R-10']],
        // ── F-IND — Individual Forms (18) ───────────────────────────────────
        'F-IND-001' => ['name' => 'Individual Registration',                    'roles' => ['R-01']],
        'F-IND-002' => ['name' => 'Profile Management',                         'roles' => ['R-01']],
        'F-IND-003' => ['name' => 'Residency Declaration',                      'roles' => ['R-01']],
        'F-IND-004' => ['name' => 'Identity Verification Submission',           'roles' => ['R-01']],
        'F-IND-005' => ['name' => 'GPS Residency Ping',                         'roles' => ['R-01']],
        'F-IND-006' => ['name' => 'Residency Verification Confirmation',        'roles' => ['R-02']],
        'F-IND-007' => ['name' => 'Ballot Submission (Ranked Choice)',          'roles' => ['R-04']],
        'F-IND-008' => ['name' => 'Referendum Vote',                            'roles' => ['R-04']],
        'F-IND-009' => ['name' => 'Petition Creation',                          'roles' => ['R-05']],
        'F-IND-010' => ['name' => 'Petition Signature',                         'roles' => ['R-03']],
        'F-IND-011' => ['name' => 'Candidacy Registration',                     'roles' => ['R-03']],
        'F-IND-012' => ['name' => 'Organization Registration',                  'roles' => ['R-03']],
        'F-IND-013' => ['name' => 'Organization Membership Application',        'roles' => ['R-01']],
        'F-IND-014' => ['name' => 'Worker Registration',                        'roles' => ['R-01']],
        'F-IND-015' => ['name' => 'Advocate Registration',                      'roles' => ['R-03']],
        'F-IND-016' => ['name' => 'Constitutional Challenge Filing',            'roles' => ['R-03']],
        'F-IND-017' => ['name' => 'Civil/Criminal Case Filing',                 'roles' => ['R-03', 'R-21']],
        // F-IND-019 — the labor board's citizen door (ECONOMY_ENGINE_PLAN
        // §5.2, reserved there since M-2 shipped). Applying is the worker's
        // own act on the market surface; the HIRE it can lead to is the
        // separate F-IND-014 chain, which acceptance files. Minted 2026-07-29
        // with the request-detail page (Wave 2 item 2) — the page needed a
        // door and a bare POST→service would be a second write path.
        'F-IND-019' => ['name' => 'Work Application',                           'roles' => ['R-01']],
        // F-IND-020 — Resident Agreement (Design Round 2 ③; the #9 reversal).
        // The citizen door for the consent plane: person-to-person / N-party
        // agreements AND the clause-redline actions on any agreement the actor
        // is a party to (Art. I, freedom to contract on a floor no clause can
        // lower). Takes the reserved-but-free F-IND-020 slot; the stale
        // "Assistance Request" reservation moves to a later free id when built.
        'F-IND-020' => ['name' => 'Resident Agreement',                         'roles' => ['R-01']],
        // F-IND-021 — Share Trade (Wave 4 ②; operator ruled the mint 2026-07-29).
        // Holder-to-holder equity RESALE on the exchange: offer / buy / cancel.
        // A person trading their OWN shares is an INDIVIDUAL act (R-01), not an
        // org-agent act — so it is F-IND, not an F-ORG-008 action. Units move on
        // the named ownership plane (Ruling B); money on the pseudonymous
        // account plane; the two never join. Takes the reserved-but-free
        // F-IND-021 slot (the stale "Assistance Request" reservation was already
        // displaced by F-IND-020 and moves to a later free id when built).
        'F-IND-021' => ['name' => 'Share Trade',                                 'roles' => ['R-01']],
        // Phase M — the economy's write path. Until these existed the
        // economy could be READ and not acted in: every service was built,
        // tested and driven end to end by institutions:demo-treasury, with
        // no constitutional door. Art. I (economic freedom, freedom to
        // contract) + Art. III §5 (the Open Market).
        'F-IND-022' => ['name' => 'Marketplace Listing / Order',                'roles' => ['R-01']],
        'F-IND-023' => ['name' => 'Funds Transfer',                             'roles' => ['R-01']],
        'F-IND-024' => ['name' => 'Asset Registration / Transfer',              'roles' => ['R-01']],
        // F-IND-025/026 — EO-5 individual endorsement pair. A resident's OWN
        // public act of support for a candidacy (default private, opt-in
        // public) and its withdrawal. R-04 (voter) is the filer — Art. I's
        // absolute right. NOT the secret approval vote, NOT the org handshake.
        'F-IND-025' => ['name' => 'Individual Endorsement',                     'roles' => ['R-04']],
        'F-IND-026' => ['name' => 'Individual Endorsement Withdrawal',          'roles' => ['R-04']],
        // F-IND-027 — Appeal Filing (IO-2; operator ruling 2026-09-13,
        // appeals-workflow-rules = B). A party to a decided/sentenced case
        // appeals the judgement; the appeal is a NEW linked case heard by the
        // parent judiciary (or the same court en banc). Association standing,
        // the same R-03/R-21 gate a case filing uses; the handler also checks
        // the actor is a party to the original. Criminal appeals affirm or
        // vacate only — no re-trial (Art. II §8).
        'F-IND-027' => ['name' => 'Appeal Filing',                              'roles' => ['R-03', 'R-21']],

        // ── F-CAN — Candidate Forms (3) ─────────────────────────────────────
        'F-CAN-001' => ['name' => 'Campaign Profile Setup',                     'roles' => ['R-06']],
        'F-CAN-002' => ['name' => 'Endorsement Request',                        'roles' => ['R-06']],
        'F-CAN-003' => ['name' => 'Candidacy Withdrawal',                       'roles' => ['R-06']],

        // ── F-ORG — Organization Agent Forms (7) ────────────────────────────
        'F-ORG-001' => ['name' => 'Organization Profile Management',            'roles' => ['R-23']],
        'F-ORG-002' => ['name' => 'Candidate Endorsement Grant',                'roles' => ['R-23']],
        'F-ORG-003' => ['name' => 'Board Election Administration',              'roles' => ['R-23']],
        'F-ORG-004' => ['name' => 'Worker Board Election Administration',       'roles' => ['R-23']],
        'F-ORG-005' => ['name' => 'Ownership Transfer Initiation',              'roles' => ['R-23']],
        'F-ORG-006' => ['name' => 'Public-Private Conversion Request',          'roles' => ['R-23', 'R-09']],
        'F-ORG-007' => ['name' => 'Organization Dissolution',                   'roles' => ['R-23']],
        // F-ORG-008 — the org economy's ACTS door (Design Round 2; operator
        // ruling 2026-07-29). POLICY dials ride F-ORG-001; world-changing acts
        // ride here. First action: issue_shares (equity, Art. III §5 — never a
        // currency, never money). Action-dispatched, like F-ORG-001.
        'F-ORG-008' => ['name' => 'Organization Market Participation',          'roles' => ['R-23']],
        // F-ORG-009 — internal restructuring (Wave 2 item 6b). The OWNERS'
        // act, deliberately not an agent form: consent is per stake holder,
        // thresholds per the CURRENT structure's own rules. R-01 proves
        // personhood; the stake gate lives in OrgRestructureService.
        'F-ORG-009' => ['name' => 'Internal Restructuring',                     'roles' => ['R-01']],
        // Joint chair participation by a current board member (WF-ORG-05).
        // This is separate from the agent's owner/worker election administration.
        'F-ORG-010' => ['name' => 'Board Chair Election',                       'roles' => ['R-01']],
        // F-ORG-011 — scoped staff delegation (IO-5, operator ruling
        // 2026-09-13 · org-staff-delegation-model = A). The AGENT (R-23) grants
        // and revokes a coarse task bucket for a named person; grant/revoke are
        // audited acts and never themselves delegable. R-31 (org delegate)
        // derives from the resulting active grant and confers NO office.
        'F-ORG-011' => ['name' => 'Staff Delegation',                           'roles' => ['R-23']],
        // Lane org-proceedings (W-0699): the own proceedings of an organization or a household.
        // A member's motion and vote, a recorded meeting, and an internal dispute heard by members.
        // The body's own business: no office, no clock, no court. The gate lives in BodyProceedings.
        'F-ORG-012' => ['name' => 'Internal Motion',                            'roles' => ['R-01']],
        'F-ORG-013' => ['name' => 'Internal Meeting',                           'roles' => ['R-01']],
        'F-ORG-014' => ['name' => 'Internal Dispute',                           'roles' => ['R-01']],

        // ── F-ELB — Election Board Forms (6) ────────────────────────────────
        'F-ELB-001' => ['name' => 'Election Scheduling Order',                  'roles' => ['R-08']],
        'F-ELB-002' => ['name' => 'Candidate Validation',                       'roles' => ['R-08']],
        'F-ELB-003' => ['name' => 'Subdivision Boundary Drawing',               'roles' => ['R-08']],
        'F-ELB-004' => ['name' => 'Election Results Certification',             'roles' => ['R-08']],
        'F-ELB-005' => ['name' => 'Petition Signature Audit',                   'roles' => ['R-08']],
        'F-ELB-006' => ['name' => 'Recount/Audit Order',                        'roles' => ['R-08']],
        'F-ELB-008' => ['name' => 'Manual District Draw',                       'roles' => ['R-08']],

        // ── F-LEG — Legislative Representative Forms (36) ───────────────────
        'F-LEG-001' => ['name' => 'Oath of Office / Seating Acceptance',        'roles' => ['R-09']],
        'F-LEG-002' => ['name' => 'Attendance Registration',                    'roles' => ['R-09']],
        'F-LEG-003' => ['name' => 'Bill Introduction',                          'roles' => ['R-09']],
        'F-LEG-004' => ['name' => 'Floor Vote',                                 'roles' => ['R-09']],
        'F-LEG-005' => ['name' => 'Committee Vote',                             'roles' => ['R-11']],
        'F-LEG-006' => ['name' => 'Public Record Statement',                    'roles' => ['R-09']],
        'F-LEG-007' => ['name' => 'Motion Submission',                          'roles' => ['R-09']],
        'F-LEG-008' => ['name' => 'Speaker Nomination/Election Vote',           'roles' => ['R-09']],
        'F-LEG-009' => ['name' => 'Committee Creation Act',                     'roles' => ['R-09']],
        'F-LEG-010' => ['name' => 'Committee Preference Ranking',               'roles' => ['R-09']],
        'F-LEG-011' => ['name' => 'Committee Chair/Alternate Vote',             'roles' => ['R-09']],
        'F-LEG-012' => ['name' => 'Election Board Creation Act',                'roles' => ['R-09']],
        'F-LEG-013' => ['name' => 'Administrative Office Creation Act',         'roles' => ['R-09']],
        'F-LEG-014' => ['name' => 'Executive Committee Delegation Act',         'roles' => ['R-09']],
        'F-LEG-015' => ['name' => 'Executive Office Creation/Conversion Act',   'roles' => ['R-09']],
        'F-LEG-016' => ['name' => 'Department Creation Act',                    'roles' => ['R-09']],
        'F-LEG-017' => ['name' => 'Judiciary Creation Act',                     'roles' => ['R-09']],
        'F-LEG-018' => ['name' => 'Judiciary Conversion Act',                   'roles' => ['R-09']],
        'F-LEG-019' => ['name' => 'Common Good Corporation Creation Act',       'roles' => ['R-09']],
        'F-LEG-020' => ['name' => 'Board of Governors Consent Vote',            'roles' => ['R-09']],
        'F-LEG-021' => ['name' => 'Judicial Nomination Consent Vote',           'roles' => ['R-09']],
        'F-LEG-022' => ['name' => 'Removal/Impeachment/Censure/Expulsion Vote', 'roles' => ['R-09']],
        'F-LEG-023' => ['name' => 'Referendum Delegation Vote',                 'roles' => ['R-09']],
        'F-LEG-024' => ['name' => 'Emergency Powers Declaration Vote',          'roles' => ['R-09']],
        'F-LEG-025' => ['name' => 'Emergency Powers Renewal Vote',              'roles' => ['R-09']],
        'F-LEG-026' => ['name' => 'Monopoly Acquisition Vote',                  'roles' => ['R-09']],
        'F-LEG-027' => ['name' => 'CGC Reorganization/Sale Vote',               'roles' => ['R-09']],
        'F-LEG-028' => ['name' => 'Cultural Institution Recognition Vote',      'roles' => ['R-09']],
        'F-LEG-029' => ['name' => 'Union Formation/Join Vote',                  'roles' => ['R-09']],
        'F-LEG-030' => ['name' => 'Disintermediation Vote',                     'roles' => ['R-09']],
        'F-LEG-031' => ['name' => 'Amendable Setting Change (via Bill)',        'roles' => ['R-09']],
        'F-LEG-032' => ['name' => 'Rules of Order Adoption',                    'roles' => ['R-09']],
        'F-LEG-033' => ['name' => 'Ethics Code Adoption',                       'roles' => ['R-09']],
        'F-LEG-034' => ['name' => 'Referendum Act Modification Vote',           'roles' => ['R-09']],
        'F-LEG-035' => ['name' => 'Judiciary Override Vote',                    'roles' => ['R-09']],
        'F-LEG-036' => ['name' => 'Vacancy Declaration',                        'roles' => ['R-09', 'R-10']],
        'F-LEG-039' => ['name' => 'Budget Act',                                 'roles' => ['R-09']],
        // Lane middle-layer (W-0710): the closing of a dissolved middle layer, one bounded batch per
        // filing. System-filed only (the closing job), so no role.
        'F-LEG-048' => ['name' => 'Middle Layer Closing Step',                  'roles' => []],

        // ── F-SPK — Speaker Forms (9) ───────────────────────────────────────
        'F-SPK-001' => ['name' => 'Session Call / Opening',                     'roles' => ['R-10']],
        'F-SPK-002' => ['name' => 'Agenda Setting',                             'roles' => ['R-10']],
        'F-SPK-003' => ['name' => 'Quorum Count Publication',                   'roles' => ['R-10']],
        'F-SPK-004' => ['name' => 'Tie-Breaking Vote',                          'roles' => ['R-10']],
        'F-SPK-005' => ['name' => 'Committee Assignment Administration',        'roles' => ['R-10']],
        'F-SPK-006' => ['name' => 'Member Priority Communication Facilitation', 'roles' => ['R-10']],
        'F-SPK-007' => ['name' => 'Impeachment/Censure/Expulsion Presiding',    'roles' => ['R-10']],
        'F-SPK-008' => ['name' => 'Attendance Compulsion Order',                'roles' => ['R-10']],
        'F-SPK-009' => ['name' => 'Session Minutes Publication',                'roles' => ['R-10', 'R-29']],
        // Lane minutes-rooms (W-0696): an institution arranges its own standing rooms. The handler
        // checks the office against the one institution (Speaker or office staff, or a judge of that court).
        'F-SPK-010' => ['name' => 'Standing Room Arrangement',                  'roles' => ['R-10', 'R-29', 'R-19', 'R-20']],

        // ── F-CHR — Committee Chair Forms (4) ───────────────────────────────
        'F-CHR-001' => ['name' => 'Committee Meeting Call',                     'roles' => ['R-12']],
        'F-CHR-002' => ['name' => 'Committee Agenda Setting',                   'roles' => ['R-12']],
        'F-CHR-003' => ['name' => 'Bill Referral to Floor',                     'roles' => ['R-12']],
        'F-CHR-004' => ['name' => 'Committee Report Filing',                    'roles' => ['R-12']],
        'F-CHR-005' => ['name' => 'Committee Meeting Open',                     'roles' => ['R-12']],
        'F-CHR-006' => ['name' => 'Committee Meeting Adjournment',              'roles' => ['R-12']],

        // ── F-EXE — Executive Forms (5) ─────────────────────────────────────
        'F-EXE-001' => ['name' => 'Board of Governors Nomination',              'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-002' => ['name' => 'Department Policy Proposal',                 'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-003' => ['name' => 'Board Member Removal Request',               'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-004' => ['name' => 'Department Investigation Order',             'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-005' => ['name' => 'Executive Order/Decision',                   'roles' => ['R-14', 'R-15', 'R-16']],

        // ── F-BOG — Board of Governors Forms (2) ────────────────────────────
        'F-BOG-001' => ['name' => 'Department Rule Implementation',             'roles' => ['R-18']],
        'F-BOG-002' => ['name' => 'Department Report Filing',                   'roles' => ['R-18']],

        // ── F-JDG — Judicial Forms (14) ─────────────────────────────────────
        'F-JDG-001' => ['name' => 'Case Acceptance / Panel Assignment',         'roles' => ['R-19', 'R-20']],
        'F-JDG-002' => ['name' => 'Jury Selection Order',                       'roles' => ['R-19', 'R-20']],
        'F-JDG-003' => ['name' => 'Opinion / Ruling Filing',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-004' => ['name' => 'Constitutional Finding',                     'roles' => ['R-19', 'R-20']],
        'F-JDG-005' => ['name' => 'Remedy Recommendation',                      'roles' => ['R-19', 'R-20']],
        'F-JDG-006' => ['name' => 'Judicial Remedy Application',                'roles' => ['R-19', 'R-20']],
        'F-JDG-007' => ['name' => 'Emergency Powers Review',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-008' => ['name' => 'Petition Constitutional Review',             'roles' => ['R-19', 'R-20']],
        'F-JDG-009' => ['name' => 'Sentencing Order',                           'roles' => ['R-19', 'R-20']],
        'F-JDG-010' => ['name' => 'Warrant Issuance',                           'roles' => ['R-19', 'R-20']],
        // IO-1 case-lifecycle controls (operator ruling 2026-09-13, shape A).
        // The verdict is NOT here — it is a CaseService transition (see below).
        'F-JDG-011' => ['name' => 'Hearing Order',                              'roles' => ['R-19', 'R-20']],
        'F-JDG-012' => ['name' => 'Deliberation Order',                         'roles' => ['R-19', 'R-20']],
        'F-JDG-013' => ['name' => 'Dismissal Order',                            'roles' => ['R-19', 'R-20']],
        'F-JDG-014' => ['name' => 'Motion or Evidence Ruling',                  'roles' => ['R-19', 'R-20']],
        // Lane middle-layer (W-0710): a justice of a closed court moves a waiting case to a former
        // child's court. The seat ended with the closing, so the handler checks the closing's record of it.
        'F-JDG-021' => ['name' => 'Case Venue Order',                           'roles' => []],

        // ── F-ADV — Advocate Forms (4) ──────────────────────────────────────
        'F-ADV-001' => ['name' => 'Case Filing (on behalf of client)',          'roles' => ['R-21']],
        'F-ADV-002' => ['name' => 'Motion Filing',                              'roles' => ['R-21']],
        'F-ADV-003' => ['name' => 'Evidence Submission',                        'roles' => ['R-21']],
        'F-ADV-004' => ['name' => 'Brief / Argument Filing',                    'roles' => ['R-21']],

        // ── F-SOC — Social / Civic-Commons Forms (Phase K-1) ────────────────
        // F-SOC-001 — the public commons is OPEN (Art. I; operator correction 2026-06-27): NO role gate.
        // Residency gates the testimony SEAL (F-SOC-002) and other POWERS, not square/halls ACCESS. (The
        // xlsx chart's "Filed by R-03" predates the correction; the handler + this metadata are the truth.)
        'F-SOC-001' => ['name' => 'Social Thread / Post',                       'roles' => []],
        'F-SOC-002' => ['name' => 'File Testimony in Hall',                     'roles' => ['R-03']],
        'F-SOC-003' => ['name' => 'Public-Square Removal (carve-out)',          'roles' => ['R-19', 'R-20']],
        // F-SOC-004 — the M-5 PHYSICAL-LAW legal-compliance removal. ZERO role codes: it is exercised on
        // the OPERATOR plane (key-possession), not a constitutional office (the handler is systemOnly).
        'F-SOC-004' => ['name' => 'Legal-Compliance Removal (physical law)',    'roles' => []],

        // ── F-EDU — Education Forms (Phase K-2) ─────────────────────────────
        // F-EDU-001 — the learner's act (operator ruling 6, 2026-07-28:
        // completion IS a constitutional form — it ties to achievements and
        // the one-time civic stipend, so it files through the engine). R-01
        // because EVERY training is open to EVERY user (K2_ENGINE_PLAN
        // §5.0.2). The act-gate (ruling A5: acquiring is free, acting asks)
        // reads THESE records and nothing else — never the achievement
        // ledger, never education_progress. The payload records track +
        // module + pass + time, NEVER answers (the §2 rail).
        'F-EDU-001' => ['name' => 'Training Completion',                        'roles' => ['R-01']],
        // F-EDU-002 — the content plane's act (Δ4 bridge): publication or
        // revision of a training module under the Art. III §5 public-domain
        // dedication, filed by the authoring body's agent. The question
        // bank's correct_keys never ride it — the answer catalog is
        // server-side only.
        'F-EDU-002' => ['name' => 'Training Material Publication',              'roles' => ['R-23']],

        // ── Lane public-finance (W-0703): public finance actions (5 forms) ──
        // F-TRE-005 files the schedule of a revenue act or a borrowing act; the stream, levy or
        // borrowing exists only after its bill is enacted. F-IND-018 is the tax return (the free
        // catalog slot the economy plan reserved for it). F-TRE-006 lends, draws and repays a
        // borrowing. F-TRE-007 applies for a grant. F-TRE-008 opens programmes and awards,
        // declines and pays grants. Every money movement posts to the one ledger.
        // F-TRE-001..004 stay reserved for the catalog's treasury forms (disbursement, account
        // open, financial report, stipend run), so this lane starts at F-TRE-005.
        'F-TRE-005' => ['name' => 'Public Finance Act Schedule',                'roles' => ['R-09']],
        'F-IND-018' => ['name' => 'Tax Return',                                 'roles' => ['R-01']],
        'F-TRE-006' => ['name' => 'Borrowing Draw and Repayment',               'roles' => ['R-01']],
        'F-TRE-007' => ['name' => 'Grant Application',                          'roles' => ['R-01']],
        'F-TRE-008' => ['name' => 'Grant Programme and Decision',               'roles' => ['R-14', 'R-15', 'R-16']],
    ];

        // powers-age lane (W-0715, W-0716): reserved powers of encompassing jurisdictions (Art. V §5).
        'F-LEG-045' => ['name' => 'Declaration of War',                         'roles' => ['R-09']],
        'F-LEG-046' => ['name' => 'Military Resource Allocation',               'roles' => ['R-09']],
        'F-LEG-047' => ['name' => 'Age of Consent and Majority Act',            'roles' => ['R-09']],

        // ── F-SPK — Speaker Forms (9) ───────────────────────────────────────
        'F-SPK-001' => ['name' => 'Session Call / Opening',                     'roles' => ['R-10']],
        'F-SPK-002' => ['name' => 'Agenda Setting',                             'roles' => ['R-10']],
        'F-SPK-003' => ['name' => 'Quorum Count Publication',                   'roles' => ['R-10']],
        'F-SPK-004' => ['name' => 'Tie-Breaking Vote',                          'roles' => ['R-10']],
        'F-SPK-005' => ['name' => 'Committee Assignment Administration',        'roles' => ['R-10']],
        'F-SPK-006' => ['name' => 'Member Priority Communication Facilitation', 'roles' => ['R-10']],
        'F-SPK-007' => ['name' => 'Impeachment/Censure/Expulsion Presiding',    'roles' => ['R-10']],
        'F-SPK-008' => ['name' => 'Attendance Compulsion Order',                'roles' => ['R-10']],
        'F-SPK-009' => ['name' => 'Session Minutes Publication',                'roles' => ['R-10', 'R-29']],

        // ── F-CHR — Committee Chair Forms (4) ───────────────────────────────
        'F-CHR-001' => ['name' => 'Committee Meeting Call',                     'roles' => ['R-12']],
        'F-CHR-002' => ['name' => 'Committee Agenda Setting',                   'roles' => ['R-12']],
        'F-CHR-003' => ['name' => 'Bill Referral to Floor',                     'roles' => ['R-12']],
        'F-CHR-004' => ['name' => 'Committee Report Filing',                    'roles' => ['R-12']],
        'F-CHR-005' => ['name' => 'Committee Meeting Open',                     'roles' => ['R-12']],
        'F-CHR-006' => ['name' => 'Committee Meeting Adjournment',              'roles' => ['R-12']],

        // ── F-EXE — Executive Forms (5) ─────────────────────────────────────
        'F-EXE-001' => ['name' => 'Board of Governors Nomination',              'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-002' => ['name' => 'Department Policy Proposal',                 'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-003' => ['name' => 'Board Member Removal Request',               'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-004' => ['name' => 'Department Investigation Order',             'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-005' => ['name' => 'Executive Order/Decision',                   'roles' => ['R-14', 'R-15', 'R-16']],

        // ── F-BOG — Board of Governors Forms (2) ────────────────────────────
        'F-BOG-001' => ['name' => 'Department Rule Implementation',             'roles' => ['R-18']],
        'F-BOG-002' => ['name' => 'Department Report Filing',                   'roles' => ['R-18']],

        // ── F-JDG — Judicial Forms (14) ─────────────────────────────────────
        'F-JDG-001' => ['name' => 'Case Acceptance / Panel Assignment',         'roles' => ['R-19', 'R-20']],
        'F-JDG-002' => ['name' => 'Jury Selection Order',                       'roles' => ['R-19', 'R-20']],
        'F-JDG-003' => ['name' => 'Opinion / Ruling Filing',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-004' => ['name' => 'Constitutional Finding',                     'roles' => ['R-19', 'R-20']],
        'F-JDG-005' => ['name' => 'Remedy Recommendation',                      'roles' => ['R-19', 'R-20']],
        'F-JDG-006' => ['name' => 'Judicial Remedy Application',                'roles' => ['R-19', 'R-20']],
        'F-JDG-007' => ['name' => 'Emergency Powers Review',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-008' => ['name' => 'Petition Constitutional Review',             'roles' => ['R-19', 'R-20']],
        'F-JDG-009' => ['name' => 'Sentencing Order',                           'roles' => ['R-19', 'R-20']],
        'F-JDG-010' => ['name' => 'Warrant Issuance',                           'roles' => ['R-19', 'R-20']],
        // IO-1 case-lifecycle controls (operator ruling 2026-09-13, shape A).
        // The verdict is NOT here — it is a CaseService transition (see below).
        'F-JDG-011' => ['name' => 'Hearing Order',                              'roles' => ['R-19', 'R-20']],
        'F-JDG-012' => ['name' => 'Deliberation Order',                         'roles' => ['R-19', 'R-20']],
        'F-JDG-013' => ['name' => 'Dismissal Order',                            'roles' => ['R-19', 'R-20']],
        'F-JDG-014' => ['name' => 'Motion or Evidence Ruling',                  'roles' => ['R-19', 'R-20']],
        // Lane middle-layer (W-0710): a justice of a closed court moves a waiting case to a former
        // child's court. The seat ended with the closing, so the handler checks the closing's record of it.
        'F-JDG-021' => ['name' => 'Case Venue Order',                           'roles' => []],

        // ── F-ADV — Advocate Forms (4) ──────────────────────────────────────
        'F-ADV-001' => ['name' => 'Case Filing (on behalf of client)',          'roles' => ['R-21']],
        'F-ADV-002' => ['name' => 'Motion Filing',                              'roles' => ['R-21']],
        'F-ADV-003' => ['name' => 'Evidence Submission',                        'roles' => ['R-21']],
        'F-ADV-004' => ['name' => 'Brief / Argument Filing',                    'roles' => ['R-21']],

        // ── F-SOC — Social / Civic-Commons Forms (Phase K-1) ────────────────
        // F-SOC-001 — the public commons is OPEN (Art. I; operator correction 2026-06-27): NO role gate.
        // Residency gates the testimony SEAL (F-SOC-002) and other POWERS, not square/halls ACCESS. (The
        // xlsx chart's "Filed by R-03" predates the correction; the handler + this metadata are the truth.)
        'F-SOC-001' => ['name' => 'Social Thread / Post',                       'roles' => []],
        'F-SOC-002' => ['name' => 'File Testimony in Hall',                     'roles' => ['R-03']],
        'F-SOC-003' => ['name' => 'Public-Square Removal (carve-out)',          'roles' => ['R-19', 'R-20']],
        // F-SOC-004 — the M-5 PHYSICAL-LAW legal-compliance removal. ZERO role codes: it is exercised on
        // the OPERATOR plane (key-possession), not a constitutional office (the handler is systemOnly).
        'F-SOC-004' => ['name' => 'Legal-Compliance Removal (physical law)',    'roles' => []],

        // ── F-EDU — Education Forms (Phase K-2) ─────────────────────────────
        // F-EDU-001 — the learner's act (operator ruling 6, 2026-07-28:
        // completion IS a constitutional form — it ties to achievements and
        // the one-time civic stipend, so it files through the engine). R-01
        // because EVERY training is open to EVERY user (K2_ENGINE_PLAN
        // §5.0.2). The act-gate (ruling A5: acquiring is free, acting asks)
        // reads THESE records and nothing else — never the achievement
        // ledger, never education_progress. The payload records track +
        // module + pass + time, NEVER answers (the §2 rail).
        'F-EDU-001' => ['name' => 'Training Completion',                        'roles' => ['R-01']],
        // F-EDU-002 — the content plane's act (Δ4 bridge): publication or
        // revision of a training module under the Art. III §5 public-domain
        // dedication, filed by the authoring body's agent. The question
        // bank's correct_keys never ride it — the answer catalog is
        // server-side only.
        'F-EDU-002' => ['name' => 'Training Material Publication',              'roles' => ['R-23']],

        // ── Lane public-finance (W-0703): public finance actions (5 forms) ──
        // F-TRE-005 files the schedule of a revenue act or a borrowing act; the stream, levy or
        // borrowing exists only after its bill is enacted. F-IND-018 is the tax return (the free
        // catalog slot the economy plan reserved for it). F-TRE-006 lends, draws and repays a
        // borrowing. F-TRE-007 applies for a grant. F-TRE-008 opens programmes and awards,
        // declines and pays grants. Every money movement posts to the one ledger.
        // F-TRE-001..004 stay reserved for the catalog's treasury forms (disbursement, account
        // open, financial report, stipend run), so this lane starts at F-TRE-005.
        'F-TRE-005' => ['name' => 'Public Finance Act Schedule',                'roles' => ['R-09']],
        'F-IND-018' => ['name' => 'Tax Return',                                 'roles' => ['R-01']],
        'F-TRE-006' => ['name' => 'Borrowing Draw and Repayment',               'roles' => ['R-01']],
        'F-TRE-007' => ['name' => 'Grant Application',                          'roles' => ['R-01']],
        'F-TRE-008' => ['name' => 'Grant Programme and Decision',               'roles' => ['R-14', 'R-15', 'R-16']],
    ];

        // Lane exec-articles (W-0714): add, amend or repeal an additional article (Art. VII).
        'F-LEG-040' => ['name' => 'Additional Article Act',                     'roles' => ['R-09']],

        // ── F-SPK — Speaker Forms (9) ───────────────────────────────────────
        'F-SPK-001' => ['name' => 'Session Call / Opening',                     'roles' => ['R-10']],
        'F-SPK-002' => ['name' => 'Agenda Setting',                             'roles' => ['R-10']],
        'F-SPK-003' => ['name' => 'Quorum Count Publication',                   'roles' => ['R-10']],
        'F-SPK-004' => ['name' => 'Tie-Breaking Vote',                          'roles' => ['R-10']],
        'F-SPK-005' => ['name' => 'Committee Assignment Administration',        'roles' => ['R-10']],
        'F-SPK-006' => ['name' => 'Member Priority Communication Facilitation', 'roles' => ['R-10']],
        'F-SPK-007' => ['name' => 'Impeachment/Censure/Expulsion Presiding',    'roles' => ['R-10']],
        'F-SPK-008' => ['name' => 'Attendance Compulsion Order',                'roles' => ['R-10']],
        'F-SPK-009' => ['name' => 'Session Minutes Publication',                'roles' => ['R-10', 'R-29']],

        // ── F-CHR — Committee Chair Forms (4) ───────────────────────────────
        'F-CHR-001' => ['name' => 'Committee Meeting Call',                     'roles' => ['R-12']],
        'F-CHR-002' => ['name' => 'Committee Agenda Setting',                   'roles' => ['R-12']],
        'F-CHR-003' => ['name' => 'Bill Referral to Floor',                     'roles' => ['R-12']],
        'F-CHR-004' => ['name' => 'Committee Report Filing',                    'roles' => ['R-12']],
        'F-CHR-005' => ['name' => 'Committee Meeting Open',                     'roles' => ['R-12']],
        'F-CHR-006' => ['name' => 'Committee Meeting Adjournment',              'roles' => ['R-12']],

        // ── F-EXE — Executive Forms (5) ─────────────────────────────────────
        'F-EXE-001' => ['name' => 'Board of Governors Nomination',              'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-002' => ['name' => 'Department Policy Proposal',                 'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-003' => ['name' => 'Board Member Removal Request',               'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-004' => ['name' => 'Department Investigation Order',             'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-005' => ['name' => 'Executive Order/Decision',                   'roles' => ['R-14', 'R-15', 'R-16']],

        // ── F-BOG — Board of Governors Forms (2) ────────────────────────────
        'F-BOG-001' => ['name' => 'Department Rule Implementation',             'roles' => ['R-18']],
        'F-BOG-002' => ['name' => 'Department Report Filing',                   'roles' => ['R-18']],

        // ── F-JDG — Judicial Forms (14) ─────────────────────────────────────
        'F-JDG-001' => ['name' => 'Case Acceptance / Panel Assignment',         'roles' => ['R-19', 'R-20']],
        'F-JDG-002' => ['name' => 'Jury Selection Order',                       'roles' => ['R-19', 'R-20']],
        'F-JDG-003' => ['name' => 'Opinion / Ruling Filing',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-004' => ['name' => 'Constitutional Finding',                     'roles' => ['R-19', 'R-20']],
        'F-JDG-005' => ['name' => 'Remedy Recommendation',                      'roles' => ['R-19', 'R-20']],
        'F-JDG-006' => ['name' => 'Judicial Remedy Application',                'roles' => ['R-19', 'R-20']],
        'F-JDG-007' => ['name' => 'Emergency Powers Review',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-008' => ['name' => 'Petition Constitutional Review',             'roles' => ['R-19', 'R-20']],
        'F-JDG-009' => ['name' => 'Sentencing Order',                           'roles' => ['R-19', 'R-20']],
        'F-JDG-010' => ['name' => 'Warrant Issuance',                           'roles' => ['R-19', 'R-20']],
        // IO-1 case-lifecycle controls (operator ruling 2026-09-13, shape A).
        // The verdict is NOT here — it is a CaseService transition (see below).
        'F-JDG-011' => ['name' => 'Hearing Order',                              'roles' => ['R-19', 'R-20']],
        'F-JDG-012' => ['name' => 'Deliberation Order',                         'roles' => ['R-19', 'R-20']],
        'F-JDG-013' => ['name' => 'Dismissal Order',                            'roles' => ['R-19', 'R-20']],
        'F-JDG-014' => ['name' => 'Motion or Evidence Ruling',                  'roles' => ['R-19', 'R-20']],
        // Lane middle-layer (W-0710): a justice of a closed court moves a waiting case to a former
        // child's court. The seat ended with the closing, so the handler checks the closing's record of it.
        'F-JDG-021' => ['name' => 'Case Venue Order',                           'roles' => []],

        // ── F-ADV — Advocate Forms (4) ──────────────────────────────────────
        'F-ADV-001' => ['name' => 'Case Filing (on behalf of client)',          'roles' => ['R-21']],
        'F-ADV-002' => ['name' => 'Motion Filing',                              'roles' => ['R-21']],
        'F-ADV-003' => ['name' => 'Evidence Submission',                        'roles' => ['R-21']],
        'F-ADV-004' => ['name' => 'Brief / Argument Filing',                    'roles' => ['R-21']],

        // ── F-SOC — Social / Civic-Commons Forms (Phase K-1) ────────────────
        // F-SOC-001 — the public commons is OPEN (Art. I; operator correction 2026-06-27): NO role gate.
        // Residency gates the testimony SEAL (F-SOC-002) and other POWERS, not square/halls ACCESS. (The
        // xlsx chart's "Filed by R-03" predates the correction; the handler + this metadata are the truth.)
        'F-SOC-001' => ['name' => 'Social Thread / Post',                       'roles' => []],
        'F-SOC-002' => ['name' => 'File Testimony in Hall',                     'roles' => ['R-03']],
        'F-SOC-003' => ['name' => 'Public-Square Removal (carve-out)',          'roles' => ['R-19', 'R-20']],
        // F-SOC-004 — the M-5 PHYSICAL-LAW legal-compliance removal. ZERO role codes: it is exercised on
        // the OPERATOR plane (key-possession), not a constitutional office (the handler is systemOnly).
        'F-SOC-004' => ['name' => 'Legal-Compliance Removal (physical law)',    'roles' => []],

        // ── F-EDU — Education Forms (Phase K-2) ─────────────────────────────
        // F-EDU-001 — the learner's act (operator ruling 6, 2026-07-28:
        // completion IS a constitutional form — it ties to achievements and
        // the one-time civic stipend, so it files through the engine). R-01
        // because EVERY training is open to EVERY user (K2_ENGINE_PLAN
        // §5.0.2). The act-gate (ruling A5: acquiring is free, acting asks)
        // reads THESE records and nothing else — never the achievement
        // ledger, never education_progress. The payload records track +
        // module + pass + time, NEVER answers (the §2 rail).
        'F-EDU-001' => ['name' => 'Training Completion',                        'roles' => ['R-01']],
        // F-EDU-002 — the content plane's act (Δ4 bridge): publication or
        // revision of a training module under the Art. III §5 public-domain
        // dedication, filed by the authoring body's agent. The question
        // bank's correct_keys never ride it — the answer catalog is
        // server-side only.
        'F-EDU-002' => ['name' => 'Training Material Publication',              'roles' => ['R-23']],

        // ── Lane public-finance (W-0703): public finance actions (5 forms) ──
        // F-TRE-005 files the schedule of a revenue act or a borrowing act; the stream, levy or
        // borrowing exists only after its bill is enacted. F-IND-018 is the tax return (the free
        // catalog slot the economy plan reserved for it). F-TRE-006 lends, draws and repays a
        // borrowing. F-TRE-007 applies for a grant. F-TRE-008 opens programmes and awards,
        // declines and pays grants. Every money movement posts to the one ledger.
        // F-TRE-001..004 stay reserved for the catalog's treasury forms (disbursement, account
        // open, financial report, stipend run), so this lane starts at F-TRE-005.
        'F-TRE-005' => ['name' => 'Public Finance Act Schedule',                'roles' => ['R-09']],
        'F-IND-018' => ['name' => 'Tax Return',                                 'roles' => ['R-01']],
        'F-TRE-006' => ['name' => 'Borrowing Draw and Repayment',               'roles' => ['R-01']],
        'F-TRE-007' => ['name' => 'Grant Application',                          'roles' => ['R-01']],
        'F-TRE-008' => ['name' => 'Grant Programme and Decision',               'roles' => ['R-14', 'R-15', 'R-16']],
    ];

        // Lane court-paths (W-0687): the legislature act that dissolves its court.
        'F-LEG-044' => ['name' => 'Judiciary Dissolution Act',                  'roles' => ['R-09']],

        // ── F-SPK — Speaker Forms (9) ───────────────────────────────────────
        'F-SPK-001' => ['name' => 'Session Call / Opening',                     'roles' => ['R-10']],
        'F-SPK-002' => ['name' => 'Agenda Setting',                             'roles' => ['R-10']],
        'F-SPK-003' => ['name' => 'Quorum Count Publication',                   'roles' => ['R-10']],
        'F-SPK-004' => ['name' => 'Tie-Breaking Vote',                          'roles' => ['R-10']],
        'F-SPK-005' => ['name' => 'Committee Assignment Administration',        'roles' => ['R-10']],
        'F-SPK-006' => ['name' => 'Member Priority Communication Facilitation', 'roles' => ['R-10']],
        'F-SPK-007' => ['name' => 'Impeachment/Censure/Expulsion Presiding',    'roles' => ['R-10']],
        'F-SPK-008' => ['name' => 'Attendance Compulsion Order',                'roles' => ['R-10']],
        'F-SPK-009' => ['name' => 'Session Minutes Publication',                'roles' => ['R-10', 'R-29']],

        // ── F-CHR — Committee Chair Forms (4) ───────────────────────────────
        'F-CHR-001' => ['name' => 'Committee Meeting Call',                     'roles' => ['R-12']],
        'F-CHR-002' => ['name' => 'Committee Agenda Setting',                   'roles' => ['R-12']],
        'F-CHR-003' => ['name' => 'Bill Referral to Floor',                     'roles' => ['R-12']],
        'F-CHR-004' => ['name' => 'Committee Report Filing',                    'roles' => ['R-12']],
        'F-CHR-005' => ['name' => 'Committee Meeting Open',                     'roles' => ['R-12']],
        'F-CHR-006' => ['name' => 'Committee Meeting Adjournment',              'roles' => ['R-12']],

        // ── F-EXE — Executive Forms (5) ─────────────────────────────────────
        'F-EXE-001' => ['name' => 'Board of Governors Nomination',              'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-002' => ['name' => 'Department Policy Proposal',                 'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-003' => ['name' => 'Board Member Removal Request',               'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-004' => ['name' => 'Department Investigation Order',             'roles' => ['R-14', 'R-15', 'R-16']],
        'F-EXE-005' => ['name' => 'Executive Order/Decision',                   'roles' => ['R-14', 'R-15', 'R-16']],

        // ── F-BOG — Board of Governors Forms (2) ────────────────────────────
        'F-BOG-001' => ['name' => 'Department Rule Implementation',             'roles' => ['R-18']],
        'F-BOG-002' => ['name' => 'Department Report Filing',                   'roles' => ['R-18']],

        // ── F-JDG — Judicial Forms (14) ─────────────────────────────────────
        'F-JDG-001' => ['name' => 'Case Acceptance / Panel Assignment',         'roles' => ['R-19', 'R-20']],
        'F-JDG-002' => ['name' => 'Jury Selection Order',                       'roles' => ['R-19', 'R-20']],
        'F-JDG-003' => ['name' => 'Opinion / Ruling Filing',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-004' => ['name' => 'Constitutional Finding',                     'roles' => ['R-19', 'R-20']],
        'F-JDG-005' => ['name' => 'Remedy Recommendation',                      'roles' => ['R-19', 'R-20']],
        'F-JDG-006' => ['name' => 'Judicial Remedy Application',                'roles' => ['R-19', 'R-20']],
        'F-JDG-007' => ['name' => 'Emergency Powers Review',                    'roles' => ['R-19', 'R-20']],
        'F-JDG-008' => ['name' => 'Petition Constitutional Review',             'roles' => ['R-19', 'R-20']],
        'F-JDG-009' => ['name' => 'Sentencing Order',                           'roles' => ['R-19', 'R-20']],
        'F-JDG-010' => ['name' => 'Warrant Issuance',                           'roles' => ['R-19', 'R-20']],
        // IO-1 case-lifecycle controls (operator ruling 2026-09-13, shape A).
        // The verdict is NOT here — it is a CaseService transition (see below).
        'F-JDG-011' => ['name' => 'Hearing Order',                              'roles' => ['R-19', 'R-20']],
        'F-JDG-012' => ['name' => 'Deliberation Order',                         'roles' => ['R-19', 'R-20']],
        'F-JDG-013' => ['name' => 'Dismissal Order',                            'roles' => ['R-19', 'R-20']],
        'F-JDG-014' => ['name' => 'Motion or Evidence Ruling',                  'roles' => ['R-19', 'R-20']],
        // Lane middle-layer (W-0710): a justice of a closed court moves a waiting case to a former
        // child's court. The seat ended with the closing, so the handler checks the closing's record of it.
        'F-JDG-021' => ['name' => 'Case Venue Order',                           'roles' => []],

        // ── F-ADV — Advocate Forms (4) ──────────────────────────────────────
        'F-ADV-001' => ['name' => 'Case Filing (on behalf of client)',          'roles' => ['R-21']],
        'F-ADV-002' => ['name' => 'Motion Filing',                              'roles' => ['R-21']],
        'F-ADV-003' => ['name' => 'Evidence Submission',                        'roles' => ['R-21']],
        'F-ADV-004' => ['name' => 'Brief / Argument Filing',                    'roles' => ['R-21']],

        // ── F-SOC — Social / Civic-Commons Forms (Phase K-1) ────────────────
        // F-SOC-001 — the public commons is OPEN (Art. I; operator correction 2026-06-27): NO role gate.
        // Residency gates the testimony SEAL (F-SOC-002) and other POWERS, not square/halls ACCESS. (The
        // xlsx chart's "Filed by R-03" predates the correction; the handler + this metadata are the truth.)
        'F-SOC-001' => ['name' => 'Social Thread / Post',                       'roles' => []],
        'F-SOC-002' => ['name' => 'File Testimony in Hall',                     'roles' => ['R-03']],
        'F-SOC-003' => ['name' => 'Public-Square Removal (carve-out)',          'roles' => ['R-19', 'R-20']],
        // F-SOC-004 — the M-5 PHYSICAL-LAW legal-compliance removal. ZERO role codes: it is exercised on
        // the OPERATOR plane (key-possession), not a constitutional office (the handler is systemOnly).
        'F-SOC-004' => ['name' => 'Legal-Compliance Removal (physical law)',    'roles' => []],

        // ── F-EDU — Education Forms (Phase K-2) ─────────────────────────────
        // F-EDU-001 — the learner's act (operator ruling 6, 2026-07-28:
        // completion IS a constitutional form — it ties to achievements and
        // the one-time civic stipend, so it files through the engine). R-01
        // because EVERY training is open to EVERY user (K2_ENGINE_PLAN
        // §5.0.2). The act-gate (ruling A5: acquiring is free, acting asks)
        // reads THESE records and nothing else — never the achievement
        // ledger, never education_progress. The payload records track +
        // module + pass + time, NEVER answers (the §2 rail).
        'F-EDU-001' => ['name' => 'Training Completion',                        'roles' => ['R-01']],
        // F-EDU-002 — the content plane's act (Δ4 bridge): publication or
        // revision of a training module under the Art. III §5 public-domain
        // dedication, filed by the authoring body's agent. The question
        // bank's correct_keys never ride it — the answer catalog is
        // server-side only.
        'F-EDU-002' => ['name' => 'Training Material Publication',              'roles' => ['R-23']],

        // ── Lane public-finance (W-0703): public finance actions (5 forms) ──
        // F-TRE-005 files the schedule of a revenue act or a borrowing act; the stream, levy or
        // borrowing exists only after its bill is enacted. F-IND-018 is the tax return (the free
        // catalog slot the economy plan reserved for it). F-TRE-006 lends, draws and repays a
        // borrowing. F-TRE-007 applies for a grant. F-TRE-008 opens programmes and awards,
        // declines and pays grants. Every money movement posts to the one ledger.
        // F-TRE-001..004 stay reserved for the catalog's treasury forms (disbursement, account
        // open, financial report, stipend run), so this lane starts at F-TRE-005.
        'F-TRE-005' => ['name' => 'Public Finance Act Schedule',                'roles' => ['R-09']],
        'F-IND-018' => ['name' => 'Tax Return',                                 'roles' => ['R-01']],
        'F-TRE-006' => ['name' => 'Borrowing Draw and Repayment',               'roles' => ['R-01']],
        'F-TRE-007' => ['name' => 'Grant Application',                          'roles' => ['R-01']],
        'F-TRE-008' => ['name' => 'Grant Programme and Decision',               'roles' => ['R-14', 'R-15', 'R-16']],
    ];

    /**
     * Pure aliases — IDs that exist nowhere in the canonical catalog
     * (prefix drift). Safe to auto-resolve. alias => canonical.
     */
    public const ALIASES = [
        'F-COM-001' => 'F-CHR-001',
        'F-COM-002' => 'F-CHR-002',
        'F-COM-003' => 'F-CHR-003',
        'F-COM-004' => 'F-CHR-004',
        'F-GOV-001' => 'F-BOG-001',
        'F-GOV-002' => 'F-BOG-002',
    ];

    /**
     * Catalog drift — stale Workflows Catalog references whose IDs collide
     * with OTHER canonical forms (MANIFEST §1). NEVER auto-resolved (see
     * class docblock); recorded for display and cross-referencing only.
     *
     * stale id used in catalog => [canonical target, where the catalog uses it]
     */
    public const CATALOG_DRIFT = [
        'F-IND-005' => ['F-IND-004', 'WF-CIV-01'],               // Identity Verification mislabeled (swap)
        'F-IND-004' => ['F-IND-005', 'WF-CIV-02'],               // GPS Residency Ping mislabeled (swap)
        'F-IND-013' => ['F-IND-016', 'WF-JUD-05'],               // Constitutional Challenge Filing
        'F-LEG-034' => ['F-LEG-022', 'impeachment flows'],       // Removal/Impeachment vote
        'F-LEG-022' => ['F-LEG-023', 'WF-LEG-10'],               // Referendum Delegation
        'F-LEG-023' => ['F-LEG-024', 'WF-LEG-11'],               // Emergency Powers Declaration
        'F-LEG-024' => ['F-LEG-025', 'WF-LEG-11'],               // Emergency Powers Renewal
        'F-LEG-030' => ['F-LEG-036', 'WF-ELE-03, WF-LEG-12'],    // Vacancy Declaration
    ];

    /**
     * Handler map: canonical form id => handler class.
     * Handlers live at app/Domain/Forms/Handlers/{StudlyName}.php.
     * Forms without a handler cannot be filed yet (later phases).
     *
     * Phase A: the identity/residency slice + F-LEG-031.
     * Phase B (WI-B4): the 11 election handlers of
     * PHASE_B_DESIGN_schema_lifecycle §C.
     */
    public const HANDLERS = [
        // ── Phase A ─────────────────────────────────────────────────────────
        'F-IND-001' => Handlers\IndividualRegistration::class,
        'F-IND-002' => Handlers\ProfileManagement::class,
        'F-IND-003' => Handlers\ResidencyDeclaration::class,
        'F-IND-004' => Handlers\IdentityVerificationSubmission::class,
        'F-IND-005' => Handlers\GpsResidencyPing::class,
        'F-IND-006' => Handlers\ResidencyVerificationConfirmation::class,
        'F-LEG-031' => Handlers\AmendableSettingChange::class,

        // ── Phase B — elections (WI-B4) ─────────────────────────────────────
        'F-ELB-001' => Handlers\ElectionSchedulingOrder::class,
        'F-ELB-002' => Handlers\CandidateValidation::class,
        'F-ELB-003' => Handlers\SubdivisionBoundaryDrawing::class,
        'F-ELB-008' => Handlers\ManualDistrictDraw::class,
        'F-ELB-004' => Handlers\ElectionResultsCertification::class,
        'F-ELB-006' => Handlers\RecountAuditOrder::class,
        'F-IND-007' => Handlers\BallotSubmission::class,
        'F-IND-011' => Handlers\CandidacyRegistration::class,
        'F-CAN-001' => Handlers\CampaignProfileSetup::class,
        'F-CAN-002' => Handlers\EndorsementRequest::class,
        'F-CAN-003' => Handlers\CandidacyWithdrawal::class,
        'F-ORG-002' => Handlers\CandidateEndorsementGrant::class,
        // EO-5 — the individual's own endorsement of a candidacy + withdrawal.
        'F-IND-025' => Handlers\IndividualEndorsement::class,
        'F-IND-026' => Handlers\IndividualEndorsementWithdrawal::class,

        // ── Phase C — legislature operations, votes-laws scope ──────────────
        // (PHASE_C_DESIGN_votes_laws §G. The chamber-ops scope registers:
        // F-LEG-001, 008–013, 020–022, 032/033, F-SPK-004/005/006/007,
        // F-CHR-001..004, F-LEG-036.)
        // Batch 2 (C-8..C-10): referendums, petitions, emergency powers —
        // F-LEG-023/024/025 are CANONICAL here; the Workflows Catalog's
        // F-LEG-022/023/024 citations for them are recorded CATALOG_DRIFT
        // and never auto-resolve.
        'F-LEG-023' => Handlers\ReferendumDelegation::class,
        'F-LEG-024' => Handlers\EmergencyPowersDeclaration::class,
        'F-LEG-025' => Handlers\EmergencyPowersRenewal::class,
        'F-LEG-034' => Handlers\ReferendumActModification::class,
        'F-IND-008' => Handlers\ReferendumVote::class,
        'F-IND-009' => Handlers\PetitionCreation::class,
        'F-IND-010' => Handlers\PetitionSignature::class,
        'F-ELB-005' => Handlers\PetitionSignatureAudit::class,
        'F-LEG-002' => Handlers\AttendanceRegistration::class,
        'F-LEG-003' => Handlers\BillIntroduction::class,
        'F-LEG-004' => Handlers\FloorVoteCast::class,
        'F-LEG-005' => Handlers\CommitteeVoteCast::class,
        'F-LEG-006' => Handlers\PublicRecordStatement::class,
        'F-LEG-007' => Handlers\MotionSubmission::class,
        'F-SPK-001' => Handlers\SessionCall::class,
        'F-SPK-002' => Handlers\AgendaSetting::class,
        'F-SPK-003' => Handlers\QuorumCountPublication::class,
        'F-SPK-008' => Handlers\AttendanceCompulsionOrder::class,
        'F-SPK-009' => Handlers\SessionMinutesPublication::class,
        'F-SPK-010' => Handlers\StandingRoomArrangement::class, // lane minutes-rooms (W-0696)

        // ── Phase C — legislature operations, chamber-ops scope ─────────────
        // (PHASE_C_DESIGN_chamber_ops §G.1: speaker, committees, oversight,
        // board transition, vacancy loop. F-LEG-020/021 stay unregistered —
        // no seated BoG/judicial subjects until Phase D/E.)
        'F-LEG-001' => Handlers\OathOfOffice::class,
        'F-LEG-008' => Handlers\SpeakerElectionVote::class,
        'F-LEG-009' => Handlers\CommitteeCreationAct::class,
        'F-LEG-010' => Handlers\CommitteePreferenceRanking::class,
        'F-LEG-011' => Handlers\CommitteeChairVote::class,
        'F-LEG-012' => Handlers\ElectionBoardCreationAct::class,
        'F-LEG-013' => Handlers\AdminOfficeCreationAct::class,
        'F-LEG-022' => Handlers\RemovalVote::class,
        'F-LEG-032' => Handlers\RulesOfOrderAdoption::class,
        'F-LEG-033' => Handlers\EthicsCodeAdoption::class,
        'F-LEG-036' => Handlers\VacancyDeclaration::class,
        'F-SPK-004' => Handlers\TieBreakingVote::class,
        'F-SPK-005' => Handlers\CommitteeAssignmentAdministration::class,
        'F-SPK-006' => Handlers\MemberPriorityFacilitation::class,
        'F-SPK-007' => Handlers\RemovalPresiding::class,
        'F-CHR-001' => Handlers\CommitteeMeetingCall::class,
        'F-CHR-002' => Handlers\CommitteeAgendaSetting::class,
        'F-CHR-003' => Handlers\BillReferralToFloor::class,
        'F-CHR-004' => Handlers\CommitteeReportFiling::class,
        'F-CHR-005' => Handlers\CommitteeMeetingOpen::class,
        'F-CHR-006' => Handlers\CommitteeMeetingAdjourn::class,

        // ── Phase D — organizations scope (PHASE_D_DESIGN_organizations §D.2:
        // registry/membership/workers, board elections, transfers,
        // conversions, CGC chartering. F-LEG-020 stays unregistered — it is
        // the consent VOTE, cast via F-LEG-004 like every consent.)
        'F-IND-012' => Handlers\OrganizationRegistration::class,
        'F-IND-013' => Handlers\OrganizationMembershipApplication::class,
        'F-IND-014' => Handlers\WorkerRegistration::class,
        'F-ORG-001' => Handlers\OrganizationProfileManagement::class,
        'F-ORG-003' => Handlers\BoardElectionAdministration::class,
        'F-ORG-004' => Handlers\WorkerBoardElectionAdministration::class,
        'F-ORG-010' => Handlers\BoardChairElection::class,
        'F-ORG-005' => Handlers\OwnershipTransferInitiation::class,
        'F-ORG-006' => Handlers\PublicPrivateConversionRequest::class,
        'F-ORG-007' => Handlers\OrganizationDissolution::class,
        'F-ORG-008' => Handlers\OrganizationMarketParticipation::class,
        'F-ORG-009' => Handlers\InternalRestructuring::class,
        'F-ORG-011' => Handlers\OrganizationStaffDelegation::class,
        // Lane org-proceedings (W-0699).
        'F-ORG-012' => Handlers\InternalMotion::class,
        'F-ORG-013' => Handlers\InternalMeeting::class,
        'F-ORG-014' => Handlers\InternalDispute::class,
        'F-LEG-019' => Handlers\CgcCreationAct::class,
        'F-LEG-026' => Handlers\MonopolyAcquisitionVote::class,
        'F-LEG-027' => Handlers\CgcReorganizationSaleVote::class,

        // ── Phase D — executive scope (PHASE_D_DESIGN_executive §B/§D:
        // delegation/conversion + department creation are LEGISLATIVE acts
        // that ride the bill→proposal lane; F-EXE-* act through a seated
        // executive member; F-BOG-* through a seated governor (R-18).
        // F-LEG-020 stays unregistered — it is the consent VOTE, cast via
        // F-LEG-004 like every consent.)
        'F-LEG-014' => Handlers\ExecutiveDelegationAct::class,
        'F-LEG-015' => Handlers\ExecutiveOfficeCreationAct::class,
        'F-LEG-016' => Handlers\DepartmentCreationAct::class,
        'F-EXE-001' => Handlers\BoardGovernorNomination::class,
        'F-EXE-002' => Handlers\DepartmentPolicyProposal::class,
        'F-EXE-003' => Handlers\BoardMemberRemovalRequest::class,
        'F-EXE-004' => Handlers\DepartmentInvestigationOrder::class,
        'F-EXE-005' => Handlers\ExecutiveOrder::class,
        'F-BOG-001' => Handlers\DepartmentRuleImplementation::class,
        'F-BOG-002' => Handlers\DepartmentReportFiling::class,

        // ── Phase E — judiciary scope (PHASE_E_DESIGN_judiciary §B/§E.1:
        // creation/conversion are LEGISLATIVE acts that ride the
        // proposal→vote→adoption lane. F-LEG-021 stays unregistered — it is
        // the Judicial Nomination Consent VOTE, cast via F-LEG-004 like
        // every consent (the F-LEG-020 posture). F-LEG-022 (now accepting
        // subject_type 'judicial_seats') and F-JDG-*/F-ADV-* are sibling /
        // cases-agent scope.)
        'F-LEG-017' => Handlers\JudiciaryCreationAct::class,
        'F-LEG-037' => Handlers\JudicialNominationProposal::class,
        'F-LEG-038' => Handlers\JudicialCommitteeDesignation::class,
        'F-LEG-039' => Handlers\BudgetAct::class,
        // Lane exec-articles (W-0714).
        'F-LEG-040' => Handlers\AdditionalArticleAct::class,
        'F-LEG-018' => Handlers\JudiciaryConversionAct::class,
        // Lane court-paths (W-0687): dissolution rides the reserved judiciary_dissolution kind.
        'F-LEG-044' => Handlers\JudiciaryDissolutionAct::class,

        // ── Phase E — cases / juries / advocates scope
        // (PHASE_E_DESIGN_cases_juries §B: the adjudication core. F-IND-015
        // registers the bar (R-21); F-IND-017 / F-ADV-001 open cases (the
        // double-jeopardy bar runs at the validator stage); F-ADV-002/003/004
        // are advocate hearing filings under the attach-window gate; F-JDG-001
        // accepts + panels (odd ≥3, en-banc), F-JDG-002 empanels the jury,
        // F-JDG-003 publishes the opinion + closes, F-JDG-009 sentences a
        // guilty verdict, F-JDG-010 issues a warrant (Art. II §8 facts).
        // F-JDG-011/012/013 advance hearing/deliberation/dismissal and
        // F-JDG-014 rules on a motion or evidence (IO-1, operator ruling
        // 2026-09-13). The VERDICT is NOT a form — it is a CaseService
        // transition behind a judge-only route (CaseController::verdict).)
        'F-IND-015' => Handlers\AdvocateRegistration::class,
        'F-IND-017' => Handlers\CaseFiling::class,
        // F-IND-027 — Appeal Filing (IO-2): opens the appeal case + moves the
        // original decided|sentenced → appealed (CaseService::openAppeal).
        'F-IND-027' => Handlers\AppealFiling::class,
        'F-IND-019' => Handlers\WorkApplication::class,
        'F-IND-020' => Handlers\ResidentAgreement::class,
        'F-IND-021' => Handlers\ShareTrade::class,
        'F-IND-022' => Handlers\MarketplaceListingOrder::class,
        'F-IND-023' => Handlers\FundsTransfer::class,
        'F-IND-024' => Handlers\AssetRegistration::class,
        'F-ADV-001' => Handlers\AdvocateCaseFiling::class,
        'F-ADV-002' => Handlers\MotionFiling::class,
        'F-ADV-003' => Handlers\EvidenceSubmission::class,
        'F-ADV-004' => Handlers\BriefFiling::class,
        'F-JDG-001' => Handlers\CaseAcceptanceAndPanelAssignment::class,
        'F-JDG-002' => Handlers\JurySelectionOrder::class,
        'F-JDG-003' => Handlers\OpinionRulingFiling::class,
        'F-JDG-009' => Handlers\SentencingOrder::class,
        'F-JDG-010' => Handlers\WarrantIssuance::class,
        'F-JDG-011' => Handlers\HearingOrder::class,
        'F-JDG-012' => Handlers\DeliberationOrder::class,
        'F-JDG-013' => Handlers\DismissalOrder::class,
        'F-JDG-014' => Handlers\MotionEvidenceRuling::class,
        // Lane middle-layer (W-0710): the closing of a dissolved middle layer.
        'F-JDG-021' => Handlers\CaseVenueOrder::class,
        'F-LEG-048' => Handlers\MiddleLayerClosingStep::class,

        // ── Phase E — challenge & law scope (PHASE_E_DESIGN_challenge_law §B/§D:
        // the Art. IV §5 machine — F-IND-016 absolute-right filing → F-JDG-004
        // finding → F-JDG-005 remedy+windows → the three paths. F-JDG-006 is
        // the §5.5 judicial remedy (also the CLK-11 fired path); F-JDG-007
        // emergency review (Art. II §7); F-JDG-008 the real petition review
        // (supersedes the Phase C stub); F-LEG-035 the supermajority override
        // (Path 2, riding the chamber_vote_proposal lane). Path 1 reuses the
        // already-registered F-LEG-003 — no new handler.)
        'F-IND-016' => Handlers\ConstitutionalChallengeFiling::class,
        'F-JDG-004' => Handlers\ConstitutionalFinding::class,
        'F-JDG-005' => Handlers\RemedyRecommendation::class,
        'F-JDG-006' => Handlers\JudicialRemedyApplication::class,
        'F-JDG-007' => Handlers\EmergencyPowersReview::class,
        'F-JDG-008' => Handlers\PetitionConstitutionalReview::class,
        'F-LEG-035' => Handlers\JudiciaryOverrideVote::class,

        // ── Phase F — the four jurisdiction processes (Art. V §2/§7/§8). The
        // three previously-dangling catalog forms now ride the chamber-act
        // adoption lane: F-LEG-028 recognizes a powerless cultural institution
        // on a supermajority; F-LEG-029 union (formation/join/exit) and F-LEG-030
        // disintermediation OPEN their dual-meter / unanimity constituent process
        // on adoption. Border settlement + restoration are services-with-audit
        // (not catalog forms). ─────────────────────────────────────────────────
        'F-LEG-028' => Handlers\CulturalInstitutionRecognitionVote::class,
        'F-LEG-029' => Handlers\UnionFormationJoinVote::class,
        'F-LEG-030' => Handlers\DisintermediationVote::class,

        // ── Phase K-1 — the civic record plane (public square + halls). F-SOC-001
        // opens a thread/post — NO ROLE GATE, the commons is open (Art. I; operator
        // correction 2026-06-27), matching the catalog block above and
        // SocialThreadPost::requiredRoles() === []. F-SOC-002 (testimony →
        // PublicRecordService::publish) registers in K1-C and IS residency-gated;

        // powers-age lane (W-0715, W-0716): war declaration, military allocation, age of majority.
        'F-LEG-045' => Handlers\WarDeclaration::class,
        'F-LEG-046' => Handlers\MilitaryResourceAllocation::class,
        'F-LEG-047' => Handlers\AgeOfMajorityAct::class,
        'F-LEG-018' => Handlers\JudiciaryConversionAct::class,
        // Lane court-paths (W-0687): dissolution rides the reserved judiciary_dissolution kind.
        'F-LEG-044' => Handlers\JudiciaryDissolutionAct::class,

        // ── Phase E — cases / juries / advocates scope
        // (PHASE_E_DESIGN_cases_juries §B: the adjudication core. F-IND-015
        // registers the bar (R-21); F-IND-017 / F-ADV-001 open cases (the
        // double-jeopardy bar runs at the validator stage); F-ADV-002/003/004
        // are advocate hearing filings under the attach-window gate; F-JDG-001
        // accepts + panels (odd ≥3, en-banc), F-JDG-002 empanels the jury,
        // F-JDG-003 publishes the opinion + closes, F-JDG-009 sentences a
        // guilty verdict, F-JDG-010 issues a warrant (Art. II §8 facts).
        // F-JDG-011/012/013 advance hearing/deliberation/dismissal and
        // F-JDG-014 rules on a motion or evidence (IO-1, operator ruling
        // 2026-09-13). The VERDICT is NOT a form — it is a CaseService
        // transition behind a judge-only route (CaseController::verdict).)
        'F-IND-015' => Handlers\AdvocateRegistration::class,
        'F-IND-017' => Handlers\CaseFiling::class,
        // F-IND-027 — Appeal Filing (IO-2): opens the appeal case + moves the
        // original decided|sentenced → appealed (CaseService::openAppeal).
        'F-IND-027' => Handlers\AppealFiling::class,
        'F-IND-019' => Handlers\WorkApplication::class,
        'F-IND-020' => Handlers\ResidentAgreement::class,
        'F-IND-021' => Handlers\ShareTrade::class,
        'F-IND-022' => Handlers\MarketplaceListingOrder::class,
        'F-IND-023' => Handlers\FundsTransfer::class,
        'F-IND-024' => Handlers\AssetRegistration::class,
        'F-ADV-001' => Handlers\AdvocateCaseFiling::class,
        'F-ADV-002' => Handlers\MotionFiling::class,
        'F-ADV-003' => Handlers\EvidenceSubmission::class,
        'F-ADV-004' => Handlers\BriefFiling::class,
        'F-JDG-001' => Handlers\CaseAcceptanceAndPanelAssignment::class,
        'F-JDG-002' => Handlers\JurySelectionOrder::class,
        'F-JDG-003' => Handlers\OpinionRulingFiling::class,
        'F-JDG-009' => Handlers\SentencingOrder::class,
        'F-JDG-010' => Handlers\WarrantIssuance::class,
        'F-JDG-011' => Handlers\HearingOrder::class,
        'F-JDG-012' => Handlers\DeliberationOrder::class,
        'F-JDG-013' => Handlers\DismissalOrder::class,
        'F-JDG-014' => Handlers\MotionEvidenceRuling::class,
        // Lane middle-layer (W-0710): the closing of a dissolved middle layer.
        'F-JDG-021' => Handlers\CaseVenueOrder::class,
        'F-LEG-048' => Handlers\MiddleLayerClosingStep::class,

        // ── Phase E — challenge & law scope (PHASE_E_DESIGN_challenge_law §B/§D:
        // the Art. IV §5 machine — F-IND-016 absolute-right filing → F-JDG-004
        // finding → F-JDG-005 remedy+windows → the three paths. F-JDG-006 is
        // the §5.5 judicial remedy (also the CLK-11 fired path); F-JDG-007
        // emergency review (Art. II §7); F-JDG-008 the real petition review
        // (supersedes the Phase C stub); F-LEG-035 the supermajority override
        // (Path 2, riding the chamber_vote_proposal lane). Path 1 reuses the
        // already-registered F-LEG-003 — no new handler.)
        'F-IND-016' => Handlers\ConstitutionalChallengeFiling::class,
        'F-JDG-004' => Handlers\ConstitutionalFinding::class,
        'F-JDG-005' => Handlers\RemedyRecommendation::class,
        'F-JDG-006' => Handlers\JudicialRemedyApplication::class,
        'F-JDG-007' => Handlers\EmergencyPowersReview::class,
        'F-JDG-008' => Handlers\PetitionConstitutionalReview::class,
        'F-LEG-035' => Handlers\JudiciaryOverrideVote::class,

        // ── Phase F — the four jurisdiction processes (Art. V §2/§7/§8). The
        // three previously-dangling catalog forms now ride the chamber-act
        // adoption lane: F-LEG-028 recognizes a powerless cultural institution
        // on a supermajority; F-LEG-029 union (formation/join/exit) and F-LEG-030
        // disintermediation OPEN their dual-meter / unanimity constituent process
        // on adoption. Border settlement + restoration are services-with-audit
        // (not catalog forms). ─────────────────────────────────────────────────
        'F-LEG-028' => Handlers\CulturalInstitutionRecognitionVote::class,
        'F-LEG-029' => Handlers\UnionFormationJoinVote::class,
        'F-LEG-030' => Handlers\DisintermediationVote::class,

        // ── Phase K-1 — the civic record plane (public square + halls). F-SOC-001
        // opens a thread/post — NO ROLE GATE, the commons is open (Art. I; operator
        // correction 2026-06-27), matching the catalog block above and
        // SocialThreadPost::requiredRoles() === []. F-SOC-002 (testimony →
        // PublicRecordService::publish) registers in K1-C and IS residency-gated;
        // F-SOC-003 (the carve-out removal, judicial-office-gated) in K1-E.
        // (This comment previously read "residency-only" and was never updated after
        // the correction — the third artefact teaching a gate the code does not
        // enforce, and the most damaging of them, because it sits inside the file
        // that DEFINES the rule: anyone re-deriving it here got either answer
        // depending on which comment they reached first.)
        'F-SOC-001' => Handlers\SocialThreadPost::class,
        'F-SOC-002' => Handlers\SocialTestimonyFiling::class,
        'F-SOC-003' => Handlers\SocialRemoval::class,
        // ── Phase K-3 (K3-I.4) — the M-5 physical-law legal-compliance floor (operator-plane, systemOnly).
        'F-SOC-004' => Handlers\LegalComplianceRemoval::class,

        // ── Phase K-2 — the education engine (Wave 3, ruling A5). F-EDU-001
        // records the pass the training gate reads (§5.2 READING RULE) and is
        // itself NEVER act-gated — it is the door the gate's redirect points
        // to. F-EDU-002 records the publication act; its IP dedication goes
        // through CgcIpRegisterService::dedicate() only. Both handlers refuse
        // answer content outright (K2_ENGINE_PLAN §2). ──────────────────────
        'F-EDU-001' => Handlers\TrainingCompletion::class,
        'F-EDU-002' => Handlers\TrainingMaterialPublication::class,

        // ── Lane public-finance (W-0703) ────────────────────────────────────
        'F-TRE-005' => Handlers\PublicFinanceActSchedule::class,
        'F-IND-018' => Handlers\TaxReturn::class,
        'F-TRE-006' => Handlers\BorrowingAction::class,
        'F-TRE-007' => Handlers\GrantApplicationFiling::class,
        'F-TRE-008' => Handlers\GrantDecision::class,
    ];

    /**
     * Resolve any form ID (canonical or pure alias) to its canonical ID.
     *
     * @throws InvalidArgumentException for IDs in neither set.
     */
    public static function canonical(string $id): string
    {
        $id = strtoupper(trim($id));

        if (isset(self::FORMS[$id])) {
            return $id;
        }

        if (isset(self::ALIASES[$id])) {
            return self::ALIASES[$id];
        }

        throw new InvalidArgumentException("Unknown constitutional form ID [{$id}].");
    }

    /** Whether the ID resolves to a canonical form (alias-tolerant). */
    public static function exists(string $id): bool
    {
        $id = strtoupper(trim($id));

        return isset(self::FORMS[$id]) || isset(self::ALIASES[$id]);
    }

    /**
     * Full metadata for a form (alias-tolerant input).
     *
     * @return array{id: string, name: string, roles: list<string>, aliases: list<string>, catalog_drift: array<string, string>, handler: class-string|null}
     */
    public static function meta(string $id): array
    {
        $canonical = self::canonical($id);

        $aliases = array_keys(array_filter(self::ALIASES, fn (string $target) => $target === $canonical));

        $drift = [];
        foreach (self::CATALOG_DRIFT as $stale => [$target, $where]) {
            if ($target === $canonical) {
                $drift[$stale] = $where;
            }
        }

        return [
            'id' => $canonical,
            'name' => self::FORMS[$canonical]['name'],
            'roles' => self::FORMS[$canonical]['roles'],
            'aliases' => $aliases,
            'catalog_drift' => $drift,
            'handler' => self::HANDLERS[$canonical] ?? null,
        ];
    }

    /** Handler class for a canonical form ID, or null when not yet implemented. */
    public static function handlerFor(string $canonicalId): ?string
    {
        return self::HANDLERS[$canonicalId] ?? null;
    }

    /** @return list<string> all 133 canonical form IDs. */
    public static function ids(): array
    {
        return array_keys(self::FORMS);
    }
}
