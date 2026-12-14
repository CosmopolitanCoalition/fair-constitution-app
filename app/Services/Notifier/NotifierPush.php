<?php

namespace App\Services\Notifier;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane notifier (W-0736): the words of a notifier signal on a phone.
 *
 * The outbox calls this just before it sends. The row of the record must still belong to the
 * person of the device, so a notification never carries a signal to anybody else.
 */
class NotifierPush
{
    /** @return array<string, mixed>|null */
    public function payload(object $delivery, object $device, array $context): ?array
    {
        $id = (string) ($context['delivery_id'] ?? '');
        if (! Str::isUuid($id) || ! Notifier::ready()) {
            return null;
        }
        $row = DB::table('notifier_deliveries as d')->join('notifier_signals as s', 's.id', '=', 'd.signal_id')
            ->where('d.id', $id)->where('d.user_id', $device->user_id)->where('d.channel', 'push')
            ->first(['d.priority', 's.title', 's.body']);
        if (! $row) {
            return null;
        }

        return [
            'title' => Str::limit((string) $row->title, 120), 'body' => Str::limit((string) ($row->body ?? ''), 240),
            'url' => '/settings/notifier', 'tag' => 'wos-'.$delivery->event_key,
            'kind' => 'notifier', 'urgent' => (int) $row->priority === 1,
        ];
    }
}
