<?php

namespace App\Services\Notifier;

use App\Services\Notifications\AppNotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane notifier (W-0736): the words of a notifier signal on a phone.
 *
 * The outbox calls this just before it sends. The row of the record must still belong to the
 * person of the device, so a notification never carries a signal to anybody else.
 *
 * Lane notifier-join: a signal of an older caller (a timer, a message, a call, a task, a civic clock,
 * a Matrix room) carries that caller's phone notice in its route. Its words are then made by the
 * outbox for that caller's category, with every check that category makes at the moment of sending:
 * the device switch, the person's switch, and whether the timer still rings, the message still
 * stands or the person is still in the room.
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
            ->first(['d.priority', 's.title', 's.body', 's.id as signal_id']);
        if (! $row) {
            return null;
        }
        $push = $this->routedPush((string) $row->signal_id);
        // Work row W-0919: the notice opens its item, a page of this node. With none it opens the record of the notifier.
        $open = rescue(fn () => Notifier::localPath(Notifier::routeOf(DB::table('notifier_signals')->where('id', $row->signal_id)->first() ?? (object) [])['open'] ?? null), null, false);
        if ($push !== null) {
            $inner = (object) ['id' => $delivery->id ?? null, 'category' => (string) $push['category'], 'event_key' => (string) $delivery->event_key,
                'context' => json_encode(is_array($push['context'] ?? null) ? $push['context'] : [])];

            return app(AppNotificationService::class)->payload($inner, $device);
        }

        // Lane reader-language: the words of the signal in the language of the owner of the phone.
        [$title, $body] = Notifier::textOf(DB::table('notifier_signals')->where('id', $row->signal_id)->first() ?? $row, (string) $device->user_id);

        return [
            'title' => Str::limit($title, 120), 'body' => Str::limit($body, 240),
            'url' => $open ?? '/settings/notifier', 'tag' => 'wos-'.$delivery->event_key,
            'kind' => 'notifier', 'urgent' => (int) $row->priority === 1,
        ];
    }

    /** The phone notice an older caller stored on the signal, or null. */
    private function routedPush(string $signalId): ?array
    {
        $signal = DB::table('notifier_signals')->where('id', $signalId)->first();
        $push = $signal ? (Notifier::routeOf($signal)['push'] ?? null) : null;

        return is_array($push) && ($push['category'] ?? '') !== 'notifier' ? $push : null;
    }
}
