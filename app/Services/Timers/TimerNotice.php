<?php

namespace App\Services\Timers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane timers (W-0623): the words of the notification of a ringing timer, made at the moment it
 * is sent. It is sent only while the timer still rings and still belongs to the person whose
 * device gets it. The outbox row holds the timer id and the ring number only.
 */
class TimerNotice
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public function payload(object $delivery, object $device, array $context): ?array
    {
        $id = (string) ($context['timer_id'] ?? '');
        if (! Str::isUuid($id) || ! Schema::hasTable('person_timers')) {
            return null;
        }
        $t = DB::table('person_timers')->where('id', $id)->where('user_id', $device->user_id)->where('status', 'ringing')->first();
        if ($t === null) {
            return null;
        }
        $name = trim((string) $t->name);
        $title = $t->kind === 'alarm' ? __('Alarm') : __('Timer done');
        $body = $name !== '' ? Str::limit($name, 80) : ($t->kind === 'alarm' ? __('Your alarm is ringing.') : __('Your :length timer is done.', ['length' => TimerWords::label((int) $t->duration_seconds)]));

        // Each ring has its own tag, so the phone alerts again for each ring.
        return ['title' => $title, 'body' => $body, 'url' => '/workspace/timers', 'tag' => 'wos-timer-'.$t->id.'-'.(int) ($context['ring'] ?? 1), 'kind' => 'reminder'];
    }
}
