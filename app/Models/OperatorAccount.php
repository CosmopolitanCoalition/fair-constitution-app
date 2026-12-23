<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Phase G (G-OP) — the LOCAL operator account: the record of a person's work as
 * operator of this node (signing devices, consents, the mesh identity).
 *
 * W-0666 (one sign-in, operator order 2026-12-23): it is no sign-in. A person signs
 * in once at /login. `user_id` names the person; the person's node-operator
 * permission (users.is_operator) decides, and App\Services\Identity\NodeOperators
 * finds this row. `RoleService` never reads operator state: operating a node gives
 * no governance role (the plane wall, pinned by OperatorPlaneSeparationTest).
 *
 * `password` is `$hidden`, is tried nowhere and NEVER federates. Cross-mesh
 * recognition is by device-key POSSESSION (OperatorDevice + MeshOperatorKey).
 */
class OperatorAccount extends Authenticatable
{
    use HasUuids, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'server_id',
        'username',
        'password',
        'mesh_operator_id',
        'status',
        'last_login_at',
    ];

    /** Never serialize the credential — and the wire payloads never include it. */
    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'password'      => 'hashed',
        ];
    }

    /** The person this operator account belongs to (W-0666). Null on a row made before the link, until its person uses it. */
    public function person(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(OperatorDevice::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->deleted_at === null;
    }
}
