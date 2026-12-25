<?php

namespace App\Services\Devices;

use App\Models\Election;
use App\Models\User;
use App\Services\Messages\MessagePrivacy;
use App\Services\RoleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0926: the glance cards of the car home. Three facts a driver reads in one look, or
 * hears: the next event (with a navigation link that opens its place), the count of unread
 * messages, and the next civic deadline.
 *
 * Every read is by the person's own id, or by the short list of places the person lives in, and
 * every read has a limit on its rows. Nothing is stored. A read that fails gives the empty value,
 * so the car home still opens. The civic part reads public facts only: the phase of an election
 * and the time it closes. It never reads a ballot.
 */
class CarGlance
{
    /** The most places read for one person, and the most conversations counted. */
    private const PLACE_CAP = 16;

    private const THREAD_CAP = 200;

    /** The election phases in which a resident acts, and the column that holds the time each one closes. */
    private const CLOSES = [Election::STATUS_APPROVAL_OPEN => 'finalist_cutoff_at', Election::STATUS_RANKED_OPEN => 'ranked_closes_at'];

    public function __construct(private readonly RoleService $roles) {}

    /**
     * @return array{
     *   event: ?array{title: string, starts_at: string, all_day: bool, place: ?string, navigation_url: ?string},
     *   unread: array{total: int, messages: int, texts: int, mail: int},
     *   deadline: ?array{kind: string, place: string, at: string, href: string}
     * }
     */
    public function for(User $user): array
    {
        $uid = (string) $user->getKey();

        return ['event' => $this->part(fn () => $this->event($uid), null), 'unread' => $this->unread($uid), 'deadline' => $this->part(fn () => $this->deadline($user), null)];
    }

    /** The next event of the person that has not ended. */
    private function event(string $uid): ?array
    {
        $row = DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->where('ends_at', '>=', now())->orderBy('starts_at')->limit(1)->first(['title', 'starts_at', 'all_day', 'location']);
        if ($row === null) {
            return null;
        }
        $place = trim((string) ($row->location ?? ''));

        return [
            'title' => (string) $row->title, 'starts_at' => Carbon::parse($row->starts_at)->toIso8601String(), 'all_day' => (bool) $row->all_day,
            'place' => $place !== '' ? $place : null, 'navigation_url' => $place !== '' ? DeviceDisplay::carPlaceUrl($place) : null,
        ];
    }

    /** Unread messages: the messages on this node, the texts from outside, and the mail. */
    private function unread(string $uid): array
    {
        $messages = (int) $this->part(fn () => DB::table('dm_members as m')->join('dm_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('m.user_id', $uid)->whereNull('m.left_at')->whereNull('m.muted_at')->where('c.mode', '!=', MessagePrivacy::MATRIX)
            ->orderByDesc('c.last_activity_ms')->limit(self::THREAD_CAP)->get(['c.last_seq', 'm.last_read_seq'])
            ->sum(fn ($r) => max(0, (int) $r->last_seq - (int) $r->last_read_seq)), 0);
        $texts = (int) $this->part(fn () => DB::table('outside_threads')->where('user_id', $uid)->where('unread', '>', 0)
            ->orderByDesc('last_at')->limit(self::THREAD_CAP)->pluck('unread')->sum(), 0);
        // W-1118: the chats of WhatsApp, Signal, Telegram and Discord count as texts from outside. A muted chat does not count.
        $texts += (int) $this->part(fn () => \Illuminate\Support\Facades\Schema::hasTable('bridge_chats') ? DB::table('bridge_chats')->where('user_id', $uid)->where('unread', '>', 0)->whereNull('muted_at')
            ->orderByDesc('last_ms')->limit(self::THREAD_CAP)->pluck('unread')->sum() : 0, 0);
        $mail = (int) $this->part(fn () => DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->where('is_read', false)->count(), 0);

        return ['total' => $messages + $texts + $mail, 'messages' => $messages, 'texts' => $texts, 'mail' => $mail];
    }

    /** The election of the person's places that closes first, among those open for the resident now. */
    private function deadline(User $user): ?array
    {
        $places = array_slice($this->roles->associationsFor($user), -self::PLACE_CAP);
        if ($places === []) {
            return null;
        }
        $names = array_column($places, 'name', 'id');
        $best = null;
        foreach (self::CLOSES as $status => $column) {
            $row = DB::table('elections')->whereIn('jurisdiction_id', array_keys($names))->where('status', $status)->whereNull('deleted_at')
                ->whereNotNull($column)->where($column, '>=', now())->orderBy($column)->limit(1)->first(['id', 'jurisdiction_id', $column.' as closes_at']);
            if ($row !== null) {
                $at = Carbon::parse($row->closes_at);
                if ($best === null || $at->lt($best['when'])) {
                    $best = ['when' => $at, 'kind' => $status === Election::STATUS_APPROVAL_OPEN ? 'approval' : 'ranked',
                        'place' => (string) ($names[(string) $row->jurisdiction_id] ?? ''), 'href' => '/elections/'.$row->id];
                }
            }
        }

        return $best === null ? null : ['kind' => $best['kind'], 'place' => $best['place'], 'at' => $best['when']->toIso8601String(), 'href' => $best['href']];
    }

    /** One read. A read that fails gives the empty value, and the page still opens. */
    private function part(callable $read, mixed $empty): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }
}
