<?php

namespace App\Console\Commands;

use App\Services\Integrations\AccountSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Copies calendar and contacts for every connected Microsoft or Google account. One account at a time, each committed on its own. */
class AccountsSyncCommand extends Command
{
    protected $signature = 'accounts:sync {--user= : Only this person id}';

    protected $description = 'Copy calendar and contacts from connected Microsoft and Google accounts.';

    public function handle(AccountSync $sync): int
    {
        $started = microtime(true);
        $done = 0;
        $failed = 0;
        DB::table('user_integrations')->where('enabled', true)
            // A further account of a service has the key "service.slot".
            ->where(fn ($q) => $q->whereIn('provider', AccountSync::PROVIDERS)->orWhere(fn ($w) => collect(AccountSync::PROVIDERS)->each(fn ($p) => $w->orWhere('provider', 'like', $p.'.%'))))
            ->when($this->option('user'), fn ($q, $user) => $q->where('user_id', $user))
            ->orderBy('id')->select(['id', 'user_id', 'provider', 'config'])->chunkById(50, function ($rows) use ($sync, &$done, &$failed, $started) {
                foreach ($rows as $row) {
                    if (empty((json_decode((string) $row->config, true) ?: [])['_token_id'])) {
                        continue;
                    }
                    $r = $sync->run((string) $row->user_id, (string) $row->provider);
                    DB::table('user_integrations')->where('id', $row->id)->update([
                        'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
                    ]);
                    $r['ok'] ? $done++ : $failed++;
                    $this->line(sprintf('%s %s: %s (%.1fs elapsed)', $row->provider, $r['ok'] ? 'ok' : 'failed', $r['message'], microtime(true) - $started));
                }
            });
        $this->info("Accounts copied: $done. Failed: $failed.");

        return self::SUCCESS;
    }
}
