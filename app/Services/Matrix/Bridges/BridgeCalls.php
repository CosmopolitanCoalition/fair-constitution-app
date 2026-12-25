<?php

namespace App\Services\Matrix\Bridges;

use App\Models\Invite;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Node\BoxAddress;
use App\Services\Rooms\GuestCalls;
use App\Services\Rooms\PhoneRooms;
use App\Services\Social\PrivateRoomService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - a group call with the people of a bridged chat. The person presses Call this chat, reads the message
 * and presses Send. Then a guest link to a private call room of the person goes into the chat. Whoever opens
 * the link speaks in the browser, with no account and no app, after the person lets them in.
 *
 * Nothing is made before Send. One chat has one room, so the second call finds the same room. A link works for
 * the day of the call. Ending a link always works, also when the call server or the bridge is down.
 */
class BridgeCalls
{
    public const TABLE = 'bridge_calls';

    /** The longest text a person writes before the link. */
    public const MAX_TEXT = 1000;

    public function __construct(private readonly BridgeChats $chats, private readonly BridgeSender $sender, private readonly GuestCalls $guests,
        private readonly PrivateRoomService $rooms, private readonly PhoneRooms $phones) {}

    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && GuestCalls::available();
    }

    /**
     * What the page of a chat shows: may a call start, how far the link reaches, and the call that is open.
     *
     * reach   any (people outside open it) | home (only in the home network) | none (this computer only)
     *
     * @return array{on: bool, reach: string, secure: bool, number: ?string, live: array{path: string, link: string, until: ?string}|null}
     */
    public function state(string $uid, string $chatId, ?Request $request = null): array
    {
        $on = $this->ready() && (string) config('matrix.livekit.api_key') !== '' && $this->chats->mine($uid, $chatId) !== null;
        $live = $on ? $this->live($uid, $chatId) : null;

        return ['on' => $on, 'reach' => self::reach($request), 'secure' => str_starts_with(BoxAddress::base($request), 'https://'),
            'number' => $on ? ($this->phones->numberOf($uid)['number'] ?? null) : null,
            'live' => $live === null ? null : ['path' => $live['space']->shortPath().'?guests=1', 'link' => BoxAddress::link('/i/'.$live['invite']->handle, $request), 'until' => $live['invite']->expires_at?->toIso8601String()]];
    }

    /**
     * Posts a link to a call in the chat, after the person pressed Send. $key is an id for one press: a second press
     * with it posts nothing again. With a call that is open its link is posted again. Returns a sentence when it cannot, else null.
     */
    public function open(User $user, string $chatId, ?string $text = null, ?string $key = null, ?Request $request = null): ?string
    {
        $uid = (string) $user->id;
        $chat = $this->chats->mine($uid, $chatId);
        if ($chat === null) {
            return __('That chat was not found.');
        }
        if ($chat->left_at !== null) {
            return __('You are no longer in this chat, so nothing can be sent.');
        }
        if (! $this->ready() || (string) config('matrix.livekit.api_key') === '') {
            return __('Calls are not set up on this box.');
        }
        if (self::reach($request) === 'none') {
            return __('This box has no address that other people can open. The owner of the box can add one on the page Reach this box.');
        }
        $text = trim((string) $text);
        if (mb_strlen($text) > self::MAX_TEXT) {
            return __('That message is too long.');
        }
        $key = $key !== null && Str::isUuid($key) ? strtolower($key) : (string) Str::uuid();

        return Cache::lock('bridge-call:'.$chatId, 60)->block(20, function () use ($user, $uid, $chatId, $chat, $text, $key, $request) {
            if (DB::table('bridge_messages')->where('id', $key)->exists()) {
                return null;
            }
            $live = $this->live($uid, $chatId);
            $invite = $live['invite'] ?? null;
            if ($invite === null) {
                $space = $this->room($user, $chat);
                if (is_string($space)) {
                    return $space;
                }
                try {
                    [, $invite] = $this->guests->mintLink($user, 'private', (string) $space->id, 'call', true);
                } catch (\InvalidArgumentException $e) {
                    return $e->getMessage();
                }
                DB::table(self::TABLE)->insert(['id' => $key, 'chat_id' => $chatId, 'user_id' => $uid, 'space_id' => (string) $space->id, 'invite_id' => (string) $invite->getKey(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $lines = [$text !== '' ? $text : self::words(), BoxAddress::link('/i/'.$invite->handle, $request)];
            $phone = $this->phones->line($user, $invite);
            $no = $this->sender->send($uid, $chatId, implode("\n", array_filter([...$lines, $phone])), null, null, $key);
            if ($no !== null && $live === null) {
                // Nobody got the link, so it does not stay open.
                $this->guests->cancelLink($user, $invite);
                DB::table(self::TABLE)->where('id', $key)->delete();
            }

            return $no;
        });
    }

    /** Ends the link of a call. The guests of the link leave. True when there was one. */
    public function end(User $user, string $chatId): bool
    {
        $live = Schema::hasTable(self::TABLE) ? $this->live((string) $user->id, $chatId) : null;
        if ($live === null) {
            return false;
        }
        $this->guests->cancelLink($user, $live['invite']);

        return true;
    }

    /** The words before the link when the person writes no own ones. */
    public static function words(): string
    {
        return __('Come to my call. Open this link. You need no account and no app.');
    }

    /** @return array{invite: Invite, space: SocialSpace}|null the call of this chat whose link still works */
    private function live(string $uid, string $chatId): ?array
    {
        $row = DB::table(self::TABLE)->where('chat_id', $chatId)->where('user_id', $uid)->orderByDesc('created_at')->first(['space_id', 'invite_id']);
        $invite = $row === null ? null : Invite::query()->find($row->invite_id);
        $space = $invite === null || ! $invite->isLive() ? null : SocialSpace::query()->find($row->space_id);

        return $space === null || $space->status !== SocialSpace::STATUS_OPEN ? null : ['invite' => $invite, 'space' => $space];
    }

    /** The call room of this chat: the one of before, or a new private room of the person. A sentence when there is none. */
    private function room(User $user, object $chat): SocialSpace|string
    {
        $old = DB::table(self::TABLE)->where('chat_id', $chat->id)->where('user_id', $user->id)->orderByDesc('created_at')->value('space_id');
        $space = $old === null ? null : SocialSpace::query()->whereKey($old)->where('is_private', true)->where('status', SocialSpace::STATUS_OPEN)->where('owner_user_id', $user->id)->first();
        try {
            $space ??= $this->rooms->create($user, __('Call with :name', ['name' => $this->chats->title($chat)]));
            if ($this->rooms->ensureRoom($space) !== null) {
                return $space;
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return __('The call room could not be made. The chat server of this box does not answer. Try again in a minute.');
    }

    private static function reach(?Request $request): string
    {
        if (BoxAddress::source($request) === 'localhost') {
            return 'none';
        }
        $host = strtolower(trim((string) parse_url(BoxAddress::base($request), PHP_URL_HOST), '[]'));
        $home = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            : ! str_contains($host, '.') || Str::endsWith($host, ['.local', '.lan', '.home.arpa', '.internal']);

        return $home ? 'home' : 'any';
    }
}
