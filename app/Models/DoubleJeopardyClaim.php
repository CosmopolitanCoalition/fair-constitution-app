<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Operator ruling 2026-12-19 (rubric double-jeopardy-claim): a party of a case, normally the
 * defense, claims to the court that the case breaches double jeopardy (Art. II §8). The panel of
 * the case decides the claim by its votes. App\Services\Judiciary\DoubleJeopardyClaims owns the rows.
 */
class DoubleJeopardyClaim extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUSTAINED = 'sustained';

    public const STATUS_REFUSED = 'refused';

    protected $fillable = [
        'id',
        'case_id',
        'panel_id',
        'filed_by_user_id',
        'party_id',
        'advocate_id',
        'reason',
        'status',
        'votes_for',
        'votes_against',
        'record_id',
        'decided_at',
    ];

    protected $casts = [
        'votes_for' => 'integer',
        'votes_against' => 'integer',
        'decided_at' => 'datetime',
    ];
}
