<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A versioned jurisdiction boundary plan (Phase F). Mirrors
 * legislature_district_maps: draft → active → archived; one active per root.
 */
class JurisdictionMap extends Model
{
    use HasUuids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'id', 'root_jurisdiction_id', 'name', 'description', 'status',
        'version_no', 'origin', 'origin_process_id', 'effective_start', 'effective_end',
    ];

    protected $casts = [
        'version_no' => 'integer',
        'effective_start' => 'date',
        'effective_end' => 'date',
    ];

    /**
     * Opens the next ACTIVE version of a root's boundary plan: the one owner of this write.
     *
     * One active version per root (unique index jurisdiction_maps_one_active_per_root). The version
     * in force is archived first, with its end date, and then the new one is written. Call it
     * inside the transaction of the act that changes the boundary.
     *
     * @param  array<string, mixed>  $attributes  name, origin, origin_process_id, description
     */
    public static function openNextVersion(string $rootJurisdictionId, array $attributes): self
    {
        $today = now()->toDateString();

        static::query()
            ->where('root_jurisdiction_id', $rootJurisdictionId)
            ->where('status', self::STATUS_ACTIVE)
            ->lockForUpdate()
            ->get()
            ->each(fn (self $map) => $map->forceFill(['status' => self::STATUS_ARCHIVED, 'effective_end' => $today])->save());

        // The highest version number of the root, the deleted versions included.
        $next = (int) static::withTrashed()->where('root_jurisdiction_id', $rootJurisdictionId)->max('version_no') + 1;

        return static::create([
            'root_jurisdiction_id' => $rootJurisdictionId,
            'status' => self::STATUS_ACTIVE,
            'version_no' => $next,
            'effective_start' => $today,
        ] + $attributes);
    }
}
