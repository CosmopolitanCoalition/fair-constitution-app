<?php

/*
|--------------------------------------------------------------------------
| The copy of community records to the mesh (work row W-0996)
|--------------------------------------------------------------------------
| Operator ruling 2026-12-19, night: an act on a community is copied to the
| mesh at once, so a box that leaves or is destroyed loses nothing.
|
| `tables` lists the kinds of rows that are copied, parents first. That order
| is the order a receiving node opens them in. Each table has an `id` column.
|
|   public   true: the row is a public record of the community and travels as
|            plain text inside the signed message. Every other row is sealed
|            to the receiving node (a libsodium sealed box to its pinned key)
|            and stays sealed in that node's store until the node opens the
|            community.
|   only     the columns that are copied. Without it every column is copied.
|   except   columns that are never copied.
|   held     true: a ballot table. Its rows are read and written only by
|            BallotBox and travel at once (operator ruling 2026-12-20, work row
|            W-1092). The record that a person voted is sealed to the receiving
|            node, in its own row.
|   batch    true: the ballot itself. It travels under the key of its batch,
|            which the receiving node does not have. The key goes out when the
|            batch holds ballot_batch_size ballots or is ballot_batch_minutes
|            old, whichever is first. The receiving node then opens the copies
|            of the batch together.
|
| The election key is never copied as stored. The sending node adds the raw
| key to the sealed row, and the receiving node wraps it under its own key.
*/

return [
    // A filing is copied within this many seconds when the other node answers. The page shows the real delay.
    'target_seconds' => (int) env('CGA_MESH_COPY_TARGET_SECONDS', 5),

    // One message holds at most this share of the largest body a node accepts, and at most this many rows.
    'chunk_body_share' => (float) env('CGA_MESH_COPY_CHUNK_BODY_SHARE', 0.0625),
    'chunk_rows' => (int) env('CGA_MESH_COPY_CHUNK_ROWS', 500),
    // One run of the job sends at most this many messages to one node, then the next run continues.
    'chunks_per_run' => (int) env('CGA_MESH_COPY_CHUNKS_PER_RUN', 40),
    // The key of a ballot batch goes out at this many ballots, or when the batch is this many minutes old.
    'ballot_batch_size' => (int) env('CGA_MESH_COPY_BALLOT_BATCH_SIZE', 20),
    'ballot_batch_minutes' => (int) env('CGA_MESH_COPY_BALLOT_BATCH_MINUTES', 60),
    // One row larger than this is not copied. Its id and table are recorded as the last error.
    'row_max_bytes' => (int) env('CGA_MESH_COPY_ROW_MAX_BYTES', 262144),

    'tables' => [
        'users' => ['only' => ['id', 'name', 'display_name', 'status', 'home_server_id', 'terms_accepted_at', 'timezone', 'locale', 'created_at', 'updated_at']],
        'constitutional_settings' => ['public' => true],
        'setting_changes' => ['public' => true],
        'organizations' => [],
        'org_memberships' => [],
        'residency_claims' => [],
        'residency_confirmations' => [],
        'legislatures' => ['public' => true],
        'legislature_members' => ['public' => true],
        'legislature_sessions' => ['public' => true],
        'session_attendance' => ['public' => true],
        'terms' => ['public' => true],
        'vacancies' => ['public' => true],
        'committees' => ['public' => true],
        'committee_seats' => ['public' => true],
        'committee_meetings' => ['public' => true],
        'committee_reports' => ['public' => true],
        'bills' => ['public' => true],
        'bill_versions' => ['public' => true],
        'laws' => ['public' => true],
        'law_versions' => ['public' => true],
        'motions' => ['public' => true],
        'chamber_votes' => ['public' => true],
        'chamber_vote_proposals' => ['public' => true],
        'vote_casts' => ['public' => true],
        'chamber_vote_tallies' => ['public' => true],
        'petitions' => ['public' => true],
        'petition_signatures' => [],
        'emergency_powers' => ['public' => true],
        'executives' => ['public' => true],
        'executive_members' => ['public' => true],
        'executive_orders' => ['public' => true],
        'departments' => ['public' => true],
        'appointments' => ['public' => true],
        'judiciaries' => ['public' => true],
        'judicial_seats' => ['public' => true],
        'judicial_nominations' => ['public' => true],
        'cases' => [],
        'case_parties' => [],
        'case_filings' => [],
        'opinions' => [],
        'verdicts' => [],
        'election_boards' => ['public' => true],
        'election_board_members' => ['public' => true],
        // The public half stays here too: the other box makes it from the key after the proof (BallotKeyRewrapService).
        'elections' => ['except' => ['ballot_key_wrapped', 'ballot_public_key']],
        'election_races' => ['public' => true],
        'referendum_questions' => ['public' => true],
        'candidacies' => ['public' => true],
        'endorsements' => ['public' => true],
        'approvals' => [],
        'approval_standings' => ['public' => true],
        'ballot_envelopes' => ['held' => true],
        'ballot_pool' => ['held' => true, 'batch' => true],
        'ballots' => ['held' => true, 'batch' => true],
        'tabulations' => ['public' => true],
        'tabulation_rounds' => ['public' => true],
        'race_results' => ['public' => true],
        'published_rankings' => ['public' => true],
        'election_certifications' => ['public' => true],
        'election_audits' => ['public' => true],
    ],
];
