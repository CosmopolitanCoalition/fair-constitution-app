<?php

namespace App\Services\Outside;

use App\Services\Credentials\CredentialAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the page People outside the mesh shows about a person's Twilio numbers (W-0622): each
 * number with its devices, rules, phone assistant and the addresses to paste into Twilio, the recent incoming
 * calls, and the credentials the person may choose. No secret is in it. A cost is not in it:
 * Twilio shows the cost in the account.
 */
class TwilioNumbers
{
    public function __construct(
        private readonly TelephoneRoutes $routes,
        private readonly TwilioChannel $twilio,
        private readonly CredentialAccess $access,
        private readonly PhoneAttendant $attendant,
    ) {}

    /** @return array<string, mixed> */
    public function view(string $uid): array
    {
        if (! Schema::hasTable('outside_channels')) {
            return ['numbers' => [], 'calls' => [], 'credentials' => [], 'actions' => TelephoneRoutes::ACTIONS];
        }
        $rows = DB::table('outside_channels')->where('user_id', $uid)->where('kind', 'telephone')->orderBy('created_at')->limit(10)->get()
            ->filter(fn ($c) => TwilioChannel::is($c))->values();
        $names = $rows->isEmpty() ? collect() : DB::table('user_secrets')->whereIn('id', $rows->pluck('secret_id')->filter()->all())->pluck('name', 'id');
        $numbers = $rows->map(function ($c) use ($names) {
            $cfg = TwilioChannel::config($c);

            return [
                'id' => (string) $c->id, 'label' => (string) $c->label, 'number' => $cfg['from_number'], 'enabled' => (bool) $c->enabled,
                // The Account SID is not a secret. Only its end is shown, so a shared screen shows little.
                'account' => $cfg['account_sid'] !== '' ? 'AC…'.substr($cfg['account_sid'], -4) : '',
                'ring' => $cfg['ring'], 'greeting' => $cfg['greeting'],
                'secret_id' => $c->secret_id, 'credential' => $c->secret_id ? ($names[$c->secret_id] ?? null) : null,
                'ready' => $this->twilio->describe($c)['ready'],
                'reachable' => TwilioChannel::reachable($c),
                'hooks' => $c->hook_token ? [
                    'sms' => TwilioChannel::hook($c, 'sms'), 'voice' => TwilioChannel::hook($c, 'voice'), 'status' => TwilioChannel::hook($c, 'call-status'),
                ] : null,
                'rules' => $this->routes->list($c),
                // The phone assistant of the number: how it speaks, what a caller may ask for and its limits.
                'assistant' => $this->attendant->view($c),
            ];
        })->values()->all();
        $calls = Schema::hasTable('telephone_calls')
            ? DB::table('telephone_calls')->where('user_id', $uid)->orderByDesc('created_at')->limit(50)
                ->get(['id', 'channel_id', 'thread_id', 'remote', 'route_action', 'status', 'duration_seconds', 'recording_path', 'recording_seconds', 'created_at'])
            : collect();
        // What the phone assistant kept of the calls it answered: the summary, the message and how each call ended.
        $kept = collect($this->attendant->calls($uid))->keyBy('call_id');
        $who = $calls->isEmpty() ? collect() : DB::table('outside_threads')->where('user_id', $uid)->whereIn('id', $calls->pluck('thread_id')->filter()->unique()->values()->all())->pluck('name', 'id');

        return [
            'numbers' => $numbers,
            'calls' => $calls->map(fn ($k) => [
                'id' => (string) $k->id, 'number_id' => (string) $k->channel_id, 'thread_id' => $k->thread_id, 'remote' => $k->remote,
                'name' => $k->thread_id ? ($who[$k->thread_id] ?? null) : null, 'route' => $k->route_action, 'status' => (string) $k->status,
                'duration' => $k->duration_seconds, 'voicemail' => (bool) $k->recording_path, 'voicemail_seconds' => $k->recording_seconds, 'at' => $k->created_at,
                'assistant' => $kept[(string) $k->id] ?? null,
            ])->values()->all(),
            'credentials' => $this->access->usableBy($uid)->map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'owner' => $c['owner_label']])->values()->all(),
            'actions' => TelephoneRoutes::ACTIONS,
            // W-1118: can a caller join a call of this box by telephone? The page says what is missing.
            'room_ready' => \App\Services\Rooms\PhoneRooms::ready(),
        ];
    }
}
