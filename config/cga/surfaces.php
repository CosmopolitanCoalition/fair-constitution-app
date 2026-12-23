<?php

/*
|--------------------------------------------------------------------------
| CGA surface registry (DESIGN_frontend_port.md §D1)
|--------------------------------------------------------------------------
|
| The server-side successor of the mockups' window.CGA_PAGE blocks: every
| Inertia page passes `'surface' => SurfaceMeta::for('<id>')`. One registry
| feeds the page scaffold (title/eyebrow/About panel), the sidebar
| aria-current (nav), the footer citation line, and — because form entries
| resolve names/aliases through App\Domain\Forms\FormRegistry — the same
| canonical form table the constitutional engine validates against.
|
| Record shape:
|   id        registry key (mirrors the mockup file id, .html dropped)
|   title     <h1> / <Head> title
|   module    eyebrow label (civic | electoral | … | system | auth)
|   nav       sidebar item id carrying aria-current (resources/js/registry/surfaces.js)
|   roles     R-xx codes the surface addresses (display, not a gate)
|   workflows WF-xx ids listed in the About panel
|   forms     [['id' => F-xx, 'availableTo' => [R-xx] (default: registry
|             roles), 'citation' => '…'], …] — name + alias resolved from
|             FormRegistry by SurfaceMeta::for()
|   clocks    CLK-xx ids cited on the surface
|   citation  the constitutional footer line (mono)
|
| Contract data sourced from docs/archive/2026-06/plans/institutions/EXPLORE_civic_electoral.md
| and the corresponding mockup CGA_PAGE blocks (mockups/civic/*, system/*).
*/

return [

    'civic/home' => [
        'title'     => 'Civic home',
        'module'    => 'civic',
        'nav'       => 'home',
        // R-01 included: a fresh registrant lands here pre-residency (WI-8).
        'roles'     => ['R-01', 'R-03', 'R-04'],
        'workflows' => ['WF-CIV-02', 'WF-CIV-04', 'WF-CIV-06', 'WF-CIV-08'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Voting and candidacy unlocked, no other requirements · Art. I; Art. V §1',
    ],

    'civic/residency' => [
        'title'     => 'Residency',
        'module'    => 'civic',
        'nav'       => 'home',
        'roles'     => ['R-01', 'R-02', 'R-03'],
        'workflows' => ['WF-CIV-02'],
        'forms'     => [
            ['id' => 'F-IND-003', 'availableTo' => ['R-01'], 'citation' => 'Art. I (Right to Reside)'],
            ['id' => 'F-IND-005', 'availableTo' => ['R-01'], 'citation' => 'Art. I · CLK-05 (system background pings)'],
            ['id' => 'F-IND-006', 'availableTo' => ['R-02'], 'citation' => 'Art. I; Art. V §1 (system-filed on threshold)'],
            ['id' => 'F-IND-030', 'availableTo' => ['R-01'], 'citation' => 'Art. I (the owner of a box verifies a person of the box; a verification removes the wait and is never a condition of a right)'],
            ['id' => 'F-IND-031', 'availableTo' => ['R-04'], 'citation' => 'Art. I (a verified resident vouches for a person who claims a home in the same place)'],
            ['id' => 'F-IND-032', 'availableTo' => ['R-01'], 'citation' => 'Art. I (the voucher takes back a vouch until the vouchers reach the number)'],
        ],
        'clocks'    => ['CLK-05'],
        'citation'  => 'Residency verified → all associations → rights unlocked · Art. I; Art. V §1 · CLK-05',
    ],

    'civic/my-record' => [
        'title'     => 'My record',
        'module'    => 'civic',
        'nav'       => 'my-record',
        'roles'     => ['R-03', 'R-04'],
        'workflows' => ['WF-SYS-03', 'WF-SYS-04'],
        'forms'     => [
            ['id' => 'F-IND-002', 'availableTo' => ['R-01'], 'citation' => 'Art. I (self-managed profile)'],
        ],
        'clocks'    => [],
        'citation'  => 'Participation is public; ballot choices are secret · Art. II §2',
    ],

    'civic/identity-verification' => [
        'title'     => 'Identity verification',
        'module'    => 'civic',
        'nav'       => 'home',
        'roles'     => ['R-01'],
        'workflows' => ['WF-CIV-01'],
        'forms'     => [
            ['id' => 'F-IND-004', 'availableTo' => ['R-01'], 'citation' => 'Art. I; Art. II §2 (never a rights requirement)'],
        ],
        'clocks'    => [],
        'citation'  => 'Identity verification strengthens election integrity, never a voting requirement · Art. I; Art. II §2',
    ],

    'auth/register' => [
        'title'     => 'Create your account',
        'module'    => 'civic',
        'nav'       => 'home',
        'roles'     => ['R-01'],
        'workflows' => ['WF-CIV-01'],
        'forms'     => [
            ['id' => 'F-IND-001', 'availableTo' => ['R-01'], 'citation' => 'Art. I (inherent rights)'],
            ['id' => 'F-IND-002', 'availableTo' => ['R-01'], 'citation' => 'Art. I'],
        ],
        'clocks'    => [],
        'citation'  => 'Registration is open to any person. Rights are inherent · Art. I',
    ],

    // Front-door sign-in surfaces (LE-5). Standalone pages with no shell; they
    // mount a Learn-only command bar and provide these ids so the drawer
    // resolves the authored K-2 guidance. No controller passes SurfaceMeta for
    // them yet; the record exists so the education generator's join holds and
    // any later server pass can adopt it.
    'auth/login' => [
        'title'     => 'Log in',
        'module'    => 'civic',
        'nav'       => 'home',
        'roles'     => ['R-01'],
        'workflows' => ['WF-CIV-01'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Signing in recognises your record; rights ride with residency, not the session · Art. I',
    ],

    'auth/operator-login' => [
        'title'     => 'Operator sign-in',
        'module'    => 'system',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Operator status is infrastructure and confers no governance standing · Art. I',
    ],

    'legislature/index' => [
        'title'     => 'Legislatures',
        'module'    => 'jurisdictions',
        'nav'       => 'legislatures',
        'roles'     => [],
        'workflows' => ['WF-JUR-01'],
        'forms'     => [],
        'clocks'    => ['CLK-06'],
        'citation'  => 'Every legislature sized by the cube-root law; 5–9 seats per district · Art. II §2',
    ],

    /*
    |----------------------------------------------------------------------
    | Phase B — electoral surfaces (FE-B0; PHASE_B_DESIGN_frontend.md §B)
    |----------------------------------------------------------------------
    | Contract data from the mockup CGA_PAGE blocks (mockups/electoral/*)
    | plus the design's §B per-page surface rows. Pages land in FE-B2…B8;
    | registering the ids first lets every controller pass
    | SurfaceMeta::for() from day one.
    */

    'elections/detail' => [
        'title'     => 'Election detail',
        'module'    => 'electoral',
        'nav'       => 'elections',
        'roles'     => ['R-03', 'R-04', 'R-08'],
        'workflows' => ['WF-ELE-01'],
        'forms'     => [
            ['id' => 'F-ELB-001', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · CLK-21 (X pre-published with the order)'],
            ['id' => 'F-ELB-004', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 (transparent election process)'],
            ['id' => 'F-ELB-006', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · requires certification first'],
        ],
        'clocks'    => ['CLK-01', 'CLK-18', 'CLK-21', 'CLK-07'],
        'citation'  => 'General election cycle · two-phase open ballot · Art. II §2 · CLK-18 · CLK-21',
    ],

    'elections/candidacy-registration' => [
        'title'     => 'Candidacy registration',
        'module'    => 'electoral',
        'nav'       => 'candidacy',
        'roles'     => ['R-03', 'R-06'],
        'workflows' => ['WF-CIV-05'],
        'forms'     => [
            ['id' => 'F-IND-011', 'availableTo' => ['R-03'], 'citation' => 'Art. I (Right to Stand for Office)'],
            ['id' => 'F-ELB-002', 'availableTo' => ['R-08'], 'citation' => 'Art. I · residency is the only check'],
        ],
        'clocks'    => ['CLK-18'],
        'citation'  => 'Right to stand: residency is the only requirement · Art. I · CLK-18',
    ],

    /* 'elections/candidate-profile' removed 2026-07-29 (operator ruling A4):
       absorbed into social/profile's Candidacy tab (v3.2 0a) — the F-CAN-001/
       002/003 surface metadata lives on the profile's surface record. */

    'elections/open-ballot' => [
        'title'     => 'Open ballot',
        'module'    => 'electoral',
        'nav'       => 'open-ballot',
        'roles'     => ['R-03', 'R-04', 'R-06'],
        'workflows' => ['WF-CIV-08', 'WF-ELE-01', 'WF-CIV-05'],
        // No citizen-facing F-ID: approve/revoke are engine actions
        // (audit-chained) — matching the mockup's empty `forms` contract.
        'forms'     => [],
        'clocks'    => ['CLK-18', 'CLK-21'],
        'citation'  => 'Approval phase · finalists X = f(seats) · CLK-21 · Art. II §2',
    ],

    'elections/ranked-ballot' => [
        'title'     => 'Ranked ballot',
        'module'    => 'electoral',
        'nav'       => 'ranked-ballot',
        'roles'     => ['R-04'],
        'workflows' => ['WF-CIV-04', 'WF-ELE-01'],
        'forms'     => [
            ['id' => 'F-IND-007', 'availableTo' => ['R-04'], 'citation' => 'Art. II §2'],
            ['id' => 'F-IND-008', 'availableTo' => ['R-04'], 'citation' => 'Art. II §6'],
        ],
        'clocks'    => ['CLK-21'],
        'citation'  => 'F-IND-007 ballot submission · STV with Droop quota · Art. II §2',
    ],

    'elections/results' => [
        'title'     => 'Results',
        'module'    => 'electoral',
        'nav'       => 'results',
        'roles'     => ['R-03', 'R-04', 'R-08'],
        'workflows' => ['WF-ELE-01', 'WF-ELE-05'],
        'forms'     => [
            ['id' => 'F-ELB-004', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 (transparent election process)'],
            ['id' => 'F-ELB-006', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · recount = audit re-run, no hand count'],
        ],
        'clocks'    => [],
        'citation'  => 'STV with Droop quota · Gregory transfers · Art. II §2',
    ],

    'elections/board-console' => [
        'title'     => 'Election board console',
        'module'    => 'electoral',
        'nav'       => 'election-board-console',
        'roles'     => ['R-08'],
        'workflows' => [
            'WF-ELE-01', 'WF-ELE-02', 'WF-ELE-03', 'WF-ELE-04', 'WF-ELE-05',
            'WF-ELE-06', 'WF-ELE-07', 'WF-ELE-08', 'WF-ELE-09', 'WF-ELE-10',
        ],
        'forms'     => [
            ['id' => 'F-ELB-001', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · CLK-21 (X pre-published with the order)'],
            ['id' => 'F-ELB-002', 'availableTo' => ['R-08'], 'citation' => 'Art. I · residency is the only check'],
            ['id' => 'F-ELB-003', 'availableTo' => ['R-08'], 'citation' => 'Art. II §8 · prereq: chamber seats > 9'],
            ['id' => 'F-ELB-004', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · winners granted roles'],
            ['id' => 'F-ELB-005', 'availableTo' => ['R-08'], 'citation' => 'Art. II §6 · CLK-17 (petition at threshold)'],
            ['id' => 'F-ELB-006', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 · requires certification first'],
        ],
        'clocks'    => ['CLK-01', 'CLK-04', 'CLK-18', 'CLK-21'],
        'citation'  => 'Independent election board, politically neutral · Art. II §2',
    ],

    'elections/vacancy-countback' => [
        'title'     => 'Vacancy countback',
        'module'    => 'electoral',
        'nav'       => 'election-board-console',
        'roles'     => ['R-08'],
        'workflows' => ['WF-ELE-03', 'WF-ELE-04'],
        'forms'     => [
            // Alias 'F-LEG-030' (renumbering drift) resolves via FormRegistry.
            ['id' => 'F-LEG-036', 'availableTo' => ['R-09', 'R-10'], 'citation' => 'Art. II §5 · creates the vacancy record → triggers countback'],
            ['id' => 'F-ELB-004', 'availableTo' => ['R-08'], 'citation' => 'Art. II §2 (transparent election process)'],
            ['id' => 'F-ELB-001', 'availableTo' => ['R-08'], 'citation' => 'Art. II §5 · special election 90–180 d · CLK-04'],
        ],
        'clocks'    => ['CLK-04'],
        'citation'  => 'Countback re-runs prior ballots · special election 90–180 d on failure · Art. II §5 · CLK-04',
    ],

    // FE-B1 dev harness — every Electoral component in every state, rendered
    // from resources/js/fixtures/electoral.json. Dev-gated route only.
    'dev/electoral-kit' => [
        'title'     => 'Electoral component kit',
        'module'    => 'electoral',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Dev harness: fixture-first component verification (FE-B1) · not product UI',
    ],

    'system/audit-chain' => [
        'title'     => 'Audit chain',
        'module'    => 'system',
        'nav'       => 'audit-chain',
        'roles'     => [],
        'workflows' => ['WF-SYS-04'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Invalid transitions rejected pre-commit; complete tamper-evident history · Art. VII · CGA §6.2, §6.4',
    ],

    /*
    |----------------------------------------------------------------------
    | Phase C — legislature / civic / system surfaces (FE-C0;
    | PHASE_C_DESIGN_frontend.md §B + §B "Surface registry")
    |----------------------------------------------------------------------
    | Contract data from each mockup's CGA_PAGE block
    | (mockups/legislature/*, civic/{petitions,petition-detail,relocation},
    | system/{public-records,term-sync}) + the EXPLORE contract tables.
    | Per-form citations carry the mockup form cards' `basis` strings
    | (mockups/assets/js/fixtures.js forms[]); fixture-specific tallies in
    | page citations ("5 of 9") are generalized — the registry serves every
    | chamber, not the mockup's New York County. Pages land in FE-C2…C11.
    */

    'legislature/legislature-home' => [
        'title'     => 'Chamber',
        'module'    => 'legislature',
        'nav'       => 'legislature-home',
        'roles'     => ['R-09', 'R-10', 'R-11', 'R-12', 'R-13', 'R-29'],
        'workflows' => ['WF-LEG-01', 'WF-LEG-02'],
        'forms'     => [
            // The WF-LEG-01 first-sessions checklist, in constituting order.
            ['id' => 'F-LEG-001', 'citation' => 'Art. II §1 (oath / seating acceptance)'],
            ['id' => 'F-LEG-008', 'citation' => 'Art. II §3 (Speaker election: supermajority RCV)'],
            ['id' => 'F-LEG-032', 'citation' => 'Art. II §2 (rules of order)'],
            ['id' => 'F-LEG-033', 'citation' => 'Art. II §2 (ethics code: binds all elected officials and civil officers)'],
            ['id' => 'F-LEG-013', 'citation' => 'Art. II §2 (independent administrative office)'],
            ['id' => 'F-LEG-012', 'citation' => 'Art. II §2 (proper election board: bootstrap board retired)'],
            ['id' => 'F-LEG-009', 'citation' => 'Art. II §4 (committees by supermajority)'],
        ],
        'clocks'    => ['CLK-01', 'CLK-10'],
        'citation'  => 'Legislature constituted by certified election · Art. II §1–4',
    ],

    'legislature/session-console' => [
        'title'     => 'Session console',
        'module'    => 'legislature',
        'nav'       => 'session-console',
        'roles'     => ['R-09', 'R-10'],
        'workflows' => ['WF-LEG-05', 'WF-LEG-09', 'WF-LEG-20', 'WF-SYS-02'],
        'forms'     => [
            ['id' => 'F-SPK-001', 'citation' => 'Art. II §2 (Hold Regular Meetings; Execute in Constitutional Order)'],
            ['id' => 'F-SPK-002', 'citation' => 'Art. II §2 (Execute Legislative Priorities) · slots 1–2 locked, hardened'],
            ['id' => 'F-SPK-003', 'citation' => 'Art. II §2 (Peg Quorum)'],
            ['id' => 'F-SPK-008', 'citation' => 'Art. II §2 (compel attendance) · WF-LEG-20'],
            ['id' => 'F-SPK-009', 'citation' => 'Art. II §2 (Publish Public Records) · adjourning re-arms CLK-02'],
            ['id' => 'F-LEG-002', 'citation' => 'Art. II §2 (Peg Quorum): feeds the quorum call, never a vote denominator'],
            ['id' => 'F-LEG-004', 'citation' => 'Art. II §2 (Peg Quorum)'],
            ['id' => 'F-LEG-006', 'citation' => 'Art. II §2 (Publish Public Records) · WF-SYS-03'],
            ['id' => 'F-LEG-007', 'citation' => 'Art. II §2 (Rules of Order)'],
        ],
        'clocks'    => ['CLK-02', 'CLK-03'],
        'citation'  => 'Peg quorum of all serving, never of those present · constitutional order of business · Art. II §2',
    ],

    'legislature/bills' => [
        'title'     => 'Bills',
        'module'    => 'legislature',
        'nav'       => 'bills',
        'roles'     => ['R-09', 'R-10', 'R-11', 'R-12', 'R-13'],
        'workflows' => ['WF-LEG-06', 'WF-LEG-07', 'WF-LEG-14'],
        'forms'     => [
            ['id' => 'F-LEG-003', 'citation' => 'Art. II §2 (Enact Laws via Art. V §4): scale & scope fixed at introduction'],
            ['id' => 'F-LEG-028', 'citation' => 'Art. V §2 (single-chamber cultural institution recognition)'],
        ],
        'clocks'    => [],
        'citation'  => 'Scale & scope declared at introduction · Art. II §2 via Art. V §4',
    ],

    'legislature/bill-detail' => [
        'title'     => 'Bill detail',
        'module'    => 'legislature',
        'nav'       => 'bills',
        'roles'     => ['R-09', 'R-10', 'R-11', 'R-12'],
        'workflows' => ['WF-LEG-06', 'WF-LEG-07'],
        'forms'     => [
            ['id' => 'F-LEG-004', 'citation' => 'Art. II §2 (Peg Quorum)'],
            ['id' => 'F-LEG-005', 'citation' => 'Art. II §4 (majority of all committee members)'],
            // Operator ruling 2026-12-19 (bill-readings): a reading is read, moved past or objected to here.
            ['id' => 'F-LEG-052', 'citation' => 'Art. II §2 (readings of a bill)'],
        ],
        'clocks'    => [],
        'citation'  => 'Majority of all serving · supermajority = ceil(serving × 2/3) · Art. II §2; Art. V §3',
    ],

    'legislature/committees' => [
        'title'     => 'Committees',
        'module'    => 'legislature',
        'nav'       => 'committees',
        'roles'     => ['R-09', 'R-10', 'R-11', 'R-13'],
        'workflows' => ['WF-LEG-03', 'WF-LEG-04', 'WF-LEG-13'],
        'forms'     => [
            ['id' => 'F-LEG-009', 'citation' => 'Art. II §4 (committee creation: supermajority act)'],
            ['id' => 'F-LEG-010', 'citation' => 'Art. II §4 · faction-independent (every member ranks every committee)'],
            ['id' => 'F-SPK-005', 'citation' => 'Art. II §3 (Committee Assignments) · normalized-quota tie-break (ledger #q2)'],
            ['id' => 'F-LEG-011', 'citation' => 'Art. II §4 (chair/alternate: whole-legislature RCV)'],
        ],
        'clocks'    => [],
        'citation'  => 'Faction-independent assignment · normalized-quota tie-break · Art. II §4 · as implemented',
    ],

    'legislature/committee-detail' => [
        'title'     => 'Committee detail',
        'module'    => 'legislature',
        'nav'       => 'committees',
        'roles'     => ['R-11', 'R-12', 'R-13'],
        'workflows' => ['WF-LEG-08', 'WF-LEG-13'],
        'forms'     => [
            ['id' => 'F-CHR-001', 'availableTo' => ['R-12', 'R-13'], 'citation' => 'Art. II §4 (meeting call)'],
            ['id' => 'F-CHR-002', 'availableTo' => ['R-12', 'R-13'], 'citation' => 'Art. II §4 (committee agenda)'],
            ['id' => 'F-CHR-005', 'availableTo' => ['R-12', 'R-13'], 'citation' => 'Art. II §4 (meeting open)'],
            ['id' => 'F-CHR-006', 'availableTo' => ['R-12', 'R-13'], 'citation' => 'Art. II §4 (adjournment and minutes)'],
            ['id' => 'F-CHR-007', 'citation' => 'Art. II §2 (a committee, a court or a public board gives its presiding person the power to stop the transcript, or takes it back)'],
            ['id' => 'F-CHR-003', 'citation' => 'Art. II §4 · enabled only after the committee vote passes'],
            ['id' => 'F-CHR-004', 'citation' => 'Art. II §4 (report → public record)'],
            ['id' => 'F-LEG-005', 'citation' => 'Art. II §4 (majority of all committee members)'],
        ],
        'clocks'    => [],
        'citation'  => 'Committee hearing: testimony, vote, referral, report · Art. II §4',
    ],

    'legislature/speaker-tools' => [
        'title'     => 'Speaker tools',
        'module'    => 'legislature',
        'nav'       => 'speaker-tools',
        'roles'     => ['R-10'],
        'workflows' => ['WF-LEG-02', 'WF-LEG-05', 'WF-LEG-17', 'WF-LEG-20'],
        'forms'     => [
            ['id' => 'F-SPK-001', 'citation' => 'Art. II §2 (Hold Regular Meetings; Execute in Constitutional Order)'],
            ['id' => 'F-SPK-002', 'citation' => 'Art. II §2 (Execute Legislative Priorities)'],
            ['id' => 'F-SPK-003', 'citation' => 'Art. II §2 (Peg Quorum)'],
            ['id' => 'F-SPK-004', 'citation' => 'Art. II §3 (Tie-Breaking Vote)'],
            ['id' => 'F-SPK-005', 'citation' => 'Art. II §3 (Committee Assignments)'],
            ['id' => 'F-SPK-006', 'citation' => 'Art. II §3 (Facilitation)'],
            ['id' => 'F-SPK-007', 'citation' => 'Art. II §3 (Judicial Role) · own-case presiding blocked in code'],
            ['id' => 'F-SPK-008', 'citation' => 'Art. II §2 (compel attendance)'],
            ['id' => 'F-SPK-009', 'citation' => 'Art. II §2 (Publish Public Records)'],
            ['id' => 'F-SPK-011', 'citation' => 'Art. II §3 (the Speaker puts a waiting question to the vote)'],
            ['id' => 'F-SPK-012', 'citation' => 'Art. II §3 (the Speaker closes a vote that is due, ends an open vote or moves its closing time) · CLK-23 closes a due vote too'],
            ['id' => 'F-SPK-013', 'citation' => 'Art. II §3 (the Speaker joins similar waiting questions and sets their order)'],
            ['id' => 'F-LEG-053', 'citation' => 'Art. II §2 (a significant minority requires that a waiting question be put)'],
        ],
        'clocks'    => ['CLK-02', 'CLK-23'],
        'citation'  => 'Politically neutral · votes only to break ties · Art. II §3',
    ],

    'legislature/institution-acts' => [
        'title' => 'Institution acts', 'module' => 'legislature', 'nav' => 'legislature-home',
        'roles' => ['R-09', 'R-10'], 'workflows' => ['WF-EXE-01', 'WF-EXE-02', 'WF-EXE-04', 'WF-JUD-01', 'WF-JUD-02'],
        'forms' => [['id' => 'F-LEG-014'], ['id' => 'F-LEG-015'], ['id' => 'F-LEG-016'], ['id' => 'F-LEG-017'], ['id' => 'F-LEG-018'], ['id' => 'F-LEG-019'], ['id' => 'F-LEG-004'], ['id' => 'F-SPK-004']],
        'clocks' => [], 'citation' => 'Art. II §9 · Art. III §2–6 · Art. IV §2–3',
    ],

    'legislature/oversight' => [
        'title'     => 'Oversight & ethics',
        'module'    => 'legislature',
        'nav'       => 'oversight',
        'roles'     => ['R-29', 'R-09', 'R-10'],
        'workflows' => ['WF-LEG-16', 'WF-LEG-17', 'WF-LEG-12'],
        'forms'     => [
            ['id' => 'F-LEG-022', 'citation' => 'Art. III §3; Art. IV §4; Art. II §3: removal parity, supermajority of all serving'],
            // Alias 'F-LEG-030' (renumbering drift) resolves via FormRegistry.
            ['id' => 'F-LEG-036', 'citation' => 'Art. II §5 · creates the vacancy record → triggers countback'],
        ],
        'clocks'    => ['CLK-04'],
        'citation'  => 'Independent admin office · removal by supermajority · Art. II §2; Art. III §3; Art. IV §4',
    ],

    'legislature/referendums' => [
        'title'     => 'Referendums',
        'module'    => 'legislature',
        'nav'       => 'referendums',
        'roles'     => ['R-09', 'R-10'],
        'workflows' => ['WF-LEG-10', 'WF-LEG-19', 'WF-ELE-07'],
        'forms'     => [
            ['id' => 'F-LEG-023', 'citation' => 'Art. II §6: threshold derived from the act type, never editable'],
            ['id' => 'F-LEG-034', 'citation' => 'Art. II §6 · CLK-19 (population-supermajority acts shielded)'],
        ],
        'clocks'    => ['CLK-19'],
        'citation'  => 'Threshold fixed by act type · population-supermajority acts shielded · Art. II §6 · CLK-19',
    ],

    'legislature/emergency-powers' => [
        'title'     => 'Emergency powers',
        'module'    => 'legislature',
        'nav'       => 'emergency-powers',
        'roles'     => ['R-09', 'R-10'],
        'workflows' => ['WF-LEG-11', 'WF-JUD-06', 'WF-LEG-05'],
        'forms'     => [
            ['id' => 'F-LEG-024', 'citation' => 'Art. II §7: disaster or invasion only · ≤ 90 days, validated pre-vote'],
            ['id' => 'F-LEG-025', 'citation' => 'Art. II §7: fresh supermajority, fresh ≤ 90-day maximum'],
            ['id' => 'F-JDG-007', 'citation' => 'Art. II §7 (Judicial Review): available at any time, by any inhabitant'],
        ],
        'clocks'    => ['CLK-03'],
        'citation'  => 'Disaster or invasion only · ≤ 90 days · cannot disrupt civic processes · Art. II §7 · CLK-03',
    ],

    'legislature/settings' => [
        'title'     => 'Constitutional settings register',
        'module'    => 'legislature',
        'nav'       => 'settings',
        'roles'     => ['R-09', 'R-10'],
        'workflows' => ['WF-LEG-14', 'WF-LEG-15'],
        'forms'     => [
            ['id' => 'F-LEG-031', 'citation' => 'Art. VII; "unless otherwise amended" clauses: out-of-range rejected pre-vote'],
            ['id' => 'F-LEG-032', 'citation' => 'Art. II §2 (rules of order)'],
            ['id' => 'F-LEG-033', 'citation' => 'Art. II §2 (ethics code)'],
        ],
        'clocks'    => ['CLK-09', 'CLK-10'],
        'citation'  => 'Amendable within hardened bounds · out-of-range rejected pre-vote · Art. VII',
    ],

    'civic/petitions' => [
        'title'     => 'Petitions',
        'module'    => 'civic',
        'nav'       => 'petitions',
        'roles'     => ['R-03', 'R-05'],
        'workflows' => ['WF-CIV-06', 'WF-JUD-09'],
        'forms'     => [
            ['id' => 'F-IND-009', 'citation' => 'Art. II §6 (Creation of Laws by Petition)'],
            ['id' => 'F-IND-010', 'citation' => 'Art. II §6: revocable until the audited count freezes'],
        ],
        'clocks'    => ['CLK-17'],
        'citation'  => 'Creation of Laws by Petition · threshold % of population · CLK-17 · Art. II §6',
    ],

    'civic/petition-detail' => [
        'title'     => 'Petition detail',
        'module'    => 'civic',
        'nav'       => 'petitions',
        'roles'     => ['R-03', 'R-05', 'R-08', 'R-19'],
        'workflows' => ['WF-CIV-06', 'WF-JUD-09'],
        'forms'     => [
            ['id' => 'F-IND-010', 'citation' => 'Art. II §6: revocable until the audited count freezes'],
            ['id' => 'F-ELB-005', 'citation' => 'Art. II §6 (independent audit) · CLK-17'],
            ['id' => 'F-JDG-008', 'citation' => 'Art. II §6 (petitions invalidated if unconstitutional) · Planned · Phase E'],
        ],
        'clocks'    => ['CLK-17'],
        'citation'  => 'Petitions face two kill-paths: failed audit, unconstitutional finding · Art. II §6',
    ],

    // Phase K-1 — the civic record plane (public square + halls).
    'civic/public-square' => [
        'title'     => 'Public Square',
        'module'    => 'civic',
        'nav'       => 'public-square',
        'roles'     => ['R-03'],
        'forms'     => [
            ['id' => 'F-SOC-001', 'citation' => 'Art. I: the public square cannot be censored'],
        ],
        'citation'  => 'Open resident discourse · residency-only · uncensorable · Art. I',
    ],

    'civic/halls' => [
        'title'     => 'Halls of Governance',
        'module'    => 'civic',
        'nav'       => 'halls',
        'roles'     => ['R-03'],
        'forms'     => [
            ['id' => 'F-SOC-001', 'citation' => 'Art. I'],
            ['id' => 'F-SOC-002', 'citation' => 'Art. II §2: filing testimony seals it into the append-only record'],
        ],
        'citation'  => 'Deliberation tied to bills/referendums/petitions/committees · append-only · Art. II §2',
    ],

    // Phase K-3 (K3-L) — the LIVE commons over the Matrix mesh (Plane B), distinct from the Plane-A
    // record views above. Same residency-only gate; pseudonymous; a down homeserver degrades to empty.
    'civic/commons-square' => [
        'title'     => 'Live Square (Matrix)',
        'module'    => 'civic',
        'nav'       => 'commons-square',
        'roles'     => ['R-03'],
        'forms'     => [],
        'citation'  => 'The live public square over the Matrix mesh (Plane B) · residency-only · Art. I',
    ],

    'civic/commons-halls' => [
        'title'     => 'Live Halls (Matrix)',
        'module'    => 'civic',
        'nav'       => 'commons-halls',
        'roles'     => ['R-03'],
        'forms'     => [
            ['id' => 'F-SOC-002', 'citation' => 'Art. II §2: file a live message as testimony to seal it'],
        ],
        'citation'  => 'The live halls over the Matrix mesh (Plane B) · seated deliberation · Art. II §2',
    ],

    'civic/relocation' => [
        'title'     => 'Relocation',
        'module'    => 'civic',
        // Dedicated nav item (FE-C0; PHASE_C_DESIGN_frontend.md §B nav
        // integration) — the mockup parked it under civic-home.
        'nav'       => 'relocation',
        'roles'     => ['R-03'],
        'workflows' => ['WF-CIV-03'],
        // No citizen-facing F-ID: "I'm travelling" is an engine action
        // (audit-chained); "I'm moving" reuses F-IND-003 on /civic/residency.
        'forms'     => [],
        'clocks'    => ['CLK-05'],
        'citation'  => 'Association transfers with sustained residence · Art. V §1–2',
    ],

    'system/public-records' => [
        'title'     => 'Public records',
        'module'    => 'system',
        'nav'       => 'public-records',
        'roles'     => ['R-03', 'R-09'],
        'workflows' => ['WF-SYS-03'],
        'forms'     => [
            ['id' => 'F-LEG-006', 'citation' => 'Art. II §2 (Publish Public Records): corrections append, never edit'],
        ],
        'clocks'    => [],
        'citation'  => 'Public, readily available, immutable record · Art. II §2 · WF-SYS-03',
    ],

    'system/term-sync' => [
        'title'     => 'Term schedules',
        'module'    => 'system',
        'nav'       => 'term-sync',
        'roles'     => [],
        'workflows' => ['WF-SYS-01'],
        // Zero actions by design — the page's whole point is that there is
        // no skip/delay/reschedule API (PHASE_C_DESIGN_frontend.md §B.16).
        'forms'     => [],
        'clocks'    => ['CLK-01', 'CLK-09', 'CLK-10'],
        'citation'  => 'Terms expire in lockstep; election triggers derive from one clock · Art. III §3; Art. IV §3 · CLK-01 · CLK-10',
    ],

    // FE-C1 dev harness — every Phase C legislature component in every
    // state, rendered from resources/js/fixtures/legislature.json.
    // Dev-gated route only (pattern: dev/electoral-kit).
    'dev/legislature-kit' => [
        'title'     => 'Legislature component kit',
        'module'    => 'legislature',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Dev harness: fixture-first component verification (FE-C1) · not product UI',
    ],

    /*
    |----------------------------------------------------------------------
    | Phase D — executive / organizations surfaces (FE-D0;
    | PHASE_D_DESIGN_frontend.md §B + §E row FE-D0)
    |----------------------------------------------------------------------
    | Contract data from each mockup's CGA_PAGE block (mockups/executive/*,
    | mockups/organizations/*) + the EXPLORE contract tables. Per-form
    | citations carry the mockup form cards' `basis` strings
    | (mockups/assets/js/fixtures.js forms[]); fixture-specific titles
    | ("Public Works & Utilities — department detail") are generalized —
    | the registry serves every instance, not the mockup's New York County.
    | The F-BOG-001/002 ↔ F-GOV-001/002 catalog drift resolves through
    | FormRegistry as established (SurfaceMeta::form()). Pages land in
    | FE-D2…D9; registering the ids first lets every controller pass
    | SurfaceMeta::for() from day one.
    */

    'executive/executive-home' => [
        'title'     => 'Executive home',
        'module'    => 'executive',
        'nav'       => 'executive-home',
        'roles'     => ['R-14', 'R-15', 'R-16', 'R-17'],
        'workflows' => ['WF-EXE-01', 'WF-EXE-02', 'WF-EXE-03'],
        'forms'     => [
            ['id' => 'F-LEG-014', 'availableTo' => ['R-09'], 'citation' => 'Art. III §2: delegation by act; members remain seated legislators'],
            ['id' => 'F-LEG-015', 'availableTo' => ['R-09'], 'citation' => 'Art. III §3 · Art. VII: dual supermajority (own chamber + constituent jurisdictions)'],
        ],
        'clocks'    => ['CLK-10'],
        'citation'  => 'Delegated by default · conversion by dual supermajority · Art. III §2–3 · CLK-10',
    ],

    'executive/departments' => [
        'title'     => 'Department registry',
        'module'    => 'executive',
        'nav'       => 'departments',
        'roles'     => ['R-14', 'R-15', 'R-16', 'R-30'],
        'workflows' => ['WF-EXE-04', 'WF-EXE-05', 'WF-EXE-06'],
        'forms'     => [
            ['id' => 'F-LEG-016', 'availableTo' => ['R-09'], 'citation' => 'Art. II §9: department creation is an ordinary-majority act'],
            ['id' => 'F-EXE-001', 'citation' => 'Art. III §4: nomination dossier; governors are politically neutral'],
            ['id' => 'F-LEG-020', 'availableTo' => ['R-09'], 'citation' => 'Art. III §4: consent = peg-quorum majority of all serving'],
            ['id' => 'F-EXE-003', 'citation' => 'Art. III §4: removal by ordinary majority of all serving (hiring and firing)'],
        ],
        'clocks'    => ['CLK-09', 'CLK-13', 'CLK-14'],
        'citation'  => 'Departments · Art. II §9 · boards & oversight · Art. III §4 · co-determination · Art. III §6',
    ],

    'executive/department-detail' => [
        'title'     => 'Department detail',
        'module'    => 'executive',
        'nav'       => 'departments',
        'roles'     => ['R-14', 'R-15', 'R-16', 'R-18', 'R-30'],
        'workflows' => ['WF-EXE-04', 'WF-EXE-05', 'WF-EXE-06'],
        'forms'     => [
            ['id' => 'F-EXE-001', 'citation' => 'Art. III §4: triggers the F-LEG-020 consent vote (peg-quorum majority of all serving)'],
            ['id' => 'F-EXE-003', 'citation' => 'Art. III §4: good-faith competence/ethics finding; grounds published'],
        ],
        'clocks'    => ['CLK-09', 'CLK-13', 'CLK-14'],
        'citation'  => 'Department charter & board · Art. II §9 · Art. III §4 · worker seats · Art. III §6',
    ],

    'executive/department-reporting' => [
        'title'     => 'Department reporting',
        'module'    => 'executive',
        'nav'       => 'department-reporting',
        'roles'     => ['R-18'],
        'workflows' => ['WF-EXE-09'],
        'forms'     => [
            // Catalog aliases F-GOV-001/002 (renumbering drift) resolve via FormRegistry.
            ['id' => 'F-BOG-001', 'citation' => 'Art. III §4: rules implement, they cannot exceed, the charter and enabling acts'],
            ['id' => 'F-BOG-002', 'citation' => 'Art. III §4: reports to executive + legislature, published to public record'],
        ],
        'clocks'    => ['CLK-09', 'CLK-03'],
        'citation'  => 'Implementation rules & reports to executive + legislature · Art. III §4 · CLK-09',
    ],

    'executive/executive-actions' => [
        'title'     => 'Executive actions',
        'module'    => 'executive',
        'nav'       => 'executive-actions',
        'roles'     => ['R-14', 'R-15', 'R-16'],
        'workflows' => ['WF-EXE-07', 'WF-EXE-08'],
        'forms'     => [
            ['id' => 'F-EXE-005', 'citation' => 'Art. III §1 to 3: scope validated pre-issuance; rejections go on the public record'],
            ['id' => 'F-LEG-051', 'availableTo' => ['R-09'], 'citation' => 'Operator ruling 2026-12-19: the legislature of the place strikes an order, ordinary majority of all serving members in each chamber'],
            ['id' => 'F-EXE-002', 'citation' => 'Art. III §4 (Powers and Oversight): the board adopts, amends, or declines'],
            ['id' => 'F-EXE-004', 'citation' => 'Art. III §4: full and equal investigative power over overseen departments'],
        ],
        'clocks'    => ['CLK-03'],
        'citation'  => 'Orders within delegated scope · Art. III §2 to 3 · judicially reviewable · Art. IV §5',
    ],

    'organizations/org-registry' => [
        'title'     => 'Organization registry',
        'module'    => 'organizations',
        'nav'       => 'org-registry',
        'roles'     => ['R-03', 'R-23'],
        'workflows' => ['WF-ORG-01'],
        'forms'     => [
            ['id' => 'F-IND-012', 'availableTo' => ['R-03'], 'citation' => 'Art. I (Economic Freedom): any associated resident may register'],
            ['id' => 'F-ORG-001', 'citation' => 'Art. I (Economic Freedom)'],
        ],
        'clocks'    => ['CLK-13'],
        'citation'  => 'One registry, no faction layer · Art. I · Art. III §5–6',
    ],

    'organizations/org-detail' => [
        'title'     => 'Organization profile',
        'module'    => 'organizations',
        'nav'       => 'org-registry',
        'roles'     => ['R-23', 'R-24', 'R-06', 'R-07', 'R-31'],
        'workflows' => ['WF-ORG-02', 'WF-ORG-03'],
        'forms'     => [
            ['id' => 'F-ORG-001', 'citation' => 'Art. I (Economic Freedom): self-managed profile'],
            ['id' => 'F-CAN-002', 'availableTo' => ['R-06'], 'citation' => 'Art. I (Freedom of Assembly): the candidate requests'],
            ['id' => 'F-ORG-002', 'citation' => 'Art. I (Freedom of Assembly): granting confers R-07'],
            ['id' => 'F-IND-013', 'availableTo' => ['R-01'], 'citation' => 'Art. I (Freedom of Assembly): creates the membership record (R-24)'],
            ['id' => 'F-IND-014', 'availableTo' => ['R-01'], 'citation' => 'Art. III §6 (Work Councils): THE co-determination headcount feed · CLK-13 / CLK-14'],
            ['id' => 'F-ORG-011', 'availableTo' => ['R-23'], 'citation' => 'Art. I (Economic Freedom): the agent delegates a scoped task; it confers no office (R-31)'],
            ['id' => 'F-ORG-015', 'availableTo' => ['R-23'], 'citation' => 'Art. I (Economic Freedom): the agent records the map of the areas where the organization works'],
            // Lane place-links: the proceedings of an organization (and of a household), filed on its proceedings page. Roles as in FormRegistry.
            ['id' => 'F-ORG-012', 'availableTo' => ['R-01'], 'citation' => 'Art. I (Freedom of Assembly) · a member moves an internal motion'],
            ['id' => 'F-ORG-013', 'availableTo' => ['R-01'], 'citation' => 'Art. I (Freedom of Assembly) · a member calls or records an internal meeting'],
            ['id' => 'F-ORG-014', 'availableTo' => ['R-01'], 'citation' => 'Art. I (Freedom of Assembly) · a member raises an internal dispute'],
        ],
        'clocks'    => ['CLK-13', 'CLK-14'],
        'citation'  => 'Endorsements are polymorphic. Granting confers R-07 · Art. I · Art. II §2',
    ],

    'organizations/cgc-detail' => [
        'title'     => 'Common Good Corporation',
        'module'    => 'organizations',
        'nav'       => 'org-registry',
        'roles'     => ['R-09', 'R-18', 'R-25', 'R-27'],
        'workflows' => ['WF-ORG-08', 'WF-ORG-09', 'WF-ORG-04'],
        'forms'     => [
            ['id' => 'F-LEG-019', 'availableTo' => ['R-09'], 'citation' => 'Art. III §5: the legislature creates; oversight assigned at creation'],
            ['id' => 'F-EXE-003', 'availableTo' => ['R-14', 'R-15', 'R-16'], 'citation' => 'Art. III §5: removal by ordinary majority of all serving through the creating legislature'],
        ],
        'clocks'    => ['CLK-13', 'CLK-14'],
        'citation'  => 'Regulated identically to private peers · IP perpetually public domain · Art. III §5',
    ],

    'organizations/board-elections' => [
        'title'     => 'Board elections',
        'module'    => 'organizations',
        'nav'       => 'org-registry',
        'roles'     => ['R-23', 'R-24', 'R-25', 'R-26', 'R-27', 'R-28'],
        'workflows' => ['WF-ORG-05', 'WF-ORG-04'],
        'forms'     => [
            ['id' => 'F-ORG-003', 'citation' => 'Art. III §4, §6: owner track; the same PR-STV engine as public elections'],
            ['id' => 'F-ORG-004', 'citation' => 'Art. III §6: worker track; also fired system-side by CLK-13'],
            ['id' => 'F-ORG-010', 'citation' => 'Art. III §6: seated members jointly elect the board chair'],
        ],
        'clocks'    => ['CLK-13', 'CLK-14'],
        'citation'  => 'Owner STV + worker STV + joint chair RCV · Art. III §4, §6',
    ],

    'organizations/co-determination' => [
        'title'     => 'Co-determination scaling',
        'module'    => 'organizations',
        'nav'       => 'co-determination',
        'roles'     => ['R-25', 'R-27', 'R-23'],
        'workflows' => ['WF-ORG-04', 'WF-ORG-05'],
        'forms'     => [
            ['id' => 'F-ORG-004', 'citation' => 'Art. III §6: composition change re-triggers the joint chair election'],
        ],
        'clocks'    => ['CLK-13', 'CLK-14'],
        // Threshold values are AMENDABLE (CLK-13/14) — the registry line
        // states the rule, the page renders the live resolved values.
        'citation'  => 'First worker seat at the CLK-13 minimum · parity at the CLK-14 threshold · Art. III §6',
    ],

    'organizations/transfers-conversions' => [
        'title'     => 'Transfers and conversions',
        'module'    => 'organizations',
        'nav'       => 'org-registry',
        'roles'     => ['R-23', 'R-24', 'R-09'],
        'workflows' => ['WF-ORG-06', 'WF-ORG-07', 'WF-ORG-09', 'WF-ORG-10'],
        'forms'     => [
            ['id' => 'F-ORG-005', 'citation' => 'Art. I (Freedom to Contract): mutual consent mandatory, no hostile path'],
            ['id' => 'F-LEG-026', 'availableTo' => ['R-09'], 'citation' => 'Art. III §5: the only path overriding owner consent; ordinary majority of all serving'],
            ['id' => 'F-ORG-006', 'citation' => 'Art. III §5 (conversion provisions)'],
            ['id' => 'F-LEG-027', 'availableTo' => ['R-09'], 'citation' => 'Art. III §5: public→private runs through the legislature; public-domain IP stays public'],
            ['id' => 'F-ORG-007', 'citation' => 'Art. I (Economic Freedom): voluntary; judicial dissolution (WF-ORG-10) is Phase E'],
        ],
        'clocks'    => [],
        'citation'  => 'Mutual consent mandatory; monopoly path compensates ≥ fair market (hardened) · Art. III §5',
    ],

    // FE-D1 dev harness — every Phase D executive/organizations component
    // in every state, rendered from resources/js/fixtures/executive.json.
    // Dev-gated route only (pattern: dev/electoral-kit, dev/legislature-kit).
    'dev/executive-kit' => [
        'title'     => 'Executive & organizations component kit',
        'module'    => 'executive',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Dev harness: fixture-first component verification (FE-D1) · not product UI',
    ],

    /*
    |----------------------------------------------------------------------
    | Phase E — judiciary surfaces (FE-E0; PHASE_E_DESIGN_frontend.md §B)
    |----------------------------------------------------------------------
    | Contract data from each mockup's CGA_PAGE block (mockups/judiciary/*)
    | + the §B per-page surface rows. ids = mockup ids. Per-form citations
    | carry the mockup form cards' `basis` strings. PUBLIC-READ posture
    | (the defining Phase E rule, Art. II §2): dockets / opinions /
    | challenges are public record; actions gate by derived role via can.*
    | + engine 422, never a page 403. The F-IND-013 → F-IND-016 drift
    | (CATALOG_DRIFT, WF-JUD-05) resolves through FormRegistry for display
    | only. Pages land in FE-E2…E6; registering the ids first lets every
    | controller pass SurfaceMeta::for() from day one. `nav:` maps the
    | detail surfaces onto the role-gated court items — case-detail →
    | case-docket; the rest map to themselves (the JudiciaryResolverController
    | keeps the nav hrefs stable while canonical surfaces are court-scoped).
    */

    'judiciary/judiciary-home' => [
        'title'     => 'Judiciary home',
        'module'    => 'judiciary',
        'nav'       => 'judiciary-home',
        'roles'     => ['R-19', 'R-20'],
        'workflows' => ['WF-JUD-01', 'WF-JUD-02', 'WF-JUD-07'],
        'forms'     => [
            ['id' => 'F-LEG-017', 'availableTo' => ['R-09'], 'citation' => 'Art. IV §2: judiciary creation by supermajority act of the legislature'],
            ['id' => 'F-LEG-021', 'availableTo' => ['R-09'], 'citation' => 'Art. IV §2: judicial nomination confirmed by a majority of all serving members'],
            ['id' => 'F-LEG-037', 'availableTo' => ['R-09', 'R-10', 'R-11'], 'citation' => 'Constituent legislative majority or designated committee supermajority authorizes nomination before separate confirmation'],
            ['id' => 'F-LEG-038', 'availableTo' => ['R-09', 'R-10'], 'citation' => 'The creating legislature designates its judicial committee through a recorded supermajority act'],
            ['id' => 'F-LEG-018', 'availableTo' => ['R-09'], 'citation' => 'Art. IV §3: conversion to elected, dual supermajority (legislature + constituent jurisdictions)'],
            // Lane court-paths: dissolution by the legislature that created the court, same vote as creation.
            ['id' => 'F-LEG-044', 'availableTo' => ['R-09'], 'citation' => 'Art. IV §1: the creating legislature dissolves its court by the same vote that created it'],
            ['id' => 'F-LEG-054', 'availableTo' => ['R-09'], 'citation' => 'Art. II §2: the legislature adopts a map of its court by two thirds of all serving members in each chamber, and a map of itself or of a municipal area by the ordinary majority'],
        ],
        'clocks'    => ['CLK-09', 'CLK-10', 'CLK-15', 'CLK-16'],
        'citation'  => 'Appointed judiciary · panels ≥3 odd, full court for major questions · Art. IV §2; Art. IV §4 · CLK-16',
    ],

    'judiciary/case-docket' => [
        'title'     => 'Case docket',
        'module'    => 'judiciary',
        'nav'       => 'public-docket',
        'roles'     => ['R-19', 'R-20', 'R-21', 'R-03'],
        'workflows' => ['WF-JUD-03'],
        'forms'     => [
            ['id' => 'F-IND-017', 'availableTo' => ['R-03'], 'citation' => 'Art. IV §4: civil/criminal case filing; the court classifies justiciability + severity at acceptance'],
            ['id' => 'F-IND-016', 'availableTo' => ['R-03'], 'citation' => 'Art. IV §5: constitutional challenge; any inhabitant, no standing gatekeeper'],
            ['id' => 'F-ADV-001', 'availableTo' => ['R-21'], 'citation' => 'Art. I: case filing on behalf of a client'],
            ['id' => 'F-JDG-001', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: case acceptance + panel assignment with conflict screening; hardened'],
        ],
        'clocks'    => ['CLK-16'],
        'citation'  => 'Panel ≥3 and odd, scaled to severity · full court for major constitutional questions · Art. IV §4 · CLK-16',
    ],

    'judiciary/case-detail' => [
        'title'     => 'Case detail',
        'module'    => 'judiciary',
        'nav'       => 'public-docket',
        'roles'     => ['R-19', 'R-20', 'R-21', 'R-22'],
        'workflows' => ['WF-JUD-03', 'WF-JUD-04'],
        'forms'     => [
            ['id' => 'F-IND-017', 'availableTo' => ['R-03'], 'citation' => 'Art. IV §4: civil/criminal case filing'],
            ['id' => 'F-JDG-001', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: case acceptance + conflict-screened panel; hardened'],
            ['id' => 'F-JDG-002', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: jury selection order; random draw, seed published to the audit chain'],
            ['id' => 'F-ADV-002', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: motion filing'],
            ['id' => 'F-ADV-003', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: evidence submission'],
            ['id' => 'F-JDG-003', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4 to §5: opinion / ruling, commentary on the law as written or edited; on an appeal case it carries the appellate outcome (IO-2)'],
            ['id' => 'F-IND-027', 'availableTo' => ['R-03', 'R-21'], 'citation' => 'Art. II §8: appeal a decided/sentenced judgement; a party files, the parent court (or the same court en banc) hears it; criminal appeals affirm or vacate only'],
            ['id' => 'F-ADV-005', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: an advocate asks to join a case, or answers the invitation of a party'],
            ['id' => 'F-IND-028', 'availableTo' => ['R-03', 'R-19', 'R-20', 'R-21'], 'citation' => 'Art. IV §4: a party invites an advocate; a party or a judge of the case answers the request of an advocate'],
            ['id' => 'F-JDG-011', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: hearing order; opens arguments (paneled/jury_empaneled → heard)'],
            ['id' => 'F-JDG-012', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: deliberation order; submits the case (heard → deliberation)'],
            ['id' => 'F-JDG-013', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: dismissal order; not justiciable or withdrawn, with a stated reason'],
            ['id' => 'F-JDG-014', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: motion / evidence ruling; an appended follow-up with a written reason'],
            ['id' => 'F-JDG-015', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: judgment vote; each judge of the panel votes once, the app counts, the majority carries'],
            ['id' => 'F-JDG-016', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: jury seating order; a judge of the panel clears or excuses each juror and seats the jury'],
            ['id' => 'F-JDG-017', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: testimony record; a judge of the panel files what a witness said in the hearing'],
            ['id' => 'F-JDG-018', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: jury disagreement order; a judge of the panel gives the jury more time, orders a new jury, or ends the trial with no verdict'],
            ['id' => 'F-IND-029', 'availableTo' => ['R-03', 'R-21'], 'citation' => 'Art. II §8: double jeopardy claim; a party of the case, or an advocate joined to it, files it with the reason'],
            ['id' => 'F-JDG-019', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. II §8: double jeopardy claim vote; each judge of the panel votes once, the majority carries, a sustained claim ends the case'],
            ['id' => 'F-JDG-009', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. II §8: sentencing order; criminal outcome carries the double-jeopardy flag'],
            ['id' => 'F-JDG-010', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. I: warrant; stated reason and duration required'],
        ],
        'clocks'    => ['CLK-16'],
        // The verdict (deliberation → decided) is a judge-only CaseService transition, not a form —
        // it is recorded by a judge seated on the case's panel, and a criminal verdict locks double jeopardy.
        // IO-2: a party may appeal a decided/sentenced judgement (F-IND-027) — the appeal is a new linked
        // case; a criminal appeal may only affirm or vacate, and double jeopardy is never lifted (Art. II §8).
        'citation'  => 'Case lifecycle · panel ≥3 odd · Art. IV §4 · CLK-16: double jeopardy barred · Art. II §8',
    ],

    'judiciary/constitutional-challenge' => [
        'title'     => 'Constitutional challenge tracker',
        'module'    => 'judiciary',
        'nav'       => 'constitutional-challenge',
        'roles'     => ['R-03', 'R-09', 'R-19', 'R-20'],
        'workflows' => ['WF-JUD-05'],
        'forms'     => [
            ['id' => 'F-IND-016', 'availableTo' => ['R-03'], 'citation' => 'Art. IV §5: constitutional challenge filing; any inhabitant, no standing gatekeeper'],
            ['id' => 'F-JDG-004', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §5: constitutional finding (a contradiction in law)'],
            ['id' => 'F-JDG-005', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §5: remedy recommendation; sets the CLK-11/CLK-12 per-case windows'],
            ['id' => 'F-JDG-006', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §5: judiciary applies the remedy directly when the window closes; judicial_remedy law version'],
            ['id' => 'F-LEG-035', 'availableTo' => ['R-09'], 'citation' => 'Art. IV §5; Art. VII: supermajority override of all serving, cast within the veto window'],
        ],
        'clocks'    => ['CLK-11', 'CLK-12', 'CLK-16'],
        'citation'  => 'Amend, override by supermajority in the veto window, or the judiciary edits the law · Art. IV §5 · CLK-11 · CLK-12',
    ],

    'judiciary/advocate-console' => [
        'title'     => 'Advocate console',
        'module'    => 'judiciary',
        'nav'       => 'advocate-console',
        'roles'     => ['R-21', 'R-03'],
        'workflows' => ['WF-CIV-07', 'WF-JUD-03'],
        'forms'     => [
            ['id' => 'F-IND-015', 'availableTo' => ['R-03'], 'citation' => 'Art. IV §4; Art. I: advocate registration; confers R-21, keeps the bar zealous and competent'],
            ['id' => 'F-ADV-001', 'availableTo' => ['R-21'], 'citation' => 'Art. I: new case on behalf of a client; queued for acceptance + panel assignment'],
            ['id' => 'F-ADV-002', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: motion filing; stage-gated by the engine'],
            ['id' => 'F-ADV-003', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: evidence submission; on the open docket'],
            ['id' => 'F-ADV-004', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: brief / argument; accepted until deliberation'],
            ['id' => 'F-ADV-005', 'availableTo' => ['R-21'], 'citation' => 'Art. IV §4: an advocate asks to join a case, or answers the invitation of a party'],
        ],
        'clocks'    => [],
        'citation'  => 'Zealous & competent advocates · Art. IV §4 · right to legal representation · Art. I',
    ],

    'judiciary/juror-view' => [
        'title'     => 'Juror view',
        'module'    => 'judiciary',
        'nav'       => 'juror-view',
        'roles'     => ['R-22'],
        'workflows' => ['WF-JUD-04'],
        'forms'     => [
            ['id' => 'F-JDG-002', 'availableTo' => ['R-19', 'R-20'], 'citation' => 'Art. IV §4: the Jury Selection Order that created this summons'],
        ],
        'clocks'    => [],
        'citation'  => 'Jury of peers · Art. IV §4: no interference, no fees · Art. II §8',
    ],

    // FE-E1 dev harness — every Phase E judiciary component in every state,
    // rendered from resources/js/fixtures/judiciary.json. Dev-gated route
    // only (pattern: dev/electoral-kit, dev/legislature-kit, dev/executive-kit).
    'dev/judiciary-kit' => [
        'title'     => 'Judiciary component kit',
        'module'    => 'judiciary',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Dev harness: fixture-first component verification (FE-E1) · not product UI',
    ],

    /*
    |----------------------------------------------------------------------
    | mockups-v3-wiring Phase 2 — system read-only pages
    |----------------------------------------------------------------------
    | Contract data from the mockups' CGA_PAGE blocks
    | (mockups/v3/shared/clocks.html, mockups/v3/system/amendments.html).
    | Both READ-ONLY BY DESIGN — zero forms, zero actions.
    */

    'system/translation-review' => [
        'title'     => 'Verify translations',
        'module'    => 'system',
        'nav'       => 'translations',
        'roles'     => [],
        'workflows' => ['WF-SYS-03'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A machine first draft, then verified by the people who read it',
    ],

    'system/translations' => [
        'title'     => 'Translation status',
        'module'    => 'system',
        'nav'       => 'translations',
        'roles'     => [],
        'workflows' => ['WF-SYS-03'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Records publish with translations · WF-SYS-03',
    ],

    'system/clocks' => [
        'title'     => 'The clocks',
        'module'    => 'system',
        'nav'       => 'clocks',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        // The whole registry — this page IS the scheduler spec.
        'clocks'    => [
            'CLK-01', 'CLK-02', 'CLK-03', 'CLK-04', 'CLK-05', 'CLK-06', 'CLK-07',
            'CLK-08', 'CLK-09', 'CLK-10', 'CLK-11', 'CLK-12', 'CLK-13', 'CLK-14',
            'CLK-15', 'CLK-16', 'CLK-17', 'CLK-18', 'CLK-19', 'CLK-20', 'CLK-21',
        ],
        'citation'  => 'Clocks hold no state. They move other things · the registry is the scheduler spec',
    ],

    'system/amendments' => [
        'title'     => 'Amendments',
        'module'    => 'system',
        'nav'       => 'amendments',
        'roles'     => ['R-09'],
        'workflows' => ['WF-SYS-05'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Two doors: amendable settings by valid act within hardened bounds; the hardened layer only by a release passing every constitutional check · Art. VII',
    ],

    // Static contract pages (mockups/v3/shared/accessibility.html +
    // shared/constitutional-questions.html). Surface ids kept as `shared/…`
    // to match the mockup CGA_PAGE ids and the authored Learn copy in
    // registry/education.js; routed under /system (read-only, public read).
    'shared/accessibility' => [
        'title'     => 'Accessibility statement',
        'module'    => 'shared',
        'nav'       => 'accessibility',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'WCAG 2.2 AA · EN 301 549 · the interface must add no barrier the constitution forbids · Art. I',
    ],

    'shared/constitutional-questions' => [
        'title'     => 'Constitutional questions',
        'module'    => 'shared',
        'nav'       => 'constitutional-questions',
        'roles'     => [],
        'workflows' => ['WF-SYS-05'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'The seed list for the post-game redraft: every "as implemented" marker resolves here',
    ],

    // The coverage instruments (mockups/v3/shared/coverage.html +
    // coverage-ops.html). Build-team QA surfaces: they cross-check the JS nav
    // registry against the routes the app actually serves and the surfaces
    // registered HERE, and go red on drift. Public read (no user data, just
    // surface names + route paths). nav ids match the registry build-team rows.
    'shared/coverage' => [
        'title'     => 'Coverage',
        'module'    => 'shared',
        'nav'       => 'coverage',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Built from the manifest and the routes. Anything not green is Planned across the site',
    ],

    'shared/coverage-ops' => [
        'title'     => 'Coverage matrix',
        'module'    => 'shared',
        'nav'       => 'coverage-ops',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Every registry row, tour stop, and surface must resolve before handoff. That green is what "done" means',
    ],

    // Support lifecycle (ruling §10 item 7). Module `support` matches the
    // LEARN_BY_MODULE fallback; the intake at /support/report keeps its own
    // title-only PageScaffold — these two are the read/triage surfaces.
    'support/tickets' => [
        'title'     => 'Support',
        'module'    => 'support',
        'nav'       => 'support-tickets',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Reports route, they never remove: the routed six · Art. I',
    ],

    'support/ticket' => [
        'title'     => 'Support report',
        'module'    => 'support',
        'nav'       => 'support-tickets',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Reports route, they never remove: the routed six · Art. I',
    ],

    /*
    |----------------------------------------------------------------------
    | mockups-v3-wiring Phase 3c — the journeys engine
    |----------------------------------------------------------------------
    | Contract data from mockups/v3/journeys/journey.html (CGA_PAGE block)
    | + config/cga/journeys.php. Zero forms/clocks — journeys are the learn
    | layer: they nudge, never gate, and an achievement grants nothing.
    */

    'civic/journeys' => [
        'title'     => 'Journeys',
        'module'    => 'civic',
        'nav'       => 'journeys',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'An achievement never changes a vote, a seat, or what you are allowed to do.',
    ],

    'civic/journey' => [
        'title'     => 'A journey',
        'module'    => 'civic',
        'nav'       => 'journeys',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'An achievement never changes a vote, a seat, or what you are allowed to do.',
    ],

    /*
    |----------------------------------------------------------------------
    | mockups-v3-wiring Phase 3e — the monolith retirements
    |----------------------------------------------------------------------
    | Legislature/Show (5.2k) split into the overview (legislature/overview)
    | + the extracted district mapper (legislature/districts); the
    | jurisdiction viewer joins the v2 shell (jurisdictions/viewer).
    */

    'legislature/overview' => [
        'title'     => 'A legislature',
        'module'    => 'jurisdictions',
        'nav'       => 'legislatures',
        'roles'     => [],
        'workflows' => ['WF-JUR-01'],
        'forms'     => [],
        'clocks'    => ['CLK-06'],
        'citation'  => 'Every legislature sized by the cube-root law; 5–9 seats per district · Art. II §2',
    ],

    'build/progress' => [
        'title'     => 'Building the world',
        'module'    => 'jurisdictions',
        'nav'       => 'building',
        // Descriptive page metadata only — SurfaceMeta never gates a route.
        'roles'     => ['R-01', 'R-02', 'R-03', 'R-04'],
        'workflows' => ['WF-JUR-01'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Every place is given the same institutions before anyone arrives: a chamber, '
            .'an executive, a court, an election board, and somewhere to talk · Art. II §2; Art. III; Art. IV §1',
    ],

    'social/legitimacy' => [
        'title'     => 'Reach',
        'module'    => 'social',
        'nav'       => 'reach',
        // DESCRIPTIVE page metadata only — SurfaceMeta roles never gate a
        // route, and nothing here may ever become middleware. R-02 is included
        // deliberately: someone mid-residency-monitoring can read the gauge
        // like anyone else.
        'roles'     => ['R-01', 'R-02', 'R-03', 'R-04'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => ['CLK-06'],
        'citation'  => 'Reach = verified residents ÷ population estimate. A gauge, never a lever: '
            .'it changes no vote, no seat, no right. NOT the Art. VI §3 legitimacy verdict '
            .'(that is the allegiance/restoration test. See RestorationService) · Preamble; Art. I; Art. II §1',
    ],

    // ── The Atlas — the whole world on one read-only screen (lane 4, W4①) ──
    // Sits beside Reach deliberately: it is the same legitimacy_snapshots spine
    // summed to the planet, read from the nightly world_stats rollup and NEVER
    // counted live. Like Reach it offers no action, and for the same reason.
    'system/atlas' => [
        'title'     => 'The Atlas',
        'module'    => 'system',
        'nav'       => 'atlas',
        // DESCRIPTIVE only — SurfaceMeta roles never gate a route. Watching the
        // world is a citizen's business, so every role reads it alike.
        'roles'     => ['R-01', 'R-02', 'R-03', 'R-04'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A live heartbeat of the whole game. A gauge, never a lever: nothing here '
            .'changes a vote, a seat or a right, and no figure on it is ever consulted on a rights '
            .'path. A withheld number is a gap, never a zero (k-anonymity floor 5) · Preamble; Art. I',
    ],

    'social/profile' => [
        'title'     => 'Profile',
        'module'    => 'social',
        // No nav id: a person profile is reached from links (count pages,
        // the square, endorsement webs), never from the sidebar — no
        // sidebar item should light up for someone else's page.
        'nav'       => null,
        'roles'     => ['R-01', 'R-03', 'R-06', 'R-07'],
        'workflows' => ['WF-CIV-05', 'WF-CIV-08'],
        'forms'     => [
            ['id' => 'F-CAN-001', 'availableTo' => ['R-06'], 'citation' => 'Art. II §2 (campaign statement: self-managed, every edit on the record)'],
            ['id' => 'F-CAN-002', 'availableTo' => ['R-06'], 'citation' => 'Art. II §2 (endorsement request. The org\'s agent decides via F-ORG-002)'],
            ['id' => 'F-CAN-003', 'availableTo' => ['R-06'], 'citation' => 'Art. II §2 · CLK-21 (withdrawal until the ballot lock)'],
            ['id' => 'F-IND-025', 'availableTo' => ['R-04'], 'citation' => 'Art. I (a resident\'s own public endorsement of a candidacy. The endorser\'s choice, distinct from the secret approval vote and the organization handshake)'],
            ['id' => 'F-IND-026', 'availableTo' => ['R-04'], 'citation' => 'Art. I (withdraw your own endorsement while the candidacy stands and voting has not opened)'],
        ],
        'clocks'    => ['CLK-21'],
        'citation'  => 'One person, one profile: candidacy and office are tabs, never separate identities; '
            .'a pseudonym is a first-class civic life · Art. I; Art. II §2',
    ],

    'social/achievements' => [
        'title'     => 'Achievements',
        'module'    => 'social',
        'nav'       => 'achievements',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A list, never a score. Achievements decorate, they never empower. '
            .'No vote, seat, role or eligibility ever consults this page · Art. I; CI-1; PI-6',
    ],

    // ── Learn (Phase K-2 — the graded half; ruling A5) ─────────────────────
    'learn/home' => [
        'title'     => 'Learn',
        'module'    => 'education',
        'nav'       => 'learn',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Every training is open to every user. Recommended by role, hidden from '
            .'no one. Acquiring is free, acting asks · GOVERNING EFFECTIVELY (ruling A5); K2 §5.0.2',
    ],
    'learn/lesson' => [
        'title'     => 'Lesson',
        'module'    => 'education',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-EDU-001', 'citation' => 'Filed FOR you when you pass the check. Grading is server-side and the filing records the pass, never answers'],
        ],
        'clocks'    => [],
        'citation'  => 'Grading is server-side; a pass files the completion on the record and the '
            .'answer key never reaches a browser. Retakes unlimited. The check teaches, it never '
            .'filters · K2_ENGINE_PLAN §2/§3.5',
    ],
    'learn/guides' => [
        'title'     => 'Guides',
        'module'    => 'education',
        'nav'       => null,
        'roles'     => [],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Walkthroughs of the things people actually do. The live half is the '
            .'journeys engine · K2',
    ],
    'education/material-manager' => [
        'title'     => 'Manage training material',
        'module'    => 'education',
        'nav'       => 'learn',
        'roles'     => ['R-23'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-EDU-002', 'availableTo' => ['R-23'], 'citation' => 'Art. III §5 (publication under the public-domain dedication)'],
        ],
        'clocks'    => [],
        'citation'  => 'The authoring body publishes and revises training modules; lesson prose is '
            .'authored in the K-2 source, never in this form · Art. III §5 · F-EDU-002',
    ],
    'education/material-edit' => [
        'title'     => 'Edit a training module',
        'module'    => 'education',
        'nav'       => 'learn',
        'roles'     => ['R-23'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-EDU-002', 'availableTo' => ['R-23'], 'citation' => 'Art. III §5 (revise an existing module by its key)'],
        ],
        'clocks'    => [],
        'citation'  => 'A revise names an existing module and increments its revision; the answer key '
            .'never rides this form · Art. III §5 · F-EDU-002',
    ],

    'legislature/districts' => [
        'title'     => 'The district mapper',
        'module'    => 'jurisdictions',
        'nav'       => 'legislatures',
        'roles'     => ['R-08'],
        'workflows' => ['WF-JUR-01'],
        'forms'     => [
            ['id' => 'F-ELB-008', 'citation' => 'Art. II §2 (manual district draw: childless leaf giants)'],
        ],
        'clocks'    => [],
        'citation'  => 'Districts partition the jurisdiction; every district seats 5–9 · nearest rounding · Art. II §2',
    ],

    'jurisdictions/place' => [
        'title'     => 'A place',
        'module'    => 'jurisdictions',
        'nav'       => 'jurisdiction-browser',
        'roles'     => [],
        'workflows' => ['WF-JUR-01'],
        // Lane place-links: the acts a serving member files on the articles and powers pages of a place. Roles as in FormRegistry.
        'forms'     => [
            ['id' => 'F-LEG-040', 'availableTo' => ['R-09'], 'citation' => 'Art. VII · add, amend or repeal an additional article'],
            ['id' => 'F-LEG-045', 'availableTo' => ['R-09'], 'citation' => 'Art. V §5 · a declaration of war, a reserved power of the encompassing place'],
            ['id' => 'F-LEG-046', 'availableTo' => ['R-09'], 'citation' => 'Art. V §5 · an allocation of military resources'],
            ['id' => 'F-LEG-047', 'availableTo' => ['R-09'], 'citation' => 'Art. V §5 · the age of consent and of majority'],
            // Lane authority-handover (W-0690): the handover page of a place. F-LEG-050 has no role at the engine; the handler checks the operator.
            ['id' => 'F-LEG-049', 'availableTo' => ['R-09'], 'citation' => 'Art. II §2 · hand the place\'s write authority to another node, supermajority of every chamber'],
            ['id' => 'F-LEG-050', 'availableTo' => [], 'citation' => 'Art. II §2 · the operator board decides when no legislature is seated'],
        ],
    ],
    'jurisdictions/viewer' => [
        'title'     => 'A jurisdiction',
        'module'    => 'jurisdictions',
        'nav'       => 'jurisdiction-browser',
        'roles'     => [],
        'workflows' => ['WF-JUR-01'],
        'forms'     => [],
        'clocks'    => ['CLK-06'],
        'citation'  => 'Every place governs itself. Sitting inside a bigger one changes scope, never rank · Art. V §1',
    ],

    /*
    |----------------------------------------------------------------------
    | Wave 2 (V3 §6) — the jurisdiction LIFECYCLE pages
    |----------------------------------------------------------------------
    | Ids mirror the mockup rels (mockups/v3/jurisdictions/*.html) so lane
    | 15's Learn corpus, keyed by the same ids, joins without a rename.
    */

    'jurisdictions/bootstrap' => [
        'title'     => 'How a place wakes up',
        'module'    => 'jurisdictions',
        'nav'       => 'bootstrap',
        'roles'     => ['R-01', 'R-03', 'R-08'],
        'workflows' => ['WF-JUR-01', 'WF-ELE-02'],
        'forms'     => [],
        'clocks'    => ['CLK-06'],
        'citation'  => 'Enough people → first election → full governance · critical population per jurisdiction tier',
    ],

    'jurisdictions/union-formation' => [
        'title'     => 'Union formation',
        'module'    => 'jurisdictions',
        'nav'       => 'union-formation',
        'roles'     => ['R-09', 'R-04'],
        'workflows' => ['WF-JUR-02', 'WF-JUR-03'],
        'forms'     => [
            ['id' => 'F-LEG-029', 'availableTo' => ['R-09'], 'citation' => 'Art. V §7'],
        ],
        'clocks'    => [],
        'citation'  => 'Needs a supermajority of applicant individuals plus a supermajority of union constituents · Art. V §7',
    ],

    'jurisdictions/disintermediation' => [
        'title'     => 'Removing a middle layer',
        'module'    => 'jurisdictions',
        'nav'       => 'disintermediation',
        'roles'     => ['R-09'],
        'workflows' => ['WF-JUR-04'],
        'forms'     => [
            ['id' => 'F-LEG-030', 'availableTo' => ['R-09'], 'citation' => 'Art. V §8'],
            // Lane place-links: the closing of a dissolved layer. F-LEG-048 is filed by the closing job only.
            // F-JDG-021 has no role at the engine: the handler checks the closing's record of the ended court seat.
            ['id' => 'F-LEG-048', 'availableTo' => [], 'citation' => 'Art. V §8 · one bounded closing step, filed by the closing job'],
            ['id' => 'F-JDG-021', 'availableTo' => [], 'citation' => 'Art. IV §1 · a justice of the closed court moves a waiting case to the court of a former child place'],
        ],
        'clocks'    => [],
        'citation'  => 'All constituents and the encompassing jurisdiction agree, then the acts are incorporated into the constituents · Art. V §8',
    ],

    'jurisdictions/restoration' => [
        'title'     => 'Rebuilding a lost government',
        'module'    => 'jurisdictions',
        'nav'       => 'restoration',
        'roles'     => ['R-03', 'R-09'],
        'workflows' => ['WF-JUR-07'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Restoration cascade: constituents, then the encompassing jurisdiction, then individuals · Art. VI §2–3',
    ],

    'jurisdictions/federation' => [
        'title'     => 'Between governments',
        'module'    => 'jurisdictions',
        'nav'       => 'federation',
        'roles'     => ['R-09', 'R-04'],
        'workflows' => ['WF-JUR-05'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Boundary changes pass by a two-thirds supermajority of the affected population · Art. V §2',
    ],

    /*
    |----------------------------------------------------------------------
    | mockups-v3-wiring Phase 4 — the operator/* console suite
    |----------------------------------------------------------------------
    | The operator plane (infrastructure & mesh), deliberately separate from
    | constitutional_settings and the citizen R-xx roles — so no `roles` /
    | `forms` entries here. Console language is the settled slate: "authority"
    | attaches to a JURISDICTION (the home copy of a place), never to a node
    | as rank; "become a peer" is one process; role elevation is the separate,
    | trust-gated ladder (PHASE_4_DESIGN_peerage.md §§1, 3.4).
    */

    'operator/home' => [
        'title'     => 'Operator home',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => ['CLK-20'],
        'citation'  => 'One process to peerage: a node that can get a cert and take clients is a full, equal peer · authority attaches to a place, never a node',
    ],

    'operator/console' => [
        'title'     => 'Mesh console',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => ['CLK-20'],
        'citation'  => 'The consent meters govern capability grants and upgrades, never a caste of node · Art. II §2; Art. VII',
    ],

    'operator/roles' => [
        'title'     => 'Mesh roles',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A role is the set of channels a box hosts; a governed channel follows the dual-meter consent, never a self-claim · Mesh Roles & Channels of Trust',
    ],

    'operator/mesh' => [
        'title'     => 'Peers & transports',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => ['CLK-20'],
        'citation'  => 'Peers replicate the record in full faith & credit; each place\'s home copy decides its writes · Art. V',
    ],

    'operator/identity' => [
        'title'     => 'Node identity',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'The node signs as itself (Ed25519); operators are recognized by device-key possession, the password never federates',
    ],

    'operator/versioning' => [
        'title'     => 'Versioning',
        'module'    => 'operator',
        'nav'       => 'operator-operations',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A constitutional bump clears every applicable meter; a regressive bump can never pass · Art. VII',
    ],

    'operator/dns' => [
        'title'     => 'DNS & certificates',
        'module'    => 'operator',
        'nav'       => 'operator-dns',
        'roles'     => [],
        'workflows' => ['WF-JUR-06'],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'A separate box, a sealed token: the write token never leaves the broker · authority ≠ leadership',
    ],

    'operator/moderation' => [
        'title'     => 'Moderation & the legal floor',
        'module'    => 'operator',
        'nav'       => 'operator-moderation',
        'roles'     => [],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-SOC-004', 'availableTo' => [], 'citation' => 'Key-possession · closed list · append-only sealed trail'],
        ],
        'clocks'    => [],
        'citation'  => 'The operator plane: capability, not role · off the constitutional plane',
    ],

    /*
    |----------------------------------------------------------------------
    | Economy (Phases L+M — lane 13). Ids per K2_CONTENT_WAVE2.md's
    | surface-id contract; lane 15's education corpus joins on these keys.
    |----------------------------------------------------------------------
    */

    'economy/home' => [
        'title'     => 'The economy',
        'module'    => 'economy',
        'nav'       => 'market',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Value is conserved on an append-only public ledger · Art. V §5',
    ],

    'economy/wallet' => [
        'title'     => 'My wallet',
        'module'    => 'economy',
        'nav'       => 'wallet',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-023', 'availableTo' => ['R-01'], 'citation' => 'Art. I (economic freedom)'],
            ['id' => 'F-IND-024', 'availableTo' => ['R-01'], 'citation' => 'Art. I (economic freedom)'],
        ],
        'clocks'    => [],
        'citation'  => 'Your account, your acts: counterparties are accounts, never people · Art. I',
    ],

    'economy/marketplace' => [
        'title'     => 'The open market',
        'module'    => 'economy',
        'nav'       => 'marketplace',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-022', 'availableTo' => ['R-01'], 'citation' => 'Art. III §5 (the Open Market)'],
            ['id' => 'F-IND-019', 'availableTo' => ['R-01'], 'citation' => 'Art. I (freedom to contract)'],
        ],
        'clocks'    => [],
        'citation'  => 'The Open Market: CGCs trade on identical terms to private enterprise · Art. III §5',
    ],

    'economy/listing-detail' => [
        'title'     => 'Listing',
        'module'    => 'economy',
        'nav'       => 'marketplace',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-022', 'availableTo' => ['R-01'], 'citation' => 'Art. III §5 (the Open Market)'],
        ],
        'clocks'    => [],
        'citation'  => 'Money and thing move together, or not at all · Art. III §5',
    ],

    'economy/request-detail' => [
        'title'     => 'Work posting',
        'module'    => 'economy',
        'nav'       => 'marketplace',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-019', 'availableTo' => ['R-01'], 'citation' => 'Art. I (freedom to contract)'],
            ['id' => 'F-IND-014', 'availableTo' => ['R-01'], 'citation' => 'Art. III §6 (filed on acceptance: the hire chain)'],
        ],
        'clocks'    => ['CLK-13', 'CLK-14'],
        'citation'  => 'A hire is two consents; headcount earns the board seat · Art. III §6 · CLK-13/CLK-14',
    ],

    'economy/stipend' => [
        'title'     => 'Civic stipend',
        'module'    => 'economy',
        'nav'       => 'stipend',
        'roles'     => ['R-01'],
        'workflows' => [],
        // F-TRE-004 (the run itself) is system-filed by the sweep and not in
        // the citizen catalog; the change path is the F-LEG-031 dual door.
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Same floor for everyone, by residency alone; the differential is capped · Art. I; Art. II §9 · [POLICY]',
    ],

    'economy/treasury' => [
        'title'     => 'Public finance',
        'module'    => 'economy',
        'nav'       => 'treasury',
        'roles'     => ['R-01'],
        'workflows' => [],
        // Lane place-links: the public finance forms of fleet 14, filed on /public-finance/{place}. Roles as in FormRegistry.
        'forms'     => [
            ['id' => 'F-TRE-005', 'availableTo' => ['R-09'], 'citation' => 'Art. II §9 · a member files the schedule of a revenue or borrowing act; it takes effect only when its bill is enacted'],
            ['id' => 'F-IND-018', 'availableTo' => ['R-01'], 'citation' => 'Art. II §9 · a tax return; the amount comes from the enacted rate and never conditions a civic right'],
            ['id' => 'F-TRE-006', 'availableTo' => ['R-01'], 'citation' => 'Art. II §9 · a lender commits, the treasury draws and repays, never beyond the enacting act'],
            ['id' => 'F-TRE-007', 'availableTo' => ['R-01'], 'citation' => 'Art. II §9 · a person applies to an open grant programme'],
            ['id' => 'F-TRE-008', 'availableTo' => ['R-14', 'R-15', 'R-16'], 'citation' => 'Art. III · the executive opens a grant programme inside a budget line and decides each application'],
        ],
        'clocks'    => [],
        'citation'  => 'Public money in public view: every movement on the record · Art. V §4',
    ],

    'economy/joint-ledgers' => [
        'title'     => 'Joint ledgers',
        'module'    => 'economy',
        'nav'       => 'joint-ledgers',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-023', 'availableTo' => ['R-01'], 'citation' => 'Art. V §2; Art. I (joint movement: consent before money)'],
        ],
        'clocks'    => [],
        'citation'  => 'Shared money moves only by agreement: one signer never moves it alone · Art. V §2; Art. I',
    ],

    'economy/agreements' => [
        'title'     => 'Agreements',
        'module'    => 'economy',
        'nav'       => 'agreements',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-014', 'availableTo' => ['R-01'], 'citation' => 'Art. III §6 (a hire records a labor agreement)'],
            ['id' => 'F-IND-022', 'availableTo' => ['R-01'], 'citation' => 'Art. III §5 (a settlement records a commercial one)'],
        ],
        'clocks'    => [],
        'citation'  => 'Freedom to contract, on a floor no clause can lower: both parties sign · Art. I',
    ],

    'economy/agreement-detail' => [
        'title'     => 'Agreement',
        'module'    => 'economy',
        'nav'       => 'agreements',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Parties only; both signatures on the record; the floor stands · Art. I',
    ],

    'economy/units' => [
        'title'     => 'Units & money',
        'module'    => 'economy',
        'nav'       => 'units',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [],
        'clocks'    => [],
        'citation'  => 'Every monetary lever moves by act, dual-door · Art. II §9 · [POLICY]',
    ],

    'economy/org-settings' => [
        'title'     => 'Organization economics',
        'module'    => 'economy',
        'nav'       => null,
        'roles'     => ['R-23'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-ORG-001', 'availableTo' => ['R-23'], 'citation' => 'The org sets its own dues policy, not a constitutional value'],
            ['id' => 'F-IND-023', 'availableTo' => ['R-01'], 'citation' => 'A due is paid as an ordinary transfer, kind=dues'],
        ],
        'clocks'    => [],
        'citation'  => 'Dues are voluntary; a lapse ends membership, never a right · Art. I · Art. II §8',
    ],

    'economy/exchange' => [
        'title'     => 'The exchange',
        'module'    => 'economy',
        'nav'       => 'exchange',
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-022', 'availableTo' => ['R-01'], 'citation' => 'A trade settles at a fixed price on the shipped rail · Art. III §5'],
        ],
        'clocks'    => [],
        'citation'  => 'Instruments and holdings, on the open market\'s terms. No privileged floor · Art. III §5',
    ],

    'economy/work' => [
        'title' => 'My work & hiring', 'module' => 'economy', 'nav' => 'market',
        'roles' => [], 'workflows' => [], 'forms' => [], 'clocks' => [], 'citation' => null,
    ],

    'economy/help' => [
        'title' => 'Give & find help', 'module' => 'economy', 'nav' => 'market',
        'roles' => [], 'workflows' => [], 'forms' => [], 'clocks' => [], 'citation' => null,
    ],

    'economy/help-detail' => [
        'title' => 'Help request', 'module' => 'economy', 'nav' => 'market',
        'roles' => [], 'workflows' => [], 'forms' => [], 'clocks' => [], 'citation' => null,
    ],

    'rooms/directory' => [
        'title' => 'Live rooms', 'module' => 'rooms', 'nav' => 'live-rooms',
        'roles' => [], 'workflows' => [], 'clocks' => [], 'citation' => null,
        // Lane place-links: an institution arranges its own standing rooms (filed on its standing rooms page). Roles as in FormRegistry.
        'forms' => [
            ['id' => 'F-SPK-010', 'availableTo' => ['R-10', 'R-29', 'R-19', 'R-20'], 'citation' => 'Art. II §2 · the Speaker or office staff of a chamber, or a judge of a court, arranges its standing rooms'],
        ],
    ],

    'learn/video-library' => [
        'title' => 'Video library', 'module' => 'learn', 'nav' => 'learn',
        'roles' => [], 'workflows' => [], 'forms' => [], 'clocks' => [], 'citation' => null,
    ],

    // W-0449 — the video manager: upload films, assign them to surfaces for the
    // Learning Drawer. Reading is open (read-everywhere). Publication is an
    // OPERATOR tool, temporary during development (operator ruling 2026-09-16):
    // the store and assign gate is is_operator ONLY, enforced in the controller.
    // So the surface carries no role gate (roles => []), the operator-only idiom
    // (operator/home, system/translations).
    'learn/video-manager' => [
        'title' => 'Manage videos', 'module' => 'learn', 'nav' => 'learn',
        'roles' => [], 'workflows' => [], 'forms' => [], 'clocks' => [], 'citation' => null,
    ],

    'economy/resident-agreements' => [
        'title'     => 'Resident agreements',
        'module'    => 'economy',
        'nav'       => null,
        'roles'     => ['R-01'],
        'workflows' => [],
        'forms'     => [
            ['id' => 'F-IND-020', 'availableTo' => ['R-01'], 'citation' => 'Freedom to contract; a clause redline that waives a right is refused · Art. I'],
        ],
        'clocks'    => [],
        'citation'  => 'Every party signs, or it never takes effect; no clause waives a right · Art. I',
    ],

];
