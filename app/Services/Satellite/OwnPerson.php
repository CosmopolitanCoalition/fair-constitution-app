<?php

namespace App\Services\Satellite;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\FirstStart\OwnerAccount;
use App\Services\Links\JoinLinks;
use App\Services\Node\RemoteRead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The same person on a new box of the home (order of 2026-12-30).
 *
 * The owner approves the link of a new box and says "This is my own box" (mark). The first start of the new box,
 * which has no account yet, asks its trusted boxes who that is (find) and shows "Go on as <name>". One press makes
 * the account there with the same name and address (OwnerAccount), and asks for the own-box link (OwnBox::ask). This
 * box accepts that one request at once (accept), because its owner said so already. Calendar, tasks, media, voice
 * and the memory of the assistant follow through that link.
 *
 * Rules
 *   - Only a box whose link the owner marked gets an answer. A box of a friend is linked with no mark.
 *   - The mark works one time, and only for the person who set it.
 *   - No password, key or token crosses. The new box signs the person in by its own way (pair).
 *   - The question is a signed message between trusted boxes, and the answer is signed too (RemoteRead).
 */
class OwnPerson
{
    public const PATH = '/api/federation/own-person';

    public const WHAT = 'own_person';

    private const FIELDS = ['name' => 255, 'email' => 255, 'locale' => 20, 'timezone' => 60, 'box' => 160, 'household' => 160, 'household_id' => 36, 'place' => 60, 'place_id' => 36];

    private const BOXES = 4;

    private const SECONDS = 5;

    public function __construct(private readonly FederationClient $client, private readonly RemoteRead $remote) {}

    public static function ready(): bool
    {
        return OwnBox::ready() && rescue(fn () => Schema::hasColumn('node_connections', 'own_user_id'), false, false);
    }

    // ── The box that has the person ──────────────────────────────────────────────────────────

    /** The owner says that the box of this link is their own. */
    public function mark(User $by, string $connectionId): bool
    {
        return self::ready() && DB::table('node_connections')->where('id', $connectionId)->whereIn('status', ['pending', 'approved'])
            ->whereNull('own_used_at')->update(['own_user_id' => (string) $by->id, 'updated_at' => now()]) === 1;
    }

    public function unmark(string $connectionId): void
    {
        DB::table('node_connections')->where('id', $connectionId)->whereNull('own_used_at')->update(['own_user_id' => null]);
    }

    /** The answer for the box that asks, or null when its link has no open mark. */
    public function serve(string $serverId): ?array
    {
        $user = $this->markedUser($serverId);
        if ($user === null) {
            return null;
        }

        // The town of the home, for a new box that stands in the same home. No address and no position is kept anywhere.
        $place = Schema::hasTable('person_places') ? DB::table('person_places')->where('user_id', (string) $user->id)->where('is_home', true)->first(['label', 'jurisdiction_id']) : null;

        return ['name' => (string) (($user->display_name ?? null) ?: $user->name), 'email' => (string) $user->email,
            'locale' => (string) ($user->locale ?? ''), 'timezone' => (string) ($user->timezone ?? ''),
            'box' => app(JoinLinks::class)->thisNodeName(), 'household' => (string) (app(OwnBox::class)->householdOf((string) $user->id) ?? ''),
            'household_id' => (string) (app(OwnBox::class)->householdRow((string) $user->id)->id ?? ''),
            'place' => (string) ($place->label ?? ''), 'place_id' => (string) ($place->jurisdiction_id ?? '')];
    }

    /** A request for an own box came from a box with an open mark: the owner said yes before, so it is accepted now. */
    public function accept(string $requestId): bool
    {
        $row = self::ready() ? DB::table('join_requests')->where('id', $requestId)->first() : null;
        if ($row === null || $row->status !== 'pending' || empty($row->own_box) || $row->direction !== 'incoming') {
            return false;
        }
        $user = $this->markedUser((string) $row->peer_server_id);
        if ($user === null || (string) $row->target_id !== (string) $user->id) {
            return false;
        }
        // One time: the update names the open mark, so two requests at one moment take it once.
        if ($this->marks((string) $row->peer_server_id)->update(['own_used_at' => now()]) < 1) {
            return false;
        }
        if (! app(JoinLinks::class)->acceptBySetting($requestId, $user, __('You said that this is your own box when you approved the link.'), true)) {
            return false;
        }
        app(OwnBox::class)->afterApproval($user, $row);

        return true;
    }

    private function marks(string $serverId)
    {
        return DB::table('node_connections')->where('peer_server_id', strtolower($serverId))->where('status', 'approved')
            ->whereNotNull('own_user_id')->whereNull('own_used_at');
    }

    private function markedUser(string $serverId): ?User
    {
        if (! self::ready() || ! Str::isUuid($serverId)) {
            return null;
        }
        $id = $this->marks($serverId)->orderByDesc('decided_at')->value('own_user_id');

        return $id !== null ? User::query()->find($id) : null;
    }

    // ── The new box ──────────────────────────────────────────────────────────────────────────

    /**
     * The person a trusted box offers, while this box has no account.
     *
     * @return array{peer_id: string, name: string, email: string, locale: string, timezone: string, box: string, household: string, household_id: string, place: string, place_id: string}|null
     */
    public function find(): ?array
    {
        if (! self::ready() || ! OwnerAccount::open()) {
            return null;
        }
        $peers = rescue(fn () => FederationPeer::query()->whereNotNull('url')->whereNotNull('public_key')->orderBy('created_at')->limit(50)->get()
            ->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '')->take(self::BOXES), collect(), false);
        foreach ($peers as $peer) {
            $nonce = Str::random(32);
            try {
                $answer = $this->client->post((string) $peer->url, self::PATH, ['nonce' => $nonce], self::SECONDS);
                if (! $answer->successful()) {
                    continue;
                }
                $data = $this->remote->open($answer->json(), (string) $peer->server_id, (string) $peer->public_key, self::WHAT, null, $nonce)['data'];
            } catch (\Throwable) {
                continue;
            }
            if ($data !== null && $data !== []) {
                return ['peer_id' => (string) $peer->id] + $data;
            }
        }

        return null;
    }

    /** The answer of another box, checked: plain texts of a known length, and a real address. */
    public static function clean(array $data): array
    {
        $out = [];
        foreach (self::FIELDS as $k => $max) {
            $v = $data[$k] ?? '';
            $out[$k] = is_string($v) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? ''), 0, $max) : '';
        }

        foreach (['household_id', 'place_id'] as $k) {
            $out[$k] = Str::isUuid($out[$k]) ? strtolower($out[$k]) : '';
        }

        return $out['name'] !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) !== false ? $out : [];
    }
}
