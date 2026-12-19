<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Article IV §4: the vote of one judge of a panel on the judgment of one case (operator ruling
 * 2026-12-19). One row per judge and case. The votes are public record. The app counts them and
 * the judgment follows the majority of the panel (App\Services\Judiciary\JudgmentVotes).
 */
class JudgmentVote extends Model
{
    use HasUuids;

    protected $table = 'judgment_votes';

    protected $fillable = [
        'id',
        'case_id',
        'panel_id',
        'judicial_seat_id',
        'user_id',
        'outcome',
        'reason',
        'voted_at',
    ];

    protected $casts = [
        'voted_at' => 'datetime',
    ];

    public function case(): BelongsTo
    {
        return $this->belongsTo(CourtCase::class, 'case_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
