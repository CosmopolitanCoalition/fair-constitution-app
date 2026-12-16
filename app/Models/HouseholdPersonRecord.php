<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * W-0789: a household person record. A person the head adds with a name only: no email, no
 * sign-in, and no voting or candidacy right (those attach to an account with residency). The
 * person claims the record later through a one-time link, or the box owner offers it to an account
 * and the record is claimed when that person accepts the invitation.
 * A claimed record stays as history. App\Services\Household\Households writes these rows.
 */
class HouseholdPersonRecord extends Model
{
    use HasUuids, SoftDeletes;

    public const STATUS_UNCLAIMED = 'unclaimed';

    /** Offered by the box owner to an account; it waits for that person to accept the invitation. */
    public const STATUS_OFFERED = 'offered';

    public const STATUS_CLAIMED = 'claimed';

    public const STATUS_REMOVED = 'removed';

    public const ROLES = ['adult', 'child', 'guest'];

    protected $table = 'household_person_records';

    protected $fillable = [
        'id', 'household_id', 'name', 'role', 'relationship', 'is_minor', 'status', 'created_by',
        'claim_invite_id', 'claimed_user_id', 'claimed_by', 'claimed_at',
    ];

    protected $casts = [
        'is_minor' => 'boolean',
        'claimed_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_UNCLAIMED;
    }
}
