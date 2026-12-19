<?php

use App\Services\Legislature\BillReadings;
use Illuminate\Database\Migrations\Migration;

/**
 * The moment readings began, for a box that ran 2027_01_15_110000 in its first form.
 *
 * That form wrote one carried row for each reading of each bill and no mark. The form of today
 * writes the mark and no row. A box that already has the first update on its list does not run it
 * again, so this update writes the mark there: the key bill_readings_began_at of
 * instance_settings.setup_completion_notes, kept when already there.
 *
 * The mark is the time of this run. The list of updates of a box holds no run time, so the time of
 * the first run is not known. The later time is safe: a bill introduced between the two runs has a
 * real row for each reading it settled, and a real row always wins over the carried reading.
 *
 * The cost does not grow with the bills: one read and at most one write of the one instance row.
 */
return new class extends Migration
{
    public function up(): void
    {
        BillReadings::reset();
        BillReadings::markBegan();
    }

    public function down(): void
    {
        // The mark is part of the record of the box. It stays.
    }
};
