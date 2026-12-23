<?php

namespace App\Services\Node;

use App\Services\AuditService;
use App\Services\Federation\BaselineFiles;
use App\Services\Setup\MapAcceptanceOptions;
use App\Services\Setup\MapAcceptanceResult;
use App\Services\Setup\MapAcceptanceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * W-0794 - the load of fetched map baseline files, carried out by the host step.
 *
 * The web process never runs docker or the load program. When a fetch ends in `fetched`, the host
 * step (scripts/ops/bundle_supervisor.py, the fixed action `baseline_load`) takes the run through
 * `php artisan baseline:host claim`, runs scripts/baseline/load_baseline.sh with FRESH=1 on the
 * baseline folder, asks `baseline:host status <id>` while it runs (a stop ends the program), and
 * closes the run through `baseline:host report <id>`. Nothing from the app reaches the command line:
 * the claim answer is an id and the fixed action name.
 *
 * While the load runs the page reads the marks of the load program (<table>.loaded and
 * <table>.indexed). When the load ends well, the map is accepted through the one acceptance path
 * (MapAcceptanceService, manual mode, the same as a restore) and one audit entry names the
 * manifest sha256. A run counts as `loaded` only when that acceptance says accepted.
 */
class BaselineLoad
{
    /** The one action the host step carries out for this class. */
    public const ACTION = 'baseline_load';

    /** The error of a run whose tables loaded and whose map acceptance refused. */
    public const NOT_ACCEPTED = 'not_accepted';

    /**
     * Takes the oldest fetched run for the host step. Null when none waits.
     *
     * Wave V7: with $hostHoldsNoLoad the host step says that it follows no load now (it started
     * again, or its load ended with no report). A run that is still `loading` then has no host
     * step that will close it, so it is handed out again, before any fetched run, with
     * `reclaimed` true. The host step is the only side that can see the load program, so the
     * hand-out follows its word alone: no timer decides it. The host step then looks for a load
     * program that still runs on the host: it follows that one, or it starts the load again (the
     * load skips the tables that hold their rows already).
     *
     * @return array{id: string, action: string, reclaimed?: bool}|null
     */
    public function claim(bool $hostHoldsNoLoad = false): ?array
    {
        if (! BaselineFetch::available()) {
            return null;
        }
        if ($hostHoldsNoLoad) {
            $left = DB::table(BaselineFetch::TABLE)->where('state', BaselineFetch::LOADING)->orderBy('created_at')->first();
            if ($left !== null) {
                $taken = DB::table(BaselineFetch::TABLE)->where('id', $left->id)->where('state', BaselineFetch::LOADING)
                    ->update(['load_claimed_at' => now(), 'updated_at' => now()]);

                if ($taken === 1) {
                    self::readyHostFolder();
                }

                return $taken === 1 ? ['id' => (string) $left->id, 'action' => self::ACTION, 'reclaimed' => true] : null;
            }
        }
        $row = DB::table(BaselineFetch::TABLE)->where('state', BaselineFetch::FETCHED)->orderBy('created_at')->first();
        if ($row === null) {
            return null;
        }
        $taken = DB::table(BaselineFetch::TABLE)->where('id', $row->id)->where('state', BaselineFetch::FETCHED)
            ->update(['state' => BaselineFetch::LOADING, 'load_claimed_at' => now(), 'updated_at' => now()]);

        if ($taken === 1) {
            self::readyHostFolder();
        }

        return $taken === 1 ? ['id' => (string) $row->id, 'action' => self::ACTION] : null;
    }

    /**
     * W-0779: makes the folder of the marks and the log file of the load, and gives them to the
     * account that owns the code on the box. The host step runs as that account, while the app
     * made the baseline folder as its own. With no write access the load kept no mark and no log
     * (Voyager 2026-12-22). A change of owner that is not allowed is left: the load program checks
     * its folder itself and says so.
     */
    private static function readyHostFolder(): void
    {
        $log = BaselineFiles::dir().'/load.log';
        @mkdir(BaselineFiles::loadDir(), 0775, true);
        if (! is_file($log)) {
            @touch($log);
        }
        $owner = @fileowner(base_path('artisan'));
        $group = @filegroup(base_path('artisan'));
        foreach ([BaselineFiles::loadDir(), $log, ...(glob(BaselineFiles::loadDir().'/*') ?: [])] as $path) {
            if ($owner !== false && @fileowner($path) !== $owner) {
                @chown($path, $owner);
                @chgrp($path, $group);
            }
        }
    }

    /** True when the host step must end the load program: the run is no longer loading. */
    public function shouldStop(string $id): bool
    {
        if (! BaselineFetch::available()) {
            return true;
        }

        return DB::table(BaselineFetch::TABLE)->where('id', $id)->value('state') !== BaselineFetch::LOADING;
    }

    /**
     * Closes a run with what the host saw. A run that was stopped meanwhile stays stopped.
     * Returns a problem text, or null when stored.
     */
    public function report(string $id, bool $ok, string $message): ?string
    {
        if (! BaselineFetch::available()) {
            return __('The table for the map baseline is missing. Run the database update first.');
        }
        $row = DB::table(BaselineFetch::TABLE)->where('id', $id)->first();
        if ($row === null) {
            return __('No such map baseline run.');
        }
        if ($row->state !== BaselineFetch::LOADING) {
            return null;
        }
        if (! $ok) {
            $file = preg_match('/([0-9]{1,4}_[a-z0-9_]{1,63}\.copy\.zst)/', $message, $m) === 1 ? $m[1] : null;
            DB::table(BaselineFetch::TABLE)->where('id', $id)->where('state', BaselineFetch::LOADING)->update([
                'state' => BaselineFetch::FAILED, 'error' => str_contains($message, 'sha256') ? 'load_checksum' : 'load_failed',
                'error_file' => $file, 'finished_at' => now(), 'updated_at' => now(),
            ]);

            return null;
        }
        $changed = DB::table(BaselineFetch::TABLE)->where('id', $id)->where('state', BaselineFetch::LOADING)
            ->update(['state' => BaselineFetch::LOADED, 'error' => null, 'finished_at' => now(), 'updated_at' => now()]);
        if ($changed !== 1) {
            return null;
        }
        Cache::forget('node-read-serve:map_data');
        // W-1043: the map now holds the place the template organizations are registered at.
        app(TemplateOrganizations::class)->ensureQuietly();

        // The one acceptance path, in the mode a restore uses: no planet build starts, and the
        // operator decides when to build. Open geodata flags never block a loaded baseline.
        $outcome = 'error';
        try {
            $outcome = (string) app(MapAcceptanceService::class)->accept(new MapAcceptanceOptions(
                mode: 'manual',
                acknowledgeOpenFlags: true,
                gateOnVerifier: false,
            ))->outcome;
        } catch (\Throwable $e) {
            Log::warning('baseline load: map acceptance failed', ['error' => $e->getMessage()]);
        }
        // Wave V7: the run is `loaded` only when the map is accepted. The map is accepted when the
        // acceptance stamps it now, and also when the stamp was there already: nothing more to do,
        // a build that runs, or a halted build that goes on (MapAcceptanceResult::MAP_IS_ACCEPTED).
        // Any other answer (no instance row, a refusal, an error) leaves the run failed with a
        // reason. The tables stay loaded, and a new start goes on from them and accepts again.
        $accepted = in_array($outcome, MapAcceptanceResult::MAP_IS_ACCEPTED, true);
        if (! $accepted) {
            Log::warning('baseline load: the map was not accepted', ['outcome' => $outcome]);
            DB::table(BaselineFetch::TABLE)->where('id', $id)->where('state', BaselineFetch::LOADED)->update([
                'state' => BaselineFetch::FAILED, 'error' => $outcome === 'error' ? 'accept_failed' : self::NOT_ACCEPTED,
                'updated_at' => now(),
            ]);
        }
        app(AuditService::class)->append('federation', 'baseline.loaded', [
            'manifest_sha256' => (string) $row->manifest_sha256,
            'commit' => $row->commit,
            'source_server_id' => $row->server_id,
            'files' => (int) $row->files_total,
            'bytes' => (int) $row->bytes_total,
            'accepted' => $accepted,
            'acceptance' => mb_substr($outcome, 0, 40),
        ], 'W-0794');

        return null;
    }

    /**
     * The marks of the load program: how many tables hold their rows, and how many their indexes.
     *
     * @return array{tables_total: int, loaded: int, indexed: int}
     */
    public static function marks(int $tables): array
    {
        $dir = BaselineFiles::loadDir();

        return [
            'tables_total' => $tables,
            'loaded' => is_dir($dir) ? count(glob($dir.'/*.loaded') ?: []) : 0,
            'indexed' => is_dir($dir) ? count(glob($dir.'/*.indexed') ?: []) : 0,
        ];
    }
}
