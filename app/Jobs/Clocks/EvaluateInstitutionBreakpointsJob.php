<?php

namespace App\Jobs\Clocks;

use App\Models\JurisdictionActivation;
use App\Services\Institutions\InstitutionBreakpoints;
use App\Services\Institutions\InstitutionOpenings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Institutions open at their population breakpoints (operator ruling 2026-12-19, night, rubric
 * box-settings-constitutional; work row W-1014).
 *
 * Two uses:
 *   with places   the places of one residency confirmation (the place and its parents, a handful
 *                 of rows by key). Filed after the commit of the confirmation.
 *   with no place the sweep of the clock. It catches a breakpoint that an act lowered and a box
 *                 that got this code after its places started.
 *
 * THE SWEEP IS BOUNDED AND RESUMABLE. Each run reads a roster of ROSTER started places after a
 * cursor (one keyset read of jurisdiction_activations), keeps the ones that have a confirmed
 * resident and an institution still closed, and evaluates them. The cursor is saved after each
 * roster, so a run that is stopped loses one roster. A run ends after BUDGET_SECONDS; the next
 * tick of the clock continues. At the end of the table the cursor returns to the start.
 * No statement reads a whole table: the count of residents of one place stops at the largest
 * breakpoint that is still closed (InstitutionOpenings::residents).
 */
class EvaluateInstitutionBreakpointsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    /** Started places read for each roster. */
    public const ROSTER = 500;

    /** Seconds of work for each run of the sweep. */
    public const BUDGET_SECONDS = 20;

    public const CURSOR_KEY = 'institution-breakpoints:cursor';

    private const START = '00000000-0000-0000-0000-000000000000';

    /** @param  list<string>  $jurisdictionIds  empty = the sweep */
    public function __construct(public array $jurisdictionIds = [])
    {
        $this->onQueue('long-running');
    }

    public function handle(InstitutionOpenings $openings): void
    {
        if (config('cga.clocks_frozen') || ! $openings->ready()) {
            return;
        }

        if ($this->jurisdictionIds !== []) {
            foreach (array_slice(array_values(array_unique($this->jurisdictionIds)), 0, 64) as $id) {
                $this->one($openings, (string) $id);
            }

            return;
        }

        $until = microtime(true) + self::BUDGET_SECONDS;
        $after = (string) Cache::get(self::CURSOR_KEY, self::START);
        $all = count(InstitutionBreakpoints::ORDER);

        do {
            $roster = DB::table('jurisdiction_activations')
                ->whereNull('deleted_at')
                ->where('state', JurisdictionActivation::STATE_SELF_GOVERNING)
                ->where('jurisdiction_id', '>', $after)
                ->orderBy('jurisdiction_id')
                ->limit(self::ROSTER)
                ->pluck('jurisdiction_id')
                ->map(fn ($id) => (string) $id)
                ->all();

            if ($roster === []) {
                Cache::forever(self::CURSOR_KEY, self::START);

                return;
            }

            $complete = DB::table('institution_openings')->whereIn('jurisdiction_id', $roster)
                ->groupBy('jurisdiction_id')->havingRaw('count(*) >= ?', [$all])->pluck('jurisdiction_id')
                ->map(fn ($id) => (string) $id)->all();
            $pending = array_values(array_diff($roster, $complete));
            $lived = $pending === [] ? [] : DB::table('residency_confirmations')->whereIn('jurisdiction_id', $pending)
                ->where('is_active', true)->distinct()->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->all();

            foreach ($lived as $id) {
                $this->one($openings, $id);
            }

            $after = (string) end($roster);
            Cache::forever(self::CURSOR_KEY, count($roster) < self::ROSTER ? self::START : $after);
        } while (count($roster) === self::ROSTER && microtime(true) < $until);
    }

    private function one(InstitutionOpenings $openings, string $jurisdictionId): void
    {
        try {
            $openings->evaluate($jurisdictionId);
        } catch (\Throwable $e) {
            // One place that fails never stops the others (the all-or-nothing law of bulk work).
            Log::warning(sprintf('Institution breakpoints: %s failed: %s', $jurisdictionId, $e->getMessage()));
        }
    }
}
