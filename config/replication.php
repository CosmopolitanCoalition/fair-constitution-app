<?php

// Copies of people's data on other boxes (W-0505). Every size left empty here is worked out from
// the box at run time (see App\Services\Replication\CopySeal and DiskShareAllowance).

return [
    // The folder where this box keeps the sealed parts it holds for other boxes.
    'root' => env('REPLICATION_DIR') ?: storage_path('app/replication'),

    // Bytes of data in one part before it is sealed. Empty: one sixty-fourth of the memory this
    // process may use, between 64 KB and 4 MB.
    'part_bytes' => env('REPLICATION_PART_BYTES'),

    // Rows read from a table in one query. Empty: the backup batch size of this box.
    'batch_rows' => env('REPLICATION_BATCH_ROWS'),

    // Proof questions made for a part each time it is sent or read back.
    'proofs_per_part' => (int) env('REPLICATION_PROOFS_PER_PART', 6),

    // The share of a part one proof question covers, from 0.01 to 1. With 1 every question covers
    // the whole part from a random starting point, so any changed byte is found.
    'proof_share' => (float) env('REPLICATION_PROOF_SHARE', 1.0),

    // What this box lends to one link. Empty bytes: the share below of the free disk space.
    'hold_bytes' => env('REPLICATION_HOLD_BYTES'),
    'hold_share' => (float) env('REPLICATION_HOLD_SHARE', 0.10),

    // Rounds in a row without an answer before a copy is shown as not answering.
    'no_answer_rounds' => (int) env('REPLICATION_NO_ANSWER_ROUNDS', 3),

    // Lane copies-restore: stretching rounds for the phrase of a new key file. Empty: 210000.
    'key_file_rounds' => env('REPLICATION_KEY_FILE_ROUNDS'),
];
