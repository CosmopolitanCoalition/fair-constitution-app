<?php

namespace App\Services\Links;

use App\Services\Notifier\Notifier;
use App\Support\RealPeople;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A request that waits for a yes tells the people who decide on it, on their screen and phone.
 *
 *   request()     a person or a box asks to join the community, a household, an organization or a person
 *   connection()  another box asks to connect to this one, with the fingerprint check
 *
 * The people told are the ones who can answer: the operators for the community and for a box, the heads
 * and adults of a household, the officers of an organization, or the person. The notice opens the review
 * page. The notifier applies quiet hours and presence. It names the one who asks; the message of a
 * stranger is read on the review page only.
 *
 * A stranger can send many requests. One sender rings once a day for each place, and all senders
 * together ring at most HOURLY times an hour. Every request stays on the review page.
 */
class JoinAlerts
{
    public const OPEN = '/settings/sharing?part=links';

    public const HOURLY = 12;

    private const OPERATORS = 20;

    /** Called after a row of join_requests is written. A fault of the notice never changes the request. */
    public static function request(string $id): void
    {
        rescue(fn () => app(self::class)->tellRequest($id), null, false);
    }

    /** Called after an incoming row of node_connections is written. */
    public static function connection(string $wireId): void
    {
        rescue(fn () => app(self::class)->tellConnection($wireId), null, false);
    }

    private function tellRequest(string $id): ?string
    {
        $r = DB::table('join_requests')->where('id', $id)->first();
        if ($r === null || $r->status !== 'pending' || ! in_array($r->direction, ['incoming', 'local'], true)) {
            return null;
        }
        $place = (string) $r->target_label;
        $title = ($r->node_join ?? false) ? fn () => __('A new box asks to join: :place', ['place' => $place]) : fn () => __('Somebody asks to join: :place', ['place' => $place]);
        $sender = (string) ($r->peer_server_id ?? '').'|'.(string) ($r->requester_user_id ?? $r->requester_name);

        return $this->tell('join:'.$id, $sender.'|'.$r->kind.'|'.$r->target_id, (string) $r->kind, $r->target_id === null ? null : (string) $r->target_id, $title, (string) $r->requester_name);
    }

    private function tellConnection(string $wireId): ?string
    {
        $r = DB::table('node_connections')->where('wire_id', $wireId)->first();
        if ($r === null || $r->status !== 'pending' || $r->direction !== 'incoming') {
            return null;
        }

        return $this->tell('connect:'.$r->id, 'connect|'.$r->peer_server_id, 'community', null, fn () => __('Another box asks to connect'), (string) ($r->peer_name ?? $r->peer_server_id));
    }

    private function tell(string $key, string $sender, string $kind, ?string $targetId, \Closure $title, string $name): ?string
    {
        $people = $kind === 'community' ? $this->operators() : [];
        if (! Notifier::ready() || ($kind === 'community' && $people === [])) {
            return null;
        }
        if (! Cache::add('join-alert:'.sha1($sender), 1, now()->addDay())) {
            return null;
        }
        $hour = 'join-alert-hour:'.now()->format('YmdH');
        Cache::add($hour, 0, now()->addHours(2));
        if (Cache::increment($hour) > self::HOURLY) {
            return null;
        }
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 80);
        $body = fn () => __(':name waits for your answer. Open the request to see who asks.', ['name' => $name]);

        return app(Notifier::class)->signal('join', $kind === 'community' ? 'people' : $kind, $targetId, 2, $title, $body, $key,
            ['open' => self::OPEN, 'members' => 'officers'] + ($people === [] ? [] : ['people' => $people]));
    }

    /** @return list<string> the operators of this box: real people only */
    private function operators(): array
    {
        if (! Schema::hasColumn('users', 'is_operator')) {
            return [];
        }

        return RealPeople::query()->where('is_operator', true)->orderBy('id')->limit(self::OPERATORS)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }
}
