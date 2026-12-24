<?php

namespace App\Services\Outside;

use App\Models\User;
use App\Services\Messages\ThreadSource;
use Illuminate\Support\Carbon;

/**
 * Phone and email threads with people who have no node, in the one list of conversations
 * (W-0547). A row opens the thread inside the messages page. Reads the person's own threads only.
 */
class OutsideThreadSource implements ThreadSource
{
    public function threads(User $for, int $limit): array
    {
        return OutsideThreads::for($for, max(1, min($limit, 100)))->map(function (array $t) {
            $at = 0;
            if ($t['last_at']) {
                try {
                    $at = (int) Carbon::parse($t['last_at'])->getTimestampMs();
                } catch (\Throwable) {
                    $at = 0;
                }
            }

            return [
                'key' => 'outside:'.$t['id'],
                'channel' => $t['kind'] === 'telephone' ? __('Phone') : __('Email'),
                'kind' => $t['kind'],
                'title' => (string) ($t['name'] ?: $t['address']),
                'preview' => $t['last_preview'],
                'at_ms' => $at,
                'unread' => (int) $t['unread'],
                'href' => OutsideNotice::path($t['id']),
            ];
        })->values()->all();
    }
}
