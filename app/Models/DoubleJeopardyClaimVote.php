<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The vote of one judge of the panel on a double jeopardy claim (operator ruling 2026-12-19). */
class DoubleJeopardyClaimVote extends Model
{
    use HasUuids;

    protected $fillable = [
        'id',
        'claim_id',
        'case_id',
        'judicial_seat_id',
        'user_id',
        'sustain',
        'reason',
        'voted_at',
    ];

    protected $casts = [
        'sustain' => 'boolean',
        'voted_at' => 'datetime',
    ];
}
