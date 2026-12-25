<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Education\EducationCatalogService;
use App\Services\Setup\SetupProgress;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Setup flow S8.1 (W-0788): the community data is ready. Host step, a resume point after the
 * personal part.
 *
 * Three states on the page:
 *   ready    the counts of places, district maps and chambers, and the line that this box
 *            counts only real people;
 *   running  the map download of stage 4 still runs: the Downloads card, come back when done;
 *   parked   Not now at S3.4 or S4.1: the community part waits for a data file or a linked box.
 *
 * Save ('Open the community') closes the step. It also seeds the Learn tracks when the box has
 * none (a box where the install seed was turned off or found seated role holders). The install
 * migration seeds them on a fresh box. The Learn seed arms the training gate; a fresh box has no
 * seated member, so nobody is redirected by it.
 */
class S8_1 extends BaseStepPage
{
    public const COMPONENT = 'Setup/Steps/Stage8';

    public function component(): string
    {
        return self::COMPONENT;
    }

    public function part(): string
    {
        return 'data';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $counts = $this->counts();
        $state = $counts['places'] > 0 ? 'ready' : $this->waiting($request->user());

        return $this->shape($state, $counts, $this->learnTracks() > 0);
    }

    public function sample(array $ctx): array
    {
        return $this->shape('ready', ['places' => 4210, 'maps' => 312, 'chambers' => 4210], false);
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $counts = $this->counts();
        if ($counts['places'] === 0) {
            // Recorded only with the data in place: the record closes the step (see probe).
            throw ValidationException::withMessages(['data' => __('The community data is not loaded yet.')]);
        }
        if ($this->learnTracks() === 0 && Schema::hasTable('education_tracks')) {
            app(EducationCatalogService::class)->publish();
        }

        return [
            'next' => null,
            'summary' => trans_choice('{1} :count place|[2,*] :count places', (int) $counts['places'], ['count' => $counts['places']]),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        if (! Schema::hasTable('jurisdictions')) {
            return null;
        }
        if (DB::table('jurisdictions')->exists()) {
            // The data alone does not close the step, and the Learn tracks do not either: the
            // install migration (learn:seed --fresh-only) seeds them before the owner sees this
            // page. The save ('Open the community') closes the step, so the stored state rules
            // and the stage card and the Finish card send the owner here until the owner saves.
            return null;
        }

        return $this->waiting($user) === 'running' ? 'running' : 'not_started';
    }

    /** 'running' while the stage 4 download runs, 'parked' when the person chose Not now, else 'empty'. */
    private function waiting(?User $user): string
    {
        $progress = app(SetupProgress::class);
        // The box rows as stored, and the state with the probe of the download step.
        $stored = [];
        foreach ((array) rescue(fn () => $progress->rows($user), [], false) as $row) {
            if (($row['scope'] ?? null) === 'box') {
                $stored[$row['step_id']] = $row['state'];
            }
        }
        $download = rescue(fn () => $progress->state('S4.1', $user), 'not_started', false);
        if ($download === 'running' || ($stored['S4.1'] ?? null) === 'running') {
            return 'running';
        }
        foreach (['S4.1', 'S3.4'] as $step) {
            if (in_array($stored[$step] ?? null, ['parked', 'skipped'], true)) {
                return 'parked';
            }
        }

        return 'empty';
    }

    /**
     * The counts the page shows. On PostgreSQL the planner estimate (a box can hold millions of
     * places, and an exact count reads every row); elsewhere an exact count.
     *
     * @return array{places: int, maps: int, chambers: int}
     */
    private function counts(): array
    {
        $out = [];
        foreach (['places' => 'jurisdictions', 'maps' => 'legislature_district_maps', 'chambers' => 'legislatures'] as $key => $table) {
            $out[$key] = (int) rescue(fn () => $this->count($table), 0, false);
        }

        return $out;
    }

    private function count(string $table): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            $estimate = DB::selectOne('SELECT reltuples::bigint AS n FROM pg_class WHERE oid = to_regclass(?)', [$table]);
            $n = (int) ($estimate->n ?? -1);
            if ($n > 0) {
                return $n;
            }
            // A table never analysed reads -1 or 0: look for one row.
            return DB::table($table)->exists() ? 1 : 0;
        }

        return DB::table($table)->count();
    }

    private function learnTracks(): int
    {
        if (! Schema::hasTable('education_tracks')) {
            return 0;
        }

        return (int) rescue(fn () => DB::table('education_tracks')->whereNull('deleted_at')->count(), 0, false);
    }

    private function shape(string $state, array $counts, bool $learn): array
    {
        return [
            'part' => 'data',
            'state' => $state,
            'counts' => $counts,
            'learn_ready' => $learn,
            'downloads_href' => '/setup/walk/S4.1',
        ];
    }
}
