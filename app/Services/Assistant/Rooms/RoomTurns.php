<?php

namespace App\Services\Assistant\Rooms;

use App\Jobs\Assistant\RoomAssistantTurnJob;
use App\Models\MatrixIdentity;
use App\Models\MatrixRoom;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\ReadContent;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\SessionScope;
use App\Services\Assistant\TurnRedactor;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Social\PrivateRoomService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1113, lane 4 - an assistant of a private room answers.
 *
 * It answers one message of one member, and only a message that names it: "@Writer ...", "Writer, ..."
 * or "..., Writer". The message of an assistant, of a guest of a call and an edit of an old message
 * start nothing, so two assistants never talk to each other.
 *
 * What the model reads: the directive of the assistant, the message, and the recent messages of this
 * room that the member who asked may read, written after the assistant came into the room. The messages
 * of a member who said no, of guests and of other assistants are left out. When the room asks every
 * member, only messages written after the yes of their writer are read. No stored conversation, memory
 * or note is opened, so there is nothing of another session to show.
 *
 * The words are read from the chat server when the answer is made. This box stores that a request was
 * made, by whom and how it ended, and none of its words.
 */
class RoomTurns
{
    /** A message older than this starts nothing: a chat server that comes back sends its old events again. */
    private const FRESH_MINUTES = 10;

    /** The recent events of the room that are looked at. */
    private const RECENT = 40;

    private const LINE = 1000;

    private const ANSWER = 4000;

    public function __construct(
        private readonly RoomAssistants $seats,
        private readonly PrivateRoomService $rooms,
        private readonly MatrixClientService $client,
        private readonly MatrixPostingGateService $posting,
        private readonly AssistantBook $book,
    ) {}

    /** One event the chat server sent. A message that names an assistant of its room is filed and goes to the queue. */
    public function matrixEvent(array $event): void
    {
        if (! $this->asks($event) || ! $this->seats->ready()) {
            return;
        }
        $at = (int) ($event['origin_server_ts'] ?? 0);
        if ($at < now()->subMinutes(self::FRESH_MINUTES)->getTimestampMs() || $at > now()->addMinutes(5)->getTimestampMs()) {
            return;
        }
        $space = $this->space((string) ($event['room_id'] ?? ''));
        $seats = $space === null ? [] : $this->seats->seats((string) $space->id);
        $seat = self::named((string) $event['content']['body'], $seats);
        $asker = $seat === null ? null : $this->person((string) $event['sender']);
        if ($asker === null || ! $this->rooms->isMember($space, $asker) || $this->saidNo($seat, $asker)) {
            // It stays silent for a member who said no: an answer in the room would tell the others.
            return;
        }
        $id = (string) Str::uuid();
        $filed = DB::transaction(function () use ($seat, $event, $asker, $id) {
            // One request at a time is counted, so ten messages at one moment do not pass the limit.
            DB::table('room_assistants')->where('id', $seat->id)->lockForUpdate()->first(['id']);
            $full = $this->seats->used((string) $seat->id) >= (int) $seat->daily_limit;

            return DB::table('room_assistant_turns')->insertOrIgnore(['id' => $id, 'room_assistant_id' => $seat->id, 'event_id' => mb_substr((string) $event['event_id'], 0, 255), 'user_id' => (string) $asker->getKey(),
                'day' => RoomAssistants::day(), 'status' => $full ? 'limit' : 'queued', 'created_at' => now(), 'updated_at' => now()]) === 0 ? null : ! $full;
        });
        if ($filed === true) {
            RoomAssistantTurnJob::dispatch($id);
        } elseif ($filed === false) {
            $this->tell($seat, (string) $event['room_id'], $asker, 'limit');
        }
    }

    /** Answers one filed request. */
    public function answer(string $turnId): void
    {
        if (DB::table('room_assistant_turns')->where('id', $turnId)->where('status', 'queued')->update(['status' => 'running', 'updated_at' => now()]) !== 1) {
            return;
        }
        $turn = DB::table('room_assistant_turns')->where('id', $turnId)->first();
        $seat = DB::table('room_assistants')->where('id', $turn->room_assistant_id)->whereNull('removed_at')->first();
        $space = $seat === null ? null : SocialSpace::query()->find($seat->space_id);
        $room = $space === null ? null : $this->rooms->roomFor($space);
        $asker = User::query()->find($turn->user_id);
        if ($room === null || $asker === null || ! $this->rooms->isMember($space, $asker) || $this->saidNo($seat, $asker)) {
            $this->close($turnId, 'refused');

            return;
        }
        $roomId = (string) $room->matrix_room_id;
        $state = $this->stateOf($seat, $space, true);
        if ($state !== 'ready') {
            $this->close($turnId, 'refused');
            $this->tell($seat, $roomId, $asker, $state);

            return;
        }
        // The chat server is asked for the message itself: who wrote it, and whether it is still there and still names the assistant.
        $event = $this->client->getEvent($roomId, (string) $turn->event_id);
        $body = (string) ($event['content']['body'] ?? '');
        if (! $this->asks($event) || (string) ($this->person((string) $event['sender'])?->getKey() ?? '') !== (string) $asker->getKey()
            || (string) (self::named($body, $this->seats->seats((string) $space->id))->id ?? '') !== (string) $seat->id) {
            $this->close($turnId, 'refused');

            return;
        }
        $a = $this->book->find((string) $seat->assistant_id);
        $scope = new SessionScope(
            assistantId: (string) $a->id, ownerKind: (string) $a->owner_kind, ownerId: (string) $a->owner_id, name: (string) $seat->name, subject: $a->subject, directive: $a->directive,
            toolGroups: AssistantBook::toolGroups($a), speaker: RoomAssistants::handle((string) $event['sender']), manages: false,
            room: (string) $seat->id, modelOf: (string) $seat->user_id, modelKey: (string) $seat->model,
        );
        $history = $this->before($event, $roomId, $space, $seat, $asker);
        $reply = ReaderLanguage::as($asker, fn () => app(AssistantService::class)->reply((string) $asker->getKey(), self::clean($body, self::ANSWER), $history,
            ['session' => $scope, 'role' => $a->directive, 'commands' => false]));

        // The model can take a minute. The assistant can be removed, or the person can leave, in that time.
        if (DB::table('room_assistants')->where('id', $seat->id)->whereNull('removed_at')->doesntExist() || ! $this->rooms->isMember($space, $asker) || $this->saidNo($seat, $asker) || $this->stateOf($seat, $space, true) !== 'ready') {
            $this->close($turnId, 'refused');

            return;
        }
        if (($reply['mode'] ?? null) !== 'model' || trim((string) ($reply['text'] ?? '')) === '') {
            // The words of the fault can name who lent the key. The room gets one plain sentence.
            $this->close($turnId, 'failed');
            $this->tell($seat, $roomId, $asker, 'failed');

            return;
        }
        $this->post($seat, $roomId, TurnRedactor::text(ReadContent::unwrapped(trim((string) $reply['text']))));
        $this->close($turnId, 'answered');
        $this->book->touch((string) $a->id);
    }

    public function close(string $turnId, string $status): void
    {
        DB::table('room_assistant_turns')->where('id', $turnId)->whereIn('status', ['queued', 'running'])->update(['status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The seat that this message names, or null. "@Name" counts at any place. The bare name counts at the
     * start with a mark after it, and at the end after a comma, because a name inside a sentence only talks
     * about the assistant. A quoted line names nobody. The first name in the message is the one that answers.
     *
     * @param  list<object>  $seats
     */
    public static function named(string $body, array $seats): ?object
    {
        $body = trim(implode("\n", array_filter(preg_split('/\R/u', $body) ?: [], fn ($l) => ! str_starts_with(ltrim($l), '>'))));
        usort($seats, fn ($a, $b) => mb_strlen((string) $b->name) <=> mb_strlen((string) $a->name));
        $best = null;
        $at = PHP_INT_MAX;
        foreach ($seats as $s) {
            $n = preg_replace('/\s+/u', '\s+', preg_quote((string) $s->name, '/'));
            foreach (['(?<![\p{L}\p{M}\p{N}_@.])@'.$n.'(?![\p{L}\p{M}\p{N}_])', '\A[¿¡\s]*'.$n.'\s*[,:;!?،؛؟、，：！？—-]', '[,،、，]\s*'.$n.'[\s.!?؟。！？]*\z'] as $p) {
                if (preg_match('/'.$p.'/iu', $body, $m, PREG_OFFSET_CAPTURE) === 1 && $m[0][1] < $at) {
                    [$best, $at] = [$s, $m[0][1]];
                }
            }
        }

        return $best;
    }

    // -- Inside ---------------------------------------------------------------------------------

    /** Is this event a new text message of a person? */
    private function asks(array $event): bool
    {
        $c = (array) ($event['content'] ?? []);

        return ($event['type'] ?? null) === 'm.room.message' && ! empty($event['event_id']) && ($c['msgtype'] ?? null) === 'm.text' && is_string($c['body'] ?? null)
            && ($c['m.relates_to']['rel_type'] ?? null) !== 'm.replace' && ! isset($c['org.statecraft.guest']) && ! isset($c['org.statecraft.assistant'])
            && is_string($event['sender'] ?? null) && ! RoomAssistants::isAssistant($event['sender']);
    }

    private function space(string $roomId): ?SocialSpace
    {
        $id = $roomId === '' ? null : MatrixRoom::query()->where('matrix_room_id', $roomId)->whereNull('tombstoned_at')->where('is_public', false)
            ->where('room_type', MatrixRoom::ROOM_USER_PRIVATE)->where('entity_type', MatrixRoom::ENTITY_SOCIAL_SPACE)->value('entity_id');
        $space = $id === null ? null : SocialSpace::query()->find($id);

        return $space !== null && $space->is_private ? $space : null;
    }

    private function person(string $mxid): ?User
    {
        $id = MatrixIdentity::query()->where('matrix_user_id', $mxid)->value('user_id');

        return $id === null ? null : User::query()->find($id);
    }

    /** Did this member say no to the assistant? Then the model never gets their words, also when they name it. */
    private function saidNo(object $seat, User $who): bool
    {
        return DB::table('room_assistant_agreements')->where('room_assistant_id', $seat->id)->where('user_id', (string) $who->getKey())->where('agreed', false)->exists();
    }

    /** The state of the seat. $running leaves the request that runs now out of the daily count. */
    private function stateOf(object $seat, SocialSpace $space, bool $running): string
    {
        $state = $this->seats->state($seat, $this->book->find((string) $seat->assistant_id), $this->rooms->people($space), $this->seats->consent((string) $space->id), $this->seats->answers([$seat])[(string) $seat->id] ?? []);

        // The limit was checked when the request was filed, and that request is in the count.
        return $running && $state === 'limit' ? 'ready' : $state;
    }

    /**
     * The recent messages before this one that the model may read, the oldest first.
     *
     * @return list<array{role: string, text: string}>
     */
    private function before(array $event, string $roomId, SocialSpace $space, object $seat, User $asker): array
    {
        $chunk = array_values(array_filter((array) (rescue(fn () => $this->client->getMessages($roomId, 'b', null, self::RECENT), [], false)['chunk'] ?? []), 'is_array'));
        $from = max((int) ($this->rooms->sinceMs($space, $asker) ?? 0), self::after($seat->created_at));
        $everyone = $this->seats->consent((string) $space->id) === RoomAssistants::EVERYONE;
        $answers = $this->seats->answers([$seat])[(string) $seat->id] ?? [];
        $writers = MatrixIdentity::query()->whereIn('matrix_user_id', array_values(array_unique(array_filter(array_column($chunk, 'sender'), 'is_string'))))->pluck('user_id', 'matrix_user_id')->all();
        $out = [];
        foreach (array_reverse($chunk) as $e) {
            $at = (int) ($e['origin_server_ts'] ?? 0);
            $body = $e['content']['body'] ?? null;
            if ($at < $from || $at > (int) ($event['origin_server_ts'] ?? 0) || ($e['event_id'] ?? null) === ($event['event_id'] ?? null) || ! is_string($body) || ($e['type'] ?? null) !== 'm.room.message') {
                continue;
            }
            if (($e['sender'] ?? null) === $seat->matrix_user_id) {
                $out[] = ['role' => 'assistant', 'text' => self::clean($body, self::LINE)];

                continue;
            }
            $answer = $answers[(string) ($writers[$e['sender'] ?? ''] ?? '')] ?? null;
            if (! $this->asks($e) || ! isset($writers[$e['sender']]) || ($answer !== null && ! $answer->agreed) || TurnRedactor::isBallot($body)
                || ($everyone && (! RoomAssistants::agrees($answer, (string) $seat->terms_hash) || $at < self::after($answer->updated_at)))) {
                continue;
            }
            $out[] = ['role' => 'user', 'text' => RoomAssistants::handle((string) $e['sender']).': '.self::clean($body, self::LINE)];
        }

        return $out;
    }

    /** The first moment that is surely later. The database keeps whole seconds, so the second itself is left out. */
    private static function after(mixed $when): int
    {
        return (Carbon::parse($when)->getTimestamp() + 1) * 1000;
    }

    /** One line with no secret in it. A line break could start a line that looks like the one of somebody else. */
    private static function clean(string $text, int $max): string
    {
        return mb_substr(ReadContent::unwrapped(TurnRedactor::isBallot($text) ? __(TurnRedactor::BALLOT) : TurnRedactor::text(Str::squish($text))), 0, $max);
    }

    /** Says once a day why the assistant does not answer. */
    private function tell(object $seat, string $roomId, User $asker, string $why): void
    {
        if (! Cache::add('room-assistant:'.$seat->id.':'.$why.':'.RoomAssistants::day(), 1, 86400)) {
            return;
        }
        $text = ReaderLanguage::as($asker, fn () => match ($why) {
            'limit' => __('I have given all my answers for today in this room. I answer again tomorrow.'),
            'waiting' => __('I answer when every member of this room has agreed. The page of the room shows what I read and who runs my model.'),
            'changed' => __('My model or my tools changed. I answer again when an admin of this room has confirmed it on the page of the room.'),
            'failed' => __('I could not answer that. Try again later.'),
            default => __('I cannot answer in this room now. The page of the room says why.'),
        });
        rescue(fn () => $this->post($seat, $roomId, $text));
    }

    private function post(object $seat, string $roomId, string $text): void
    {
        $this->posting->postAsAssistant($roomId, (string) $seat->matrix_user_id, (string) $seat->name, mb_substr($text, 0, self::ANSWER));
        if (Cache::add('room-assistant-name:'.$seat->id, 1, now()->addDays(30))) {
            rescue(fn () => $this->client->setDisplayName((string) $seat->matrix_user_id, __(':name (assistant)', ['name' => (string) $seat->name])), null, false);
        }
    }
}
