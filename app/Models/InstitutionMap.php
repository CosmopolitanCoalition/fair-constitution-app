<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A map one institution holds, with its purpose (work row W-0711). It groups whole places into named
 * areas. It holds no geometry and it is not a map of the election districts (LegislatureDistrictMap).
 */
class InstitutionMap extends Model
{
    use HasUuids;

    public const HOLDER_LEGISLATURE = 'legislature';

    public const HOLDER_COURT = 'judiciary';

    /** A municipal area of a place: an area with no neat boundary of its own. The holder is the place that defines it. */
    public const HOLDER_PLACE = 'place';

    public const HOLDER_ORGANIZATION = 'organization';

    public const HOLDERS = [self::HOLDER_LEGISLATURE, self::HOLDER_COURT, self::HOLDER_PLACE, self::HOLDER_ORGANIZATION];

    public const STATUS_PROPOSED = 'proposed';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = ['id', 'holder_type', 'holder_id', 'jurisdiction_id', 'purpose', 'name', 'description', 'status', 'vote_id',
        'created_by_user_id', 'adopted_at', 'archived_at'];

    protected $casts = ['adopted_at' => 'datetime', 'archived_at' => 'datetime'];
}
