<?php

namespace App\Services\Devices;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane pair-surfaces (W-0532). The channels that reach a person's assistant, with their state.
 *
 * Every channel that reaches the assistant ends in the same place: AssistantService, acting as the
 * person who owns the key, and every tool call there passes AssistantAccess. So a voice satellite,
 * a screen, a message sent through the intake address and the drawer reach the same tools under
 * the same permissions of the person. An Alexa skill holds a key of its person (scope
 * assistant:alexa) and reaches the same door as a room microphone (SpokenDoor). A telephone or email
 * channel brings texts and mail into the person's inbox, and the assistant reads that inbox with the
 * person's own permissions. A telephone number whose owner made the rule "the assistant answers my
 * own call" also reaches the assistant by voice (TwilioVoice): the row then says so.
 *
 * This class reads state only. It changes nothing.
 */
class AssistantChannels
{
    /** The most keys of one person read for this list. */
    private const KEY_LIMIT = 200;

    /**
     * One row for each channel.
     *
     * @return list<array{id: string, state: string, count: int, last_used_at: mixed, reaches: string, path: string}>
     */
    public function rows(string $userId): array
    {
        $devices = Schema::hasTable('device_pairings')
            ? DB::table('device_pairings')->where('user_id', $userId)->where('status', 'paired')->limit(self::KEY_LIMIT)->get(['allowed', 'api_key_id'])
            : collect();
        $keys = Schema::hasTable('api_keys')
            ? DB::table('api_keys')->where('user_id', $userId)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByDesc('created_at')->limit(self::KEY_LIMIT)->get(['id', 'scopes', 'last_used_at'])->keyBy('id')
            : collect();
        $deviceKeys = $devices->pluck('api_key_id')->filter()->map(fn ($v) => (string) $v)->all();

        $voice = $devices->filter(fn ($d) => in_array($d->allowed, ['voice', 'both'], true) && isset($keys[(string) $d->api_key_id]));
        $screens = $devices->filter(fn ($d) => in_array($d->allowed, ['display', 'both'], true) && isset($keys[(string) $d->api_key_id]));
        // The intake address: a hand-made key with the assistant chat scope. A device key is not one.
        $intake = $keys->filter(fn ($k) => ! in_array((string) $k->id, $deviceKeys, true)
            && in_array('assistant:chat', json_decode((string) $k->scopes, true) ?: [], true));
        $alexa = $keys->filter(fn ($k) => ! in_array((string) $k->id, $deviceKeys, true)
            && in_array('assistant:alexa', json_decode((string) $k->scopes, true) ?: [], true));

        $lastOf = function ($ids) use ($keys) {
            $times = collect($ids)->map(fn ($id) => $keys[(string) $id]->last_used_at ?? null)->filter()->sort()->values();

            return $times->last();
        };

        $rows = [
            self::row('voice', $voice->count(), $lastOf($voice->pluck('api_key_id')), 'assistant', '/api/v1/assistant/voice'),
            self::row('screen', $screens->count(), $lastOf($screens->pluck('api_key_id')), 'assistant', '/pair'),
            self::row('message', $intake->count(), $lastOf($intake->keys()), 'assistant', '/api/v1/conversations'),
            self::row('alexa', $alexa->count(), $lastOf($alexa->keys()), 'assistant', '/api/v1/assistant/alexa'),
        ];
        foreach (['telephone' => 'phone', 'email' => 'email'] as $kind => $id) {
            [$count, $on] = $this->outside($userId, $kind);
            $row = self::row($id, $count, null, 'inbox', '/workspace/texts');
            if ($count > 0 && $on === 0) {
                $row['state'] = 'off';
            }
            if ($id === 'phone' && $on > 0 && $this->answersCalls($userId)) {
                $row['reaches'] = 'assistant';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array{0: int, 1: int} how many channels of this kind the person set up, and how many are on */
    private function outside(string $userId, string $kind): array
    {
        if (! Schema::hasTable('outside_channels')) {
            return [0, 0];
        }
        $rows = DB::table('outside_channels')->where('user_id', $userId)->where('kind', $kind)->limit(50)->get(['enabled']);

        return [$rows->count(), $rows->filter(fn ($r) => (bool) $r->enabled)->count()];
    }

    /** True when one switched-on rule of the person lets the assistant answer their own call. */
    private function answersCalls(string $userId): bool
    {
        return Schema::hasTable('telephone_routes')
            && DB::table('telephone_routes')->where('user_id', $userId)->where('action', 'assistant')->where('enabled', true)->exists();
    }

    /** @return array{id: string, state: string, count: int, last_used_at: mixed, reaches: string, path: string} */
    private static function row(string $id, int $count, mixed $last, string $reaches, string $path): array
    {
        return ['id' => $id, 'state' => $count > 0 ? 'on' : 'none', 'count' => $count, 'last_used_at' => $last, 'reaches' => $reaches, 'path' => $path];
    }
}
