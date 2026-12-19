<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Article IV §4: the vote of one seated juror on the verdict of one case (operator ruling
 * 2026-12-19). One row per juror and jury. The app computes the verdict of the jury from the rows
 * (App\Services\Judiciary\JuryVotes). The vote of one juror is not shown to any other person: the
 * record of the case states the verdict and that the jury was unanimous.
 */
class JuryVote extends Model
{
    use HasUuids;

    protected $table = 'jury_votes';

    protected $fillable = [
        'id',
        'jury_id',
        'case_id',
        'jury_member_id',
        'user_id',
        'outcome',
        'voted_at',
    ];

    protected $casts = [
        'voted_at' => 'datetime',
    ];
}
