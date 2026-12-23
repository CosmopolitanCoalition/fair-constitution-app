<?php

namespace App\Services\NodeMail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0501, W-0683: removes old rows of the mail records, in small committed steps.
 *
 *   node_mail_log                 rows older than nodemail.log_days
 *   account_reset_requests        rows older than nodemail.request_days. The limits count one hour only.
 *   account_mail_confirmations    links that are used or ended, older than nodemail.request_days
 *
 * One run removes at most STEPS steps of a table. A longer list takes more than one night.
 */
class MailUpkeep
{
    private const STEP = 1000;

    private const STEPS = 200;

    /** @return array<string, int> the rows removed, by table */
    public function run(): array
    {
        $log = now()->subDays(max(1, (int) config('nodemail.log_days', 90)));
        $asked = now()->subDays(max(1, (int) config('nodemail.request_days', 7)));

        return [
            'node_mail_log' => $this->clear('node_mail_log', fn ($q) => $q->where('created_at', '<', $log)),
            'account_reset_requests' => $this->clear('account_reset_requests', fn ($q) => $q->where('created_at', '<', $asked)),
            'account_mail_confirmations' => $this->clear('account_mail_confirmations', fn ($q) => $q->where('expires_at', '<', $asked)),
        ];
    }

    private function clear(string $table, \Closure $old): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }
        $n = 0;
        for ($i = 0; $i < self::STEPS; $i++) {
            $ids = $old(DB::table($table))->limit(self::STEP)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $n += DB::table($table)->whereIn('id', $ids)->delete();
        }

        return $n;
    }
}
