<?php

namespace App\Services\Notifier\Rules;

use App\Services\Notifier\NotifierCase;
use App\Services\Notifier\NotifierSettings;
use Illuminate\Support\Facades\DB;

/**
 * Lane notifier (W-0736), rule four: flood collapse.
 *
 * Signals to one person that share a correlation key inside the person's flood window are counted.
 * The first ones, up to the person's flood count, go as they are. Every later one is folded: it is
 * recorded as collapsed and the release pass sends ONE summary with the count when the window ends.
 * A signal with no key is never folded.
 */
class FloodRule implements NotifierRule
{
    public function __construct(private readonly NotifierSettings $settings) {}

    public function apply(NotifierCase $case): void
    {
        if ($case->key === null || $case->key === '') {
            $case->step('flood', 'no_key');

            return;
        }
        $s = $this->settings->of($case->userId);
        $since = now()->subMinutes($s['flood_window_minutes']);
        // The index on (user_id, correlation_key, created_at) bounds this count to one person and one key.
        $earlier = DB::table('notifier_deliveries')->where('user_id', $case->userId)->where('correlation_key', $case->key)
            ->where('created_at', '>=', $since)->where('channel', '!=', 'summary')->distinct()->count('signal_id');
        if ($earlier < $s['flood_count']) {
            $case->step('flood', 'pass '.($earlier + 1).' of '.$s['flood_count']);

            return;
        }
        $case->collapsed = true;
        $case->step('flood', 'collapsed after '.$earlier);
    }
}
