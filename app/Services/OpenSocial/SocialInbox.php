<?php

namespace App\Services\OpenSocial;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1114. What outside servers send to an open profile. The box acts on six messages only: a follow, the end
 * of a follow, a block, and the news that an account changed or was deleted. Answers, likes and every other
 * message are not kept: the box says "taken" and forgets them.
 *
 * A message counts only when it is signed by the account it names, for this box, near now, over these bytes.
 * The cheap checks come first, so a false message costs this box no call to another server.
 */
class SocialInbox
{
    private const KINDS = ['Follow', 'Undo', 'Block', 'Delete', 'Update'];

    public function __construct(private readonly RemoteAccounts $accounts, private readonly SocialSender $sender) {}

    /** Answers the status for the other server. */
    public function take(Request $r): int
    {
        $body = $r->getContent();
        if (strlen($body) > max(1, (int) config('open_social.max_kb', 256)) * 1024) {
            return 413;
        }
        $a = json_decode($body, true, 32);
        $actor = is_array($a) ? self::id($a['actor'] ?? null) : null;
        if ($actor === null || ! is_string($a['type'] ?? null) || ! RemoteAccounts::address($actor)) {
            return 400;
        }
        if (! in_array($a['type'], self::KINDS, true)) {
            return 202;
        }
        [$what, $profile] = $this->about($a, $actor);
        if ($what === null) {
            return 202;
        }
        if ($profile === null) {
            return 404;
        }
        $signature = HttpSignatures::read($r);
        if ($signature === null || RemoteAccounts::host($signature['key_id']) !== RemoteAccounts::host($actor) || ! HttpSignatures::fresh($signature, $r) || ! HttpSignatures::digestHolds($r)) {
            return 401;
        }
        $host = strtolower((string) preg_replace('#^https://#i', '', (string) $profile->base));
        $from = $this->accounts->byKey($signature['key_id'], $profile);
        if ($from !== null && ! HttpSignatures::holds($signature, $r, $host, (string) $from->public_pem)) {
            // The account may have a new key since this box read it.
            $from = Carbon::parse((string) $from->read_at)->lt(now()->subMinute()) ? $this->accounts->byKey($signature['key_id'], $profile, true) : null;
            $from = $from !== null && HttpSignatures::holds($signature, $r, $host, (string) $from->public_pem) ? $from : null;
        }
        if ($from === null || (string) $from->actor !== $actor) {
            return 401;
        }
        // The same message a second time changes nothing, also when somebody else sends it again.
        $seen = 'open-social-seen:'.hash('sha256', $body.'|'.base64_encode($signature['signature']));
        if (! Cache::add($seen, true, max(1, (int) config('open_social.clock_minutes', 60)) * 120 + 60)) {
            return 202;
        }
        try {
            match ($what) {
                'follow' => $this->follow($profile, $from, $a),
                'leave' => $this->leave((string) $profile->id, $actor),
                'gone' => $this->gone($actor),
                'changed' => $this->renew($signature['key_id'], $profile),
            };
        } catch (\Throwable $e) {
            Cache::forget($seen);
            throw $e;
        }

        return 202;
    }

    /**
     * What a message asks of this box, before anything of it is believed.
     *
     * @return array{0: ?string, 1: ?object} the act and the profile it is about
     */
    private function about(array $a, string $actor): array
    {
        $object = $a['object'] ?? null;
        if ($a['type'] === 'Follow' || $a['type'] === 'Block') {
            return [$a['type'] === 'Follow' ? 'follow' : 'leave', $this->profileAt(self::id($object))];
        }
        if ($a['type'] === 'Undo') {
            $follow = is_array($object) && ($object['type'] ?? null) === 'Follow' ? self::id($object['object'] ?? null) : null;
            $profile = $follow !== null ? $this->profileAt($follow) : null;
            if ($profile === null && is_string($object)) {
                $profile = DB::table('open_social_profiles as p')->join('open_social_followers as f', 'f.profile_id', '=', 'p.id')
                    ->where('f.actor', $actor)->where('f.follow_id', $object)->whereNull('p.ended_at')->first(['p.*']);
            }

            return [$profile !== null ? 'leave' : null, $profile];
        }
        // Delete and Update count only for the account itself, and only when it follows somebody here.
        $follows = self::id($object) === $actor ? DB::table('open_social_profiles as p')->join('open_social_followers as f', 'f.profile_id', '=', 'p.id')
            ->where('f.actor', $actor)->where('f.state', '!=', 'left')->whereNull('p.ended_at')->first(['p.*']) : null;

        return [$follows === null ? null : ($a['type'] === 'Delete' ? 'gone' : 'changed'), $follows];
    }

    /** The live profile at this address of this box. */
    private function profileAt(?string $url): ?object
    {
        if ($url === null || preg_match('#^(https://[^/]+)/ap/profiles/([0-9a-f-]{36})$#', $url, $m) !== 1 || ! Str::isUuid($m[2])) {
            return null;
        }

        return DB::table('open_social_profiles')->where('id', $m[2])->where('base', $m[1])->whereNull('ended_at')->first();
    }

    private function follow(object $profile, object $from, array $a): void
    {
        $followers = DB::table('open_social_followers')->where('profile_id', $profile->id);
        $row = (clone $followers)->where('actor', $from->actor)->first();
        $new = $row === null || $row->state === 'left';
        if ($this->blocked($profile, (string) $from->actor, $from->address) || ($new && (clone $followers)->where('state', '!=', 'left')->count() >= max(1, (int) config('open_social.max_followers', 10000)))) {
            $this->answer($profile, (string) $from->inbox, 'Reject', (string) $from->actor, self::id($a['id'] ?? null));

            return;
        }
        $state = $new ? ($profile->approve ? 'asked' : 'on') : (string) $row->state;
        $set = ['inbox' => $from->inbox, 'shared_inbox' => $from->shared_inbox, 'name' => $from->name, 'address' => $from->address, 'follow_id' => self::short(self::id($a['id'] ?? null)), 'state' => $state, 'updated_at' => now()];
        DB::table('open_social_followers')->upsert([$set + ['id' => (string) Str::uuid(), 'profile_id' => $profile->id, 'actor' => $from->actor, 'created_at' => now()]], ['profile_id', 'actor'], array_keys($set));
        if ($state === 'on') {
            $this->answer($profile, (string) $from->inbox, 'Accept', (string) $from->actor, self::id($a['id'] ?? null));
        }
    }

    /** Tells an outside account that its follow is accepted, refused or ended. */
    public function answer(object $profile, string $inbox, string $type, string $actor, ?string $followId): void
    {
        $me = $profile->base.'/ap/profiles/'.$profile->id;
        $this->sender->toOne($profile, $inbox, ['type' => $type, 'id' => $me.'#'.strtolower($type).'-'.Str::uuid(), 'to' => [$actor],
            'object' => array_filter(['id' => self::short($followId), 'type' => 'Follow', 'actor' => $actor, 'object' => $me])]);
    }

    private function leave(string $profileId, string $actor): void
    {
        DB::table('open_social_followers')->where('profile_id', $profileId)->where('actor', $actor)->update(['state' => 'left', 'updated_at' => now()]);
    }

    /** The account is deleted on its own server: nothing of it stays here. */
    private function gone(string $actor): void
    {
        DB::table('open_social_followers')->where('actor', $actor)->delete();
        DB::table(RemoteAccounts::TABLE)->where('actor', $actor)->delete();
    }

    private function renew(string $keyId, object $profile): void
    {
        $now = $this->accounts->byKey($keyId, $profile, true);
        if ($now !== null) {
            DB::table('open_social_followers')->where('actor', $now->actor)->update(['inbox' => $now->inbox, 'shared_inbox' => $now->shared_inbox, 'name' => $now->name, 'address' => $now->address, 'updated_at' => now()]);
        }
    }

    private function blocked(object $profile, string $actor, ?string $address): bool
    {
        $host = RemoteAccounts::host($actor);
        $names = array_filter([$actor, $address !== null ? mb_strtolower($address) : null]);
        // A block of a server holds for the names under it too.
        for ($h = $host; str_contains($h, '.'); $h = substr($h, strpos($h, '.') + 1)) {
            $names[] = $h;
        }

        return DB::table('open_social_blocks')->where('profile_id', $profile->id)->whereIn('value', $names)->exists();
    }

    /** The address of a thing that is given as an address or as an object with one. */
    private static function id(mixed $thing): ?string
    {
        $id = is_array($thing) ? ($thing['id'] ?? null) : $thing;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function short(?string $id): ?string
    {
        return $id !== null && strlen($id) <= RemoteAccounts::LONGEST ? $id : null;
    }
}
