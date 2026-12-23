<?php

namespace App\Jobs;

use App\Services\Integrations\AccountSync;
use App\Services\Integrations\Integrations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** W-0568: one copy of one connected Microsoft or Google account, asked for by its owner ("get my new mail"). */
class CopyAccount implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $userId, public readonly string $provider) {}

    /** Starts a copy of each signed-in account of a person. Returns how many. */
    public static function all(string $userId): int
    {
        if (! Schema::hasTable('user_integrations')) {
            return 0;
        }
        $on = DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->limit(80)->get(['provider', 'config'])
            ->filter(fn ($r) => in_array(Integrations::base((string) $r->provider), AccountSync::PROVIDERS, true) && ! empty((json_decode((string) $r->config, true) ?: [])['_token_id']));
        foreach ($on as $row) {
            self::dispatch($userId, (string) $row->provider);
        }

        return $on->count();
    }

    public function handle(AccountSync $sync): void
    {
        if (AccountSync::isRunning($this->userId, $this->provider)) {
            return;
        }
        $r = $sync->run($this->userId, $this->provider);
        DB::table('user_integrations')->where('user_id', $this->userId)->where('provider', $this->provider)->update([
            'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);
    }
}
