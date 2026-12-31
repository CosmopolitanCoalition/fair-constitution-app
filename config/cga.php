<?php

/*
|--------------------------------------------------------------------------
| CGA application configuration (WI-4+)
|--------------------------------------------------------------------------
|
| Home for Cosmopolitan Governance App toggles that are OPERATIONAL, not
| constitutional — constitutional values live in constitutional_settings
| (amendable) or the hardened rule registry (never configurable).
|
| Later keys land here with their work items: clock cadence (WI-6),
| activation defaults (WI-7).
|
*/

return [

    /*
    | Full-scale autoscale (2026-07-18): deepest adm level to size and
    | district-map when "Accept Map Data" starts the run. Default = 6 (TRUE
    | ALL SCALE — every jurisdiction, adm6 villages included, per operator
    | ruling). Lower it only for staged tests via districting:autoscale
    | --adm-max=N; the acceptance path always runs full depth.
    */
    'autoscale_adm_max' => env('CGA_AUTOSCALE_ADM_MAX', 6),

    // Batch size for the recursive "+ children" walk (2026-08-08). There is
    // NO SIZE CAP on the subtree itself (operator ruling: "Remove this
    // restriction") — the job keyset-walks a materialised roster, so memory
    // is flat whether the tree holds 34 nodes or the whole planet.
    // Derived (audit row, 2026-08-30): rows per committed chunk scale with
    // host memory — clamp(64 × host GB, 200, 4000); ~490 on the 8 GB
    // reference, a Pi gets 200, big iron 4000. Env still overrides.
    'activate_subtree_batch' => env('CGA_ACTIVATE_SUBTREE_BATCH')
        ?: max(200, min(4000, (int) (\App\Support\HostCapacity::hostMemoryGb() * 64))),

    // CENSUS-FLAVORED sim civics (operator ruling 2026-08-08, rubric
    // sim-org-bill-rates = B): real per-capita rates — US anchors: ~1
    // nonprofit per 180 people (1.8M/331M), ~1 business per 10 (33M/331M),
    // ~20 bills per member per session (Congress-order) — with a SAMPLE
    // dial so planet-scale realism stays boxable: every Nth entity gets a
    // real row, the TRUE census counts ride the sim item's metrics as the
    // aggregate truth. Parties sit in the observed 2–8 effective-parties
    // band, log-scaled by chamber size.
    'sim_civics' => [
        'nonprofit_per'    => env('CGA_SIM_NONPROFIT_PER', 180),
        'business_per'     => env('CGA_SIM_BUSINESS_PER', 10),
        'org_sample'       => env('CGA_SIM_ORG_SAMPLE', 1000),
        'bills_per_member' => env('CGA_SIM_BILLS_PER_MEMBER', 20),
        'bill_sample'      => env('CGA_SIM_BILL_SAMPLE', 1000),
        'parties_min'      => env('CGA_SIM_PARTIES_MIN', 2),
        'parties_max'      => env('CGA_SIM_PARTIES_MAX', 8),
    ],

    /*
    | Pull engine (2026-07-19). autoscale_precompute: 'upfront' (default)
    | gates sweep-scope claims behind the run-level sibling-adjacency
    | precompute pass (each parent's borders computed once instead of once
    | per sweep); 'lazy' opens the gate immediately and lets sweeps
    | write-back adjacency as they go — the escape hatch if the precompute
    | pass ever misbehaves. autoscale_singles_workers caps how many pull
    | workers may run set-based singles batches concurrently (the
    | statements are PG-heavy; the rest of the pool overlaps on precompute
    | and sweeps).
    */
    'autoscale_precompute' => env('CGA_AUTOSCALE_PRECOMPUTE', 'upfront'),
    // Derived (audit row, 2026-08-30): a third of the lane pool — 5 on the
    // 13-lane reference box, exactly the proven dial. Env still overrides.
    'autoscale_singles_workers' => env('CGA_AUTOSCALE_SINGLES_WORKERS')
        ?: max(2, (int) ceil(\App\Support\HostCapacity::autoscaleWorkers() / 3)),

    /*
    | Heavy-lane cap override (2026-07-22). 0 = the formula
    | (max(1, ceil(0.2 × workers)) — the operator's 20% ruling). Set 1 when
    | the frontier holds extreme-multipart monsters (Falkland Islands, Cabo
    | de Hornos archipelagos) whose grid work OOMs under 2-concurrent-heavy
    | memory pressure: one monster at a time gets the headroom to FINISH
    | instead of cycling through kill → 30-min stale reclaim → redo forever.
    */
    'autoscale_heavy_cap' => env('CGA_AUTOSCALE_HEAVY_CAP', 0),

    /*
    | THE MEET-IN-THE-MIDDLE LANES (operator order 2026-08-31). true =
    | the pool splits two-ended: the larger half claims top-down (the
    | stepper walk, biggest maps first — odd lane counts favor this
    | side), the other half claims bottom-up (reverse_position: deepest
    | layer first, lowest population first) and flies through the
    | trivial mass while the top side grinds the giants; the directions
    | meet in the middle. false = the whole pool claims top-down as on
    | benchmark day. Enable only between runs.
    */
    'autoscale_two_ended' => env('CGA_AUTOSCALE_TWO_ENDED', false),

    /*
    | Top-down lane share (operator ruling 2026-07-22). 0 = the formula
    | (max(1, ceil(0.2 × workers))): that share of the pool works the queue
    | from the TOP — most complex, highest population first — churning the
    | fast composite/mixed maps early and surfacing unreached bug classes.
    */
    'autoscale_topdown_cap' => env('CGA_AUTOSCALE_TOPDOWN_CAP', 0),

    /*
    | Lane deadlines are WARNINGS (operator order 2026-09-02). The Step-3
    | strip colors a lane at these two marks (seconds into its claim).
    | Nothing kills on a timer: kills are manual (the lane's kill button)
    | or opt-in automatic (autoscale_runs.auto_kill_minutes). The second
    | mark also derives the lane session's statement_timeout
    | (AutoscaleWorkerJob). Env override CGA_LANE_WARN_SECONDS as 'a,b'.
    */
    'lane_warn_seconds' => (static function (): array {
        $marks = array_values(array_filter(array_map(
            static fn ($v) => (int) trim((string) $v),
            explode(',', (string) (env('CGA_LANE_WARN_SECONDS') ?: '300,900'))
        ), static fn (int $v) => $v > 0));

        return count($marks) === 2 && $marks[0] < $marks[1] ? $marks : [300, 900];
    })(),

    /*
    | Districting engine — OPERATIONAL dials only (2026-08-09, the São Paulo
    | runtime). No constitutional value lives here: the seating law, the 5-9
    | band and the scoreRank ladder are all untouched by every key below.
    |
    | heartbeat_seconds — how often the Step-8 search may write a liveness
    | beat. The search used to publish nothing at all between 'classified' and
    | 'binning_done', so the pump could not distinguish a working scope from a
    | dead one and reclaimed live workers into an execute-redo loop.
    |
    | line_first modes — the border-first generator (bisectionCandidates, the
    | operator's own method: sweep a line, cut the MEMBER LIST at the whole-seat
    | population boundary, never cut geometry) already exists as one candidate
    | among ~36. These decide whether it also runs FIRST:
    |   'off'    — today's behaviour exactly (byte-identical).
    |   'shadow' — compute it, LOG its scoreRank beside the search winner's,
    |              adopt the SEARCH winner.
    |   'auto'   — engage when the structural cost projection clears
    |              line_first_ops; a doctrine-clean line map then skips the
    |              growth search entirely. THE DEFAULT since the operator's
    |              flip (2026-08-30): earned on Earth benchmarks 5→6 —
    |              São Paulo 6m54s → 8s, planet 7m43s → 5m57s, every mark
    |              identical to the digit (281 districts, 19 noncontig,
    |              CHR .6283, dev .147). A non-clean line map still falls
    |              through to the full search (Russia does, by design).
    |   'always' — engage on every multi-district component (tests).
    |
    | line_first_ops is n × (n + directed component edges) × |k candidates| —
    | a function of the GRAPH, never of elapsed time. A wall-clock gate would
    | make a Raspberry Pi and a server draw DIFFERENT maps from identical data.
    | The ETL law's "derive from host" governs SIZING; the drawing itself must
    | stay host-invariant.
    */
    'provision' => [
        // THE STEP 4 LANE TIMER (operator order 2026-09-06): time each part of
        // a claim and the gap between claims, surfaced on the Step 4 page.
        'timings' => env('CGA_PROVISION_TIMINGS', true),
    ],

    'districting' => [
        'heartbeat_seconds' => env('CGA_DISTRICTING_HEARTBEAT_SECONDS', 5),
        'step_timings'      => env('CGA_DISTRICTING_STEP_TIMINGS', true),
        'line_first'        => env('CGA_DISTRICTING_LINE_FIRST', 'auto'),
        'line_first_ops'    => env('CGA_DISTRICTING_LINE_FIRST_OPS', 2000000),
        'line_first_polish' => env('CGA_DISTRICTING_LINE_FIRST_POLISH', 3),
    ],

    /*
    | Dev impersonation + dev tooling (WI-4). The /dev/* routes (user
    | impersonation, ping simulator) are registered only in the local
    | environment AND gated at runtime by this flag — flipping it to false
    | 404s them instantly without a route-cache rebuild. They never exist
    | outside APP_ENV=local regardless of this value.
    */
    'impersonation' => env('CGA_IMPERSONATION', true),

    /*
    | Who may make an account on this node: open (anyone), invite (a valid
    | invite link first) or closed (the operator creates accounts). The
    | default stays open until the operator rules on the new-node default
    | (rubric question node-registration-default).
    */
    'registration' => env('CGA_REGISTRATION', 'open'),

    // Work rows W-1069 and W-1085 (rubric residency-who-verifies, answered 2026-12-20): who may
    // verify a resident. A verification only removes the wait of residency_confirmation_days; it is
    // never a condition of a right.
    //   declared    a home is confirmed when a person declares it; nobody verifies (default, until
    //               outside identity services of a jurisdiction are connected)
    //   owner       the owner of the box verifies its people, and verified residents vouch
    //   owner_only  only the owner of the box verifies
    //   office      only an office of the community verifies (no office verifies yet: everybody waits)
    //   wait        nobody verifies: everybody waits the set days
    // App\Services\Residency\ResidentVerification is the one reader.
    'residency_verification' => env('CGA_RESIDENCY_VERIFICATION', 'declared'),

    /*
    | Entry points of other federations this box vouches for on its front door
    | (FederationDiscoveryService::knownFederations). A comma-separated list of
    | addresses. Empty by default: the box vouches for no other boxes.
    */
    'federation_known_entry_points' => array_values(array_filter(array_map('trim', explode(',', (string) env('CGA_FEDERATION_KNOWN_ENTRY_POINTS', ''))))),

    /*
    | Playtest controls (DEV_TIME_AND_ROLE_CONTROLS.md §4). A SEPARATE key
    | from impersonation and OFF by default, because these are strictly more
    | dangerous: impersonation reads the world from another seat, these write
    | constitutional acts and move deadlines. Also refused outright on any
    | federated or peered node — see DevTimeControlsEnabled.
    */
    'dev_time' => env('CGA_DEV_TIME', false),

    /*
    | Position-tag vocabulary (FE-B3). The fixed chip-toggle set offered by
    | F-IND-011/F-CAN-001 (PHASE_B_DESIGN_frontend.md §B.2 — "fixed
    | vocabulary (config)"). Operational chrome, not constitutional: the
    | engine's only rails on tags are length counts (CampaignProfileSetup),
    | never content. Vocabulary ported from the mockup fixture set.
    */
    'position_tag_vocabulary' => [
        'budget', 'climate', 'education', 'health', 'housing', 'mutual-aid',
        'parks', 'small-business', 'transit', 'water', 'zoning',
    ],

    /*
    | Federation schema version (Phase F). Exchanged at handshake and stamped
    | on every synced payload; peers refuse Full-Faith-&-Credit sync across a
    | schema-version mismatch (canonical-JSON shapes must agree byte-for-byte
    | for cross-instance hash verification to hold). Bump when an
    | audit/public-record payload shape changes in a non-back-compatible way.
    */
    'schema_version' => env('CGA_SCHEMA_VERSION', '1'),

    /*
    | App release tag (Phase G, G-VER). Human-readable deploy/provenance string
    | (e.g. a `git describe` output) — which CODE a jurisdiction's elections ran
    | under, exchanged at handshake. PROVENANCE ONLY; it never gates counting (the
    | derived constitutional_version does). Null when unset.
    */
    'app_release' => env('CGA_APP_RELEASE'),

    /*
    | Freeze the game world's clocks (operator order 2026-11-01). When true the
    | every-minute EvaluateClocksJob is not scheduled: no deadline timer fires
    | and no threshold clock (CLK-05, CLK-06, CLK-17) is evaluated. Set on a box
    | that cannot afford the sweep's reads (a demo on slow disk). Clearing it
    | resumes the sweep; timers that fell due fire then.
    */
    'clocks_frozen' => (bool) env('CGA_CLOCKS_FROZEN', false),

    /*
    | Run-engine pumps (operator order 2026-11-01). The every-minute pumps that
    | advance the autoscale, provision, sim and geodata runs. Each one no-ops in a
    | query when no run is live, but on a box with one slow disk that query still
    | costs a read per minute per pump. Set CGA_ENGINE_PUMPS=false on a box that only
    | serves pages. Start a run by setting it back to true. Default true.
    */
    'engine_pumps' => (bool) env('CGA_ENGINE_PUMPS', true),

    /*
    | Federation self-URL (Phase F). The externally-reachable base URL this
    | instance advertises to peers at handshake so they can call back (sync
    | pushes, heartbeats, authority flips). In the two-instance demo:
    |   worktree (fcw)  → http://host.docker.internal:8081
    |   main (fc)       → http://host.docker.internal:8080
    | Null when federation is not deployed.
    */
    'federation_self_url' => env('FEDERATION_SELF_URL'),

    /*
    | Setup flow wave V1: the address of this box on the home network, for example
    | http://192.168.1.20:8080. The installer writes CGA_LAN_URL. Links the box hands out use it
    | when no reach address exists, so a phone in the home can open them. Null when not set.
    */
    'lan_url' => env('CGA_LAN_URL'),

    // Demo-session capture on a scale_demo box (operator rulings 2026-09-10,
    // DemoMode C + A): a signed-in user's filings are real writes, voided at
    // session end. Off = a scale_demo box behaves like production for filings.
    'demo_session_capture' => filter_var(env('CGA_DEMO_SESSION_CAPTURE', true), FILTER_VALIDATE_BOOL),

    // Work row W-0936: the most megabytes of one photo or file an advocate attaches to evidence or a
    // brief. Empty = 25. Never more than PHP takes in one upload (upload_max_filesize, post_max_size).
    'filing_attachment_max_mb' => env('CGA_FILING_ATTACHMENT_MAX_MB'),

    /*
    | Peer-signature replay window in seconds (Phase F). A signed peer request
    | whose X-Federation-Timestamp is older/newer than this is rejected before
    | the signature is even checked.
    */
    'federation_replay_window' => env('CGA_FEDERATION_REPLAY_WINDOW', 300),

    /*
    | W-0658 (lane sec-hostile-node) - limits on messages from other nodes.
    | peer_requests_per_minute: signed requests one linked node may send in a minute. Past it the
    |   node is told to wait; the count ends by itself after the minute. 0 turns the count off.
    | max_body_bytes: the largest body of one signed request (32 MB; a sealed copy part is below 25 MB).
    | refusal_merge_seconds / refusal_keep_days: the same refusal within this span adds to one row
    |   of the record; rows older than the kept days are removed.
    | sign_v2 / require_v2: send, then demand, the second signed form (a nonce taken once and the
    |   node the request is for). Turn sign_v2 on when every linked node runs this code, then require_v2.
    */
    'federation_peer_requests_per_minute' => (int) env('CGA_FEDERATION_PEER_REQUESTS_PER_MINUTE', 600),
    'federation_max_body_bytes' => (int) env('CGA_FEDERATION_MAX_BODY_BYTES', 33554432),
    'federation_refusal_merge_seconds' => (int) env('CGA_FEDERATION_REFUSAL_MERGE_SECONDS', 60),
    'federation_refusal_keep_days' => (int) env('CGA_FEDERATION_REFUSAL_KEEP_DAYS', 30),
    'federation_sign_v2' => filter_var(env('CGA_FEDERATION_SIGN_V2', false), FILTER_VALIDATE_BOOL),
    'federation_require_v2' => filter_var(env('CGA_FEDERATION_REQUIRE_V2', false), FILTER_VALIDATE_BOOL),

    /*
    | CLK-20 federation heartbeat interval in minutes (Phase F). Each fire pings
    | trusted peers, opportunistically pushes our FF&C tail, and re-arms for the
    | next interval. Operational cadence, not constitutional.
    */
    'federation_heartbeat_minutes' => env('CGA_FEDERATION_HEARTBEAT_MINUTES', 5),

    /*
    | Cold-sync paging (Phase G). A fresh mirror pulls a peer's full corpus in
    | bounded, signed pages. `page_size` is the puller's per-request ask;
    | `page_max` is the producer's hard cap (the GET /audit-tail body never
    | exceeds this many entries — the body-size-failure fix).
    */
    'federation_sync_page_size' => env('CGA_FEDERATION_SYNC_PAGE_SIZE', 500),
    'federation_sync_page_max' => env('CGA_FEDERATION_SYNC_PAGE_MAX', 1000),
    // How many cold-sync pages CLK-20 drains per peer per heartbeat tick.
    'federation_cold_pages_per_tick' => env('CGA_FEDERATION_COLD_PAGES_PER_TICK', 5),

    /*
    | Geodata SEED bytes transport (roles-campaign Phase 0b). A joining mirror range-pulls
    | the host's geodata-foundation tarball in bounded, resumable byte pages, BEFORE the
    | audit drain. `page_bytes` is the puller's per-request ask; `page_max_bytes` is the
    | producer's hard cap (a peer can never demand an unbounded slab). 8 MB default keeps a
    | page well inside the federation HTTP timeout even on a slow link.
    */
    'federation_seed_page_bytes' => env('CGA_FEDERATION_SEED_PAGE_BYTES', 8 * 1024 * 1024),
    'federation_seed_page_max_bytes' => env('CGA_FEDERATION_SEED_PAGE_MAX_BYTES', 16 * 1024 * 1024),

    /*
    | Seed transport (seed paginated redesign). How a joining mirror loads the geodata
    | FOUNDATION before the audit drain:
    |   'tarball'   (default, legacy) — pull one pg_dump tarball + pg_restore it (opaque,
    |               non-resumable mid-table). The byte-page transport above.
    |   'paginated' — drain each foundation table in bounded, signed KEYSET pages, UPSERTing
    |               per page with a resumable per-table cursor (FoundationServeService donor +
    |               FoundationDrainService joiner). Visible per-table progress, crash-resumable,
    |               and non-destructive (UPSERT — never clears the identity-safe / append-only
    |               tables). `foundation_page_max_bytes` caps a single page body (geoms vary
    |               from bytes to multi-MB), independent of the per-table row cap.
    | The SAME signed rows travel either way; only the framing differs. DEFAULT is 'paginated' (the
    | visible/resumable/non-destructive path); the tarball path stays one release as the fallback —
    | set CGA_FEDERATION_SEED_TRANSPORT=tarball (or flip it in the operator Operations console) to
    | revert without a code change.
    */
    'federation_seed_transport' => env('CGA_FEDERATION_SEED_TRANSPORT', 'paginated'),
    'federation_foundation_page_max_bytes' => env('CGA_FEDERATION_FOUNDATION_PAGE_MAX_BYTES', 16 * 1024 * 1024),
    // The joiner's per-page row ASK; the donor caps it to each table's optimal size + byte-trims.
    'federation_foundation_page_rows' => env('CGA_FEDERATION_FOUNDATION_PAGE_ROWS', 1000),
    // On a COLD paginated drain, drop the heavy secondary indexes (the ~447 MB geom GiST + secondary
    // btrees) for the bulk UPSERT and rebuild them per-table on completion — the main speed-up over a
    // live-index load. Operability toggle: set false to keep indexes live (slower, but no DDL).
    'federation_foundation_drop_indexes' => env('CGA_FEDERATION_FOUNDATION_DROP_INDEXES', true),

    /*
    | WAN resilience (Phase G, G8b). LAN tolerates a 20s S2S timeout; a real WAN
    | link (mobile uplink, tunnel jitter, a slow onion hop) needs more — so the
    | per-request timeout is configurable. Cold-sync page fetches (idempotent GETs)
    | additionally RETRY transient failures (connection resets, 5xx) with exponential
    | backoff before propagating, so a brief blip never aborts a multi-hour backfill.
    | A 4xx is a definitive answer and is never retried. Operators on high-latency
    | links should also lower federation_cold_pages_per_tick (a WAN page round-trip is
    | seconds, not milliseconds) and may raise federation_replay_window if a node's
    | clock is badly skewed.
    */
    'federation_http_timeout_seconds' => env('CGA_FEDERATION_HTTP_TIMEOUT_SECONDS', 60),
    'federation_cold_retry_attempts' => env('CGA_FEDERATION_COLD_RETRY_ATTEMPTS', 3),
    'federation_cold_retry_backoff_ms' => env('CGA_FEDERATION_COLD_RETRY_BACKOFF_MS', 500),

    /*
    | Transport (Phase G, G8). The SAME SIGNED bytes travel over any channel —
    | https, a Headscale tailnet, a Tor .onion, or sneakernet. A `.onion` endpoint
    | routes through `federation_socks_proxy` (a local Tor daemon, e.g.
    | socks5h://127.0.0.1:9050); everything else is reached directly unless a global
    | `federation_proxy` is set. Both null by default — existing behaviour unchanged.
    */
    'federation_socks_proxy' => env('CGA_FEDERATION_SOCKS_PROXY'),
    'federation_proxy' => env('CGA_FEDERATION_PROXY'),

    /*
    | Multiplex survival mesh (Phase G, G8b). A peer is ONE identity reachable over
    | a SET of transports; MultiplexClient tries them best-first until one survives.
    | A transport that throws a connection/timeout error N consecutive times
    | (failure_threshold) trips its circuit OPEN — subsequent calls skip it (fail
    | fast, no wasted timeout) until cooldown_seconds elapse, when the ladder treats it
    | as half-open (a single probe, sorted below healthy channels) and a delivery
    | re-closes it. An HTTP RESPONSE of any status (even a 4xx refusal) means
    | the channel delivered bytes and is healthy — only a transport-level failure
    | counts against the circuit. All operational state, never constitutional.
    | secure_transport_first makes the hardened overlays (onion/yggdrasil) sort ABOVE
    | clearnet — the DEFAULT secure/private path for redundancy + integrity, so a blocked
    | or surveilled https endpoint is never even the first hop.
    */
    'federation_transport_failure_threshold' => env('CGA_FEDERATION_TRANSPORT_FAILURE_THRESHOLD', 3),
    'federation_transport_circuit_cooldown_seconds' => env('CGA_FEDERATION_TRANSPORT_CIRCUIT_COOLDOWN_SECONDS', 60),
    'federation_secure_transport_first' => env('CGA_FEDERATION_SECURE_TRANSPORT_FIRST', false),
    // CLK-20 maintenance probe (a cheap GET /identity over a cooled circuit) uses a
    // SHORT timeout — it must never spend the 60s tail-delivery budget, so even many
    // dead rungs across peers cannot stall the heartbeat for minutes.
    'federation_probe_timeout_seconds' => env('CGA_FEDERATION_PROBE_TIMEOUT_SECONDS', 5),

    /*
    | Zero-foreknowledge auto-discovery (roles campaign). A fresh node (no peers, no
    | host address) finds an existing federation two ways, both of which only LOCATE
    | nodes serving the public GET /.well-known/cga-federation descriptor — the signed
    | adopt handshake + authority checks that actually admit a mirror are unchanged, and
    | NO secret is ever published.
    |
    |  • FRONT DOOR (suspenders) — `bootstrap_urls`: the public canonical entry point(s),
    |    defaulting to https://worldofstatecraft.org (the broker naming-root). A node with
    |    zero LAN and zero config still discovers the canonical federation. A bootstrap host
    |    may also vouch for other entry points via the descriptor's `known_federations`.
    |  • LAN SWEEP (belt) — an OPT-IN, operator-triggered probe of the operator's OWN private
    |    subnet (RFC1918, capped at a /24) for the same descriptor. This is how Box B finds
    |    Box A on a LAN "from jump". Bounded to private ranges + the well-known path only.
    |
    | These are PUBLIC addresses, not secrets. The Cloudflare token, join keys, and any
    | Box-specific instructions are never part of discovery.
    */
    'federation_bootstrap_urls' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CGA_FEDERATION_BOOTSTRAP_URLS', 'https://worldofstatecraft.org'))
    ))),
    'federation_lan_discovery' => env('CGA_FEDERATION_LAN_DISCOVERY', true),
    'federation_lan_discovery_ports' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CGA_FEDERATION_LAN_DISCOVERY_PORTS', '8080,8081'))
    ))),

    /*
    | Lane start-point (S3): the start point of the first start (App\Services\FirstStart).
    |   find_seconds      the longest one home-network search runs (2 to 30)
    |   max_subnets       the most /24 ranges one search reads (1 to 4)
    |   backup_roots      the folders searched for a backup on an attached drive, besides the
    |                     backup folder of this box. Each is read at most three folders deep.
    |   upload_max_mb     the largest backup archive a person may pick as a file
    */
    'first_start' => [
        'find_seconds' => (int) env('CGA_FIRST_START_FIND_SECONDS', 10),
        'max_subnets' => (int) env('CGA_FIRST_START_MAX_SUBNETS', 2),
        'backup_roots' => array_values(array_filter(array_map('trim', explode(',', (string) env('CGA_FIRST_START_BACKUP_ROOTS', '/media,/mnt,/backup-drive/box'))))),
        'upload_max_mb' => (int) env('CGA_FIRST_START_UPLOAD_MAX_MB', 1024),
    ],

    /*
    | Geodata origin (Phase G, G3c — decision N3). The upstream that serves the
    | signed geospatial-dataset MANIFEST channel (WorldPop rasters + geoBoundaries
    | — large + license-bound, so deliberately OFF the audit-tail sync a mirror
    | pulls). 'self' = this instance publishes its own manifests from the ETL
    | archive; a URL = pull manifests from that upstream; null (default) = no
    | geodata channel (a fresh mirror ingests no geodata, choosing its posture at
    | adoption). The manifest records dataset/version/sha256/license/size + an
    | ORIGIN signature; the raster BYTES transport lands with Phase H (the first
    | runtime raster consumer).
    */
    'geodata_origin' => env('CGA_GEODATA_ORIGIN'),

    /*
    | Broker channel (Mesh Roles & Channels of Trust ★9-11). When a box adopts the
    | broker.dns / broker.tls role, it runs the SAME cert-broker issuance core Box C
    | (LAMP) runs — sourcing authority_keys from the gossiped broker_authorizations.
    | The Cloudflare token lives ONLY here (per-domain or the shared services.cloudflare
    | token); it never federates, never appears in a grant or response. 'domains' is the
    | multi-domain map: each naming root carries its own zone (token defaults to the
    | shared one). acme.provider: 'stub' = offline self-signed (wiring); 'lego' = real
    | Let's Encrypt via DNS-01 (the rig leg). store_dsn defaults to this box's PostgreSQL.
    */
    'broker' => [
        'domains' => [
            // 'worldofstatecraft.org' => ['cloudflare_zone_id' => env('CGA_BROKER_ZONE_ID'), 'a_record_proxied' => false],
        ],
        'request_ttl' => env('CGA_BROKER_REQUEST_TTL', 120),
        'store_dsn' => env('CGA_BROKER_STORE_DSN', ''),
        'tls_path' => env('CGA_BROKER_TLS_PATH', storage_path('app/mesh-tls')),
        // Broker-LOCAL state files, atomically written 0600, that the FF&C sync NEVER touches and that NEVER
        // federate: the encrypted per-domain Cloudflare token (credentials_path), and the trusted-broker
        // failover trust lists — accept_from / share_with (failover_path). Both are config-overridable so a
        // test isolates them from the operator's real files.
        'credentials_path' => env('CGA_BROKER_CREDENTIALS_PATH', storage_path('app/broker/credentials.json')),
        'failover_path' => env('CGA_BROKER_FAILOVER_PATH', storage_path('app/broker/failover.json')),
        // W-0824: the grants this box gave as an authority, kept so they are sent again before they end. Names and dates only.
        'issued_grants_path' => env('CGA_BROKER_ISSUED_GRANTS_PATH', storage_path('app/broker/issued-grants.json')),
        'acme' => [
            'provider' => env('CGA_BROKER_ACME_PROVIDER', 'stub'),
            'email' => env('CGA_BROKER_ACME_EMAIL', ''),
            'lego_bin' => env('CGA_BROKER_LEGO_BIN', 'lego'),
            'staging' => env('CGA_BROKER_ACME_STAGING', true),
            // DNS-01 zone-detection + propagation resolver. Inside Docker the embedded resolver
            // (127.0.0.11) SERVFAILs lego's SOA lookups; an explicit reachable resolver fixes it
            // (Docker Desktop: the host gateway, e.g. 192.168.65.7:53; elsewhere a public 1.1.1.1:53).
            'dns_resolvers' => env('CGA_BROKER_DNS_RESOLVERS', '1.1.1.1:53'),
            // Whether to SKIP lego's DNS propagation check. Default FALSE: lego confirms propagation via
            // the configured dns_resolvers above (reliable — it WAITS for the TXT, avoiding a validation
            // race). Set TRUE only where no resolver is reachable for the check (then LE's own validators
            // are the sole verification, with a small propagation-race risk).
            'dns_disable_cp' => env('CGA_BROKER_DNS_DISABLE_CP', false),
        ],
    ],

    /*
    | W-1037 - sites. max_hosts: the most host name entries of one site. One entry is one host
    | name, or one whole domain with every name under it.
    */
    'sites' => [
        'max_hosts' => (int) env('CGA_SITES_MAX_HOSTS', 20),
    ],

    /*
    | W-0498 - certificates for own domains (a domain of a person, a household, an organization or
    | the community, listed at /settings/domains).
    | provider: none (a request is saved and waits), lego (a certificate authority, by challenge
    | delegation), or local_test (a test authority that exists on this box only).
    | delegate_zone: the zone the challenges are answered in. The holder of a domain publishes one
    | CNAME record that points _acme-challenge.<domain> into this zone. This box holds the DNS key
    | of the zone (the broker credential of the zone or of a domain above it). The holder's own
    | DNS key is never asked for.
    | server: the address of the certificate authority. Empty means the staging service of Let's
    | Encrypt. renew_days: a certificate that ends within this many days is asked for again.
    */
    'own_domains' => [
        'acme' => [
            'provider' => env('CGA_DOMAINS_ACME_PROVIDER', 'none'),
            'email' => env('CGA_DOMAINS_ACME_EMAIL', env('CGA_BROKER_ACME_EMAIL', '')),
            'server' => env('CGA_DOMAINS_ACME_SERVER', ''),
            'delegate_zone' => env('CGA_DOMAINS_ACME_DELEGATE_ZONE', ''),
            'dns_provider' => env('CGA_DOMAINS_ACME_DNS_PROVIDER', 'cloudflare'),
            'dns_resolvers' => env('CGA_DOMAINS_ACME_DNS_RESOLVERS', env('CGA_BROKER_DNS_RESOLVERS', '1.1.1.1:53')),
            'lego_bin' => env('CGA_BROKER_LEGO_BIN', 'lego'),
            'test_days' => (int) env('CGA_DOMAINS_ACME_TEST_DAYS', 90),
            'test_path' => env('CGA_DOMAINS_ACME_TEST_PATH', storage_path('app/acme')),
            'renew_days' => (int) env('CGA_DOMAINS_ACME_RENEW_DAYS', 30),
        ],
    ],

    /*
    | W-0500 - how a client finds its nearest box. Each node serves a signed "where to reach me"
    | document. The resolver reads the documents of known peers to find the boxes for an address.
    | mesh_roots: names a short address may leave out (earth means earth.<root>).
    | document_ttl_seconds: how long a served document stays valid.
    | cache_seconds: how long a fetched document is reused. hop_limit: the most documents one
    | lookup fetches. time_limit_seconds: the longest one lookup runs. hop_timeout_seconds: the
    | longest one fetch waits.
    */
    'reach' => [
        'mesh_roots' => array_values(array_filter(array_map(
            fn ($v) => strtolower(trim($v)),
            explode(',', (string) env('CGA_REACH_MESH_ROOTS', 'worldofstatecraft.org'))
        ))),
        'document_ttl_seconds' => (int) env('CGA_REACH_DOCUMENT_TTL_SECONDS', 86400),
        // How long this node reuses its own signed document when no input has changed.
        'envelope_cache_seconds' => (int) env('CGA_REACH_ENVELOPE_CACHE_SECONDS', 300),
        'cache_seconds' => (int) env('CGA_REACH_CACHE_SECONDS', 600),
        'hop_limit' => (int) env('CGA_REACH_HOP_LIMIT', 8),
        'time_limit_seconds' => (float) env('CGA_REACH_TIME_LIMIT_SECONDS', 4),
        'hop_timeout_seconds' => (float) env('CGA_REACH_HOP_TIMEOUT_SECONDS', 2),
    ],

    /*
    | Lane S2 (wn-reach-check) - the network check on the reach page.
    | echo_url: a neutral address that answers with the public address it sees, as plain text.
    |   The request carries no data of the person. Empty turns this one check off.
    | timeout_seconds: the longest one outside request of the check waits.
    | peer_limit: how many linked nodes are asked to try ports 80 and 443 from outside.
    | stale_minutes: a run older than this that never ended does not block a new run.
    */
    'network_check' => [
        'echo_url' => (string) env('CGA_NETWORK_CHECK_ECHO_URL', 'https://api.ipify.org'),
        'timeout_seconds' => (float) env('CGA_NETWORK_CHECK_TIMEOUT_SECONDS', 5),
        'peer_limit' => (int) env('CGA_NETWORK_CHECK_PEER_LIMIT', 2),
        'stale_minutes' => (int) env('CGA_NETWORK_CHECK_STALE_MINUTES', 5),
    ],

    /*
    | W-0499 - the relay a node offers to a linked box that cannot be reached from outside.
    | network: the private range of the tunnels when the operator has saved none.
    | port: the UDP port relayed boxes connect to when the operator has saved none.
    | own_tls: host:port of the own TLS service that the stream passer hands this box's own streams to.
    */
    'relay' => [
        'network' => (string) env('CGA_RELAY_NETWORK', '10.88.0.0/24'),
        'port' => (int) env('CGA_RELAY_PORT', 51820),
        // The own TLS service of this box. The stream passer hands it the streams for this box's own names.
        'own_tls' => (string) env('CGA_RELAY_OWN_TLS', 'tlsproxy:443'),
    ],

    /*
    | W-0497 - the name server of this box (php artisan node:zone-serve).
    | port: the port it listens on inside its container. The box publishes it as port 53.
    | hold_seconds: for how long the records of the zone are reused between questions.
    */
    'zone' => [
        'port' => (int) env('CGA_ZONE_PORT', 5353),
        'hold_seconds' => (int) env('CGA_ZONE_HOLD_SECONDS', 5),
    ],

    /*
    | W-0607 - the locked area. The seconds an unlocked area stays open with no use of it.
    | After that it closes and asks for the second unlock again.
    */
    'locked_area_idle_seconds' => (int) env('CGA_LOCKED_AREA_IDLE_SECONDS', 300),
    // Private media hides again after this time with no use of it. A film that plays is use.
    // The most small pictures of the media library that the node keeps (App\Services\Media\StillPicture).
    'media_stills_keep' => (int) env('CGA_MEDIA_STILLS_KEEP', 20000),
    'private_media_idle_seconds' => (int) env('CGA_PRIVATE_MEDIA_IDLE_SECONDS', 1800),

    /*
    | W-0710 - the closing of a dissolved middle layer.
    | batch: rows per batch (0 = follow the host's sweep chunk).
    | slice_seconds: how long one queued job runs before it queues itself again.
    | dispatch: queue the closing job when a dissolution passes.
    */
    'layer_closure' => [
        'batch' => (int) env('CGA_LAYER_CLOSE_BATCH', 0),
        'slice_seconds' => (float) env('CGA_LAYER_CLOSE_SLICE', 20),
        'dispatch' => true,
    ],

    /*
    | Lane page-abort (W-0672) - a web page stops its database work when it takes too long or its
    | browser has left. These limits apply to web requests only (App\Http\Middleware\BoundPageWork);
    | queue jobs, the scheduler, artisan commands, migrations and the ETL never get them.
    | read_statement_ms   the longest one database statement of a reading page (GET, HEAD) may run.
    |                     Past it the statement is cancelled and the person sees "this page took too
    |                     long" with a button to try again. 0 = no limit.
    | write_statement_ms  the same limit for a request that changes data. 0 = no limit, so a write is
    |                     never cut.
    | read_budget_ms      the whole time a reading page may work. Past it the checks between the steps
    |                     of the heavy pages stop the page. Never below the statement limit in force.
    |                     0 = no limit.
    | client_check_ms     how often the database checks, while a statement runs, that the web worker
    |                     is still connected. A statement of a worker that ended is cancelled. 0 = off.
    | route_ms            a higher statement limit for named routes that need it (route name => ms).
    |                     The map layers build once and are then kept in the cache for every visitor:
    |                     the place shapes, the district shape pages of the district maps page and the
    |                     districts inside the large places (revealed).
    */
    'page_abort' => [
        'enabled' => (bool) env('CGA_PAGE_ABORT', true),
        'read_statement_ms' => (int) env('CGA_WEB_READ_STATEMENT_MS', 60000),
        'write_statement_ms' => (int) env('CGA_WEB_WRITE_STATEMENT_MS', 0),
        'read_budget_ms' => (int) env('CGA_WEB_READ_BUDGET_MS', 180000),
        'client_check_ms' => (int) env('CGA_WEB_CLIENT_CHECK_MS', 5000),
        'route_ms' => [
            'jurisdictions.children.geojson' => (int) env('CGA_WEB_MAP_LAYER_STATEMENT_MS', 300000),
            'jurisdictions.siblings.geojson' => (int) env('CGA_WEB_MAP_LAYER_STATEMENT_MS', 300000),
            'jurisdictions.self.geojson' => (int) env('CGA_WEB_MAP_LAYER_STATEMENT_MS', 300000),
            'legislatures.revealed.geojson' => (int) env('CGA_WEB_MAP_LAYER_STATEMENT_MS', 300000),
            'district-shapes.page' => (int) env('CGA_WEB_MAP_LAYER_STATEMENT_MS', 300000),
        ],
    ],

    /*
    | Row W-1115: the PDF of a document that goes out for signature (scripts/signing/paper.py).
    | signing_paper_python   the Python that has the Pango binding (python3-gi). Without it the box
    |                        writes documents in Latin letters only, and says so for other letters.
    | signing_paper_seconds  how long one document may take.
    */
    'signing_paper_python' => env('CGA_SIGNING_PAPER_PYTHON', 'python3'),
    'signing_paper_seconds' => (int) env('CGA_SIGNING_PAPER_SECONDS', 180),

    /*
    | The map background that is read from the internet (his order of 2026-12-29).
    |
    | A box with no local map file still shows a map background: the browser reads the public
    | Protomaps planet file in parts (HTTP range requests), only the tiles a person looks at.
    | Nothing is downloaded to the box. The file is the Protomaps basemap of OpenStreetMap data,
    | an ODbL Produced Work (credit to OpenStreetMap is shown on the map). The host below is
    | Source Cooperative, which allows a browser of any site to read the file. The node operator
    | can enter another address in Map settings, for example a copy in their own storage.
    | An empty value turns the internet file off.
    */
    'maps' => [
        'stream_url' => env('CGA_BASEMAP_STREAM_URL', 'https://data.source.coop/protomaps/openstreetmap/v4.pmtiles'),
    ],
];
