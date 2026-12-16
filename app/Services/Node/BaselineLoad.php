<?php

namespace App\Services\Node;

use App\Services\AuditService;
use App\Services\Federation\BaselineFiles;
use App\Services\Setup\MapAcceptanceOptions;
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
 * manifest sha256.
 */
class BaselineLoad
{
    /** The one action the host step carries out for this class. */
    public const ACTION = 'baseline_load';

    /**
     * Takes the oldest fetched run for the host step. Null when none waits.
     *
     * @return array{id: string, action: string}|null
     */
    public function claim(): ?array
    {
        if (! BaselineFetch::available()) {
            return null;
        }
        $row = DB::table(BaselineFetch::TABLE)->where('state', BaselineFetch::FETCHED)->orderBy('created_at')->first();
        if ($row === null) {
            return null;
        }
        $taken = DB::table(BaselineFetch::TABLE)->where('id', $row->id)->where('state', BaselineFetch::FETCHED)
            ->update(['state' => BaselineFetch::LOADING, 'load_claimed_at' => now(), 'updated_at' => now()]);

        return $taken === 1 ? ['id' => (string) $row->id, 'action' => self::ACTION] : null;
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

        // The one acceptance path, in the mode a restore uses: no planet build starts, and the
        // operator decides when to build. Open geodata flags never block a loaded baseline.
        try {
            app(MapAcceptanceService::class)->accept(new MapAcceptanceOptions(
                mode: 'manual',
                acknowledgeOpenFlags: true,
                gateOnVerifier: false,
            ));
        } catch (\Throwable $e) {
            Log::warning('baseline load: map acceptance failed', ['error' => $e->getMessage()]);
            DB::table(BaselineFetch::TABLE)->where('id', $id)->update(['error' => 'accept_failed', 'updated_at' => now()]);
        }
        app(AuditService::class)->append('federation', 'baseline.loaded', [
            'manifest_sha256' => (string) $row->manifest_sha256,
            'commit' => $row->commit,
            'source_server_id' => $row->server_id,
            'files' => (int) $row->files_total,
            'bytes' => (int) $row->bytes_total,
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
