<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Setup flow 17 (W-0782): one guest in one call. A guest has no account and no users row.
 *
 * The seat holds the typed name, the room (kind and entity id), the state and the call identity
 * the guest pass is made for. It never holds an address: address_hash is a salted hash. The seat
 * gives no vote, no ballot, no form and no other room. See App\Services\Rooms\GuestCalls.
 */
class GuestCallSeat extends Model
{
    use HasUuids;

    public const STATUS_WAITING = 'waiting';
    public const STATUS_ADMITTED = 'admitted';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_REMOVED = 'removed';
    public const STATUS_LEFT = 'left';

    /** A seat in one of these states still holds a guest place in its room. */
    public const LIVE = [self::STATUS_WAITING, self::STATUS_ADMITTED];

    /** The domain of a guest call identity. It is not a Matrix server, so no real handle can match it. */
    public const IDENTITY_DOMAIN = 'guest.invalid';

    protected $table = 'guest_call_seats';

    protected $fillable = [
        'id', 'invite_id', 'room_kind', 'room_entity_id', 'matrix_room_id', 'display_name', 'status',
        'identity', 'browser_hash', 'address_hash', 'user_id', 'decided_by_user_id', 'admitted_at',
        'ended_at', 'last_seen_at',
    ];

    protected $casts = [
        'admitted_at' => 'datetime',
        'ended_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function invite(): BelongsTo
    {
        return $this->belongsTo(Invite::class, 'invite_id');
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function isAdmitted(): bool
    {
        return $this->status === self::STATUS_ADMITTED;
    }

    /** The name shown in the roster, the chat and any recording: 'Name (guest)'. */
    public function publicName(): string
    {
        return __(':name (guest)', ['name' => $this->display_name]);
    }

    /** True for a call identity that belongs to a guest seat. */
    public static function isGuestIdentity(?string $identity): bool
    {
        return is_string($identity) && preg_match('/^@guest-[a-z0-9]{12,40}:'.preg_quote(self::IDENTITY_DOMAIN, '/').'$/', $identity) === 1;
    }

    /** A fresh call identity. It has the shape of a room handle, so the roster and floor carry it. */
    public static function freshIdentity(): string
    {
        return '@guest-'.strtolower(bin2hex(random_bytes(8))).':'.self::IDENTITY_DOMAIN;
    }
}
