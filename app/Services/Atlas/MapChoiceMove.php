<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1116: what a move of the home does to the map choice of a person. The entry is hidden until the
 * person chooses again, and a count made with a choice is taken back.
 *
 * This is apart from MapChoices because the residency forms run it. MapChoices names the pictures and
 * the households of people, and a rehearsal of a form (Flows\Practice\RehearsalScan) refuses each
 * form whose code reaches a file write.
 */
class MapChoiceMove
{
    public const TABLE = 'map_choices';

    public function __construct(private readonly AtlasPeople $people) {}

    /** The confirmed home of a person changed (ResidencyService). */
    public function residenceChanged(string $userId): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        $row = DB::table(self::TABLE)->where('subject_type', 'person')->where('subject_id', $userId)->first(['id', 'level', 'revision']);
        if ($row === null || $row->level === 'hidden') {
            return;
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['held_at' => now(), 'revision' => (int) $row->revision + 1, 'updated_at' => now()]);
        if ($row->level === 'counted') {
            $this->people->optOut($userId);
        }
    }
}
