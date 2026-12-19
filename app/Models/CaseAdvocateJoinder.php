<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Article IV §4: one request of an advocate to join a case, or one invitation of a party to an
 * advocate (operator ruling 2026-12-19). An accepted row joins the advocate to the case.
 * The one owner of the rows is App\Services\Judiciary\AdvocateJoinders.
 */
class CaseAdvocateJoinder extends Model
{
    use HasUuids;

    public const ORIGIN_REQUEST = 'request';

    public const ORIGIN_INVITATION = 'invitation';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    protected $table = 'case_advocate_joinders';

    protected $fillable = [
        'id',
        'case_id',
        'advocate_id',
        'advocate_user_id',
        'party_id',
        'origin',
        'status',
        'opened_by_user_id',
        'answered_by_user_id',
        'answered_as',
        'answered_at',
        'note',
    ];

    protected $casts = [
        'answered_at' => 'datetime',
    ];

    public function case(): BelongsTo
    {
        return $this->belongsTo(CourtCase::class, 'case_id');
    }

    public function advocate(): BelongsTo
    {
        return $this->belongsTo(Advocate::class, 'advocate_id');
    }
}
