<?php

namespace App\Services\Assistant\Rooms;

use App\Models\MatrixIdentity;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Assistant\Sessions\AssistantBook;
use App\Services\Assistant\Sessions\AssistantRights;
use App\Services\Assistant\Sessions\SessionScope;
use App\Services\Assistant\Sessions\SharedSessions;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Social\PrivateRoomService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1113, lane 4 - the assistants of a private room.
 *
 * Operator ruling 2: "Yes, with disclosure. The room shows who runs the model and under which
 * arrangement. The entity or entities that admin the group decide; the setting can require every
 * member." So an admin of the room adds an assistant that the admin manages, every member reads the
 * terms, and the room can wait for the yes of every member.
 *
 * A member can also say no while the admins decide. The assistant then never reads what that member
 * writes. Under "every member" one no keeps the assistant silent.
 *
 * Every right is asked again for each answer (state()). A seat says nothing about the room it is in
 * to its other conversations, and the room gets nothing from them: no conversation row is linked here.
 * The answers themselves are made by RoomTurns.
 */
class RoomAssistants
{
    public const ADMINS = 'admins';

    public const EVERYONE = 'everyone';

    /** The most assistants one room holds. */
    public const MAX = 3;

    public const LIMIT_MAX = 200;

    public const LIMIT_FIRST = 30;

    /** The start of the chat name of an assistant. A handle of a person never holds the mark "=", so nobody can take such a name. */
    public const PREFIX = 'u-=a-';

    private bool $ready = false;

    public function __construct(
        private readonly PrivateRoomService $rooms,
        private readonly AssistantBook $book,
        private readonly AssistantRights $rights,
        private readonly SharedSessions $sessions,
        private readonly RoomModel $model,
        private readonly MatrixPostingGateService $posting,
    ) {}

    /** True when this box holds the tables. Only a true answer is kept. */
    public function ready(): bool
    {
        return $this->ready = $this->ready || (Schema::hasTable('room_assistants') && Schema::hasTable('room_assistant_rules') && $this->sessions->ready());
    }

    // -- What the room shows --------------------------------------------------------------------

    /**
     * What a member sees about the assistants of the room. Null for anybody else, and on a box before its
     * database update.
     *
     * @return array<string, mixed>|null
     */
    public function view(SocialSpace $space, User $user): ?array
    {
        $uid = (string) $user->getKey();
        $people = $this->ready() ? $this->rooms->people($space) : ['members' => [], 'admins' => []];
        if (! in_array($uid, $people['members'], true)) {
            return null;
        }
        $admin = in_array($uid, $people['admins'], true);
        $seats = $this->seats((string) $space->id);
        $consent = $this->consent((string) $space->id);
        $answers = $this->answers($seats);
        $runners = User::query()->whereIn('id', array_filter(array_column($seats, 'user_id')))->get()->keyBy('id');

        return [
            'url' => '/civic/rooms/'.$space->id.'/assistants',
            'consent' => $consent,
            'can_set' => $admin,
            'full' => count($seats) >= self::MAX,
            'members' => count($people['members']),
            'seats' => array_map(function (object $s) use ($uid, $admin, $people, $consent, $answers, $runners) {
                $a = $this->book->find((string) $s->assistant_id);
                $now = $a === null ? null : $this->model->terms($s, $a);
                // A room that is asked again reads the new terms, not the old ones.
                $terms = $now['terms'] ?? (json_decode((string) $s->terms, true) ?: []);
                $given = $answers[(string) $s->id] ?? [];
                $mine = $given[$uid] ?? null;
                $runner = $runners->get($s->user_id);

                return [
                    'id' => (string) $s->id, 'name' => (string) $s->name,
                    'runner' => $runner === null ? null : self::handle($this->posting->matrixUserId($runner)),
                    'mine' => (string) $s->user_id === $uid,
                    'kind' => (string) ($terms['kind'] ?? ''), 'model' => (string) ($terms['model'] ?? ''), 'host' => $terms['host'] ?? null,
                    'tools' => self::names((array) ($terms['tools'] ?? [])),
                    'limit' => (int) $s->daily_limit, 'used' => $this->used((string) $s->id),
                    'terms' => (string) $s->terms_hash,
                    'state' => $this->state($s, $a, $people, $consent, $given),
                    // yes: agreed to these terms. no: said no. null: not asked yet, or the terms are new.
                    'my_answer' => $mine === null ? null : ($mine->agreed ? ($mine->terms_hash === ($now['hash'] ?? $s->terms_hash) ? 'yes' : null) : 'no'),
                    'agreed' => count(array_filter($people['members'], fn ($m) => self::agrees($given[$m] ?? null, (string) $s->terms_hash))),
                    'can_remove' => $admin || (string) $s->user_id === $uid,
                    'can_confirm' => $admin && $now !== null && $now['hash'] !== $s->terms_hash,
                ];
            }, $seats),
            'mine_to_add' => $admin ? array_map(fn ($a) => ['id' => (string) $a->id, 'name' => (string) $a->name,
                'owner' => $a->owner_kind === AssistantBook::PERSON ? null : $this->sessions->ownerName((string) $a->owner_kind, (string) $a->owner_id),
                'tools' => self::names(SessionScope::roomTools(AssistantBook::toolGroups($a)))], $this->offered($uid)) : [],
            'models' => $admin ? array_map(fn ($f) => array_diff_key($f, ['at' => 1]), $this->model->choices($uid)) : [],
        ];
    }

    /**
     * The assistants this person can put in a room: named, kept, and managed by the person. An assistant
     * of a community is left out, because its conversations are public record and a private room is not.
     *
     * @return list<object>
     */
    public function offered(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return $this->sessions->rowsFor($userId)->whereNotNull('name')->where('owner_kind', '!=', 'community')->where('keep', AssistantBook::KEPT)
            ->orderByDesc('last_used_at')->orderBy('id')->limit(SharedSessions::LIST)->get()
            ->filter(fn ($a) => $this->rights->of($a, $userId)['manage'])->values()->all();
    }

    /** The seats in use, the first added first. @return list<object> */
    public function seats(string $spaceId): array
    {
        return DB::table('room_assistants')->where('space_id', $spaceId)->whereNull('removed_at')->orderBy('created_at')->orderBy('id')->limit(self::MAX)->get()->all();
    }

    public function seat(string $spaceId, string $seatId): ?object
    {
        return $this->ready() && Str::isUuid($seatId) ? DB::table('room_assistants')->where('id', $seatId)->where('space_id', $spaceId)->whereNull('removed_at')->first() : null;
    }

    /**
     * The messages of a room, each one of an assistant with its name under "assistant". The mark comes from
     * the chat name of the sender and never from the text or a field the sender wrote.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public function marked(array $messages): array
    {
        $theirs = array_values(array_unique(array_filter(array_column($messages, 'sender'), [self::class, 'isAssistant'])));
        if ($theirs === []) {
            return $messages;
        }
        $names = $this->ready() ? DB::table('room_assistants')->whereIn('matrix_user_id', $theirs)->pluck('name', 'matrix_user_id')->all() : [];

        return array_map(fn ($m) => self::isAssistant($m['sender'] ?? null) ? $m + ['assistant' => (string) ($names[$m['sender']] ?? __('Assistant'))] : $m, $messages);
    }

    public static function isAssistant(mixed $mxid): bool
    {
        return is_string($mxid) && str_starts_with($mxid, '@'.self::PREFIX) && str_ends_with($mxid, ':'.config('matrix.server_name'));
    }

    // -- May it answer now ----------------------------------------------------------------------

    /**
     * ready, or why the assistant stays silent:
     *   gone         the assistant was deleted, or the person who added it does not manage it any more
     *   person_left  the person whose model answers is not in the room any more
     *   no_model     the model the room was told about is not connected any more
     *   changed      the model or the tools changed, and an admin has not put the new terms to the room
     *   waiting      the room asks every member, and not every member has said yes
     *   limit        today's answers are used
     *
     * @param  array{members: list<string>, admins: list<string>}  $people
     * @param  array<string, object>  $answers  the answers to this seat, by person
     */
    public function state(object $seat, ?object $assistant, array $people, string $consent, array $answers): string
    {
        $by = $seat->user_id === null ? null : (string) $seat->user_id;
        if ($assistant === null || $by === null || ! $this->rights->of($assistant, $by)['manage']) {
            return 'gone';
        }
        if (! in_array($by, $people['members'], true)) {
            return 'person_left';
        }
        $now = $this->model->terms($seat, $assistant);
        if ($now === null) {
            return 'no_model';
        }
        if ($now['hash'] !== $seat->terms_hash) {
            return 'changed';
        }
        if ($consent === self::EVERYONE) {
            foreach ($people['members'] as $m) {
                if (! self::agrees($answers[$m] ?? null, (string) $seat->terms_hash)) {
                    return 'waiting';
                }
            }
        }

        return $this->used((string) $seat->id) >= (int) $seat->daily_limit ? 'limit' : 'ready';
    }

    public static function agrees(?object $answer, string $hash): bool
    {
        return $answer !== null && (bool) $answer->agreed && $answer->terms_hash === $hash;
    }

    public function consent(string $spaceId): string
    {
        return DB::table('room_assistant_rules')->where('space_id', $spaceId)->value('consent') === self::EVERYONE ? self::EVERYONE : self::ADMINS;
    }

    /**
     * The answers of the members to these seats.
     *
     * @param  list<object>  $seats
     * @return array<string, array<string, object>> seat id => person id => answer
     */
    public function answers(array $seats): array
    {
        $out = [];
        foreach ($seats === [] ? [] : DB::table('room_assistant_agreements')->whereIn('room_assistant_id', array_column($seats, 'id'))->get() as $r) {
            $out[(string) $r->room_assistant_id][(string) $r->user_id] = $r;
        }

        return $out;
    }

    /** The answers of a seat today. A request that was refused uses none. */
    public function used(string $seatId): int
    {
        return DB::table('room_assistant_turns')->where('room_assistant_id', $seatId)->where('day', self::day())->whereIn('status', ['queued', 'running', 'answered', 'failed'])->count();
    }

    public static function day(): string
    {
        return now()->utc()->toDateString();
    }

    // -- The acts -------------------------------------------------------------------------------

    /**
     * An admin of the room adds an assistant that the admin manages, with one named source for its model.
     *
     * @throws \DomainException with a plain sentence
     */
    public function add(SocialSpace $space, User $user, string $assistantId, string $model, ?string $name = null, ?int $limit = null): string
    {
        $uid = (string) $user->getKey();
        $people = $this->admin($space, $uid);
        $a = $this->book->find($assistantId);
        if ($a === null || ! $this->rights->of($a, $uid)['manage']) {
            throw new \DomainException(__('Choose an assistant that you manage.'));
        }
        if ($a->owner_kind === 'community') {
            throw new \DomainException(__('The conversations of the assistant of a community are public record. A private room is not, so that assistant does not go in.'));
        }
        if ($a->name === null || $a->keep !== AssistantBook::KEPT) {
            throw new \DomainException(__('Only an assistant with a name that is kept goes into a room.'));
        }
        $name = Str::squish(str_replace('@', '', (string) ($name ?? $a->name)));
        if (mb_strlen(CommandWords::norm($name)) < 2 || mb_strlen($name) > 60) {
            throw new \DomainException(__('Give the assistant a name of 2 to 60 letters for this room.'));
        }
        if ($this->taken($name, $people['members'])) {
            throw new \DomainException(__('Somebody in this room has that name. Give the assistant another name for this room.'));
        }
        $facts = $this->model->facts($uid, $model);
        if ($facts === null) {
            throw new \DomainException(__('Choose a model that you have connected.'));
        }
        ['terms' => $terms, 'hash' => $hash] = RoomModel::sealed($facts, $a);
        $id = (string) Str::uuid();
        DB::transaction(function () use ($space, $uid, $a, $name, $model, $terms, $hash, $limit, $id) {
            // Two admins at one moment wait for each other here, so the room never holds too many.
            DB::table('social_spaces')->where('id', $space->id)->lockForUpdate()->first(['id']);
            $seats = $this->seats((string) $space->id);
            if (count($seats) >= self::MAX) {
                throw new \DomainException(trans_choice('{1} A room holds up to :n assistant. Remove one first.|[2,*] A room holds up to :n assistants. Remove one first.', self::MAX, ['n' => self::MAX]));
            }
            foreach ($seats as $s) {
                if ((string) $s->assistant_id === (string) $a->id) {
                    throw new \DomainException(__('That assistant is in this room already.'));
                }
                if (CommandWords::norm((string) $s->name) === CommandWords::norm($name)) {
                    throw new \DomainException(__('Another assistant in this room has that name. Give this one another name.'));
                }
            }
            DB::table('room_assistants')->insert([
                'id' => $id, 'space_id' => (string) $space->id, 'assistant_id' => (string) $a->id, 'user_id' => $uid, 'name' => $name,
                'matrix_user_id' => '@'.self::PREFIX.substr(str_replace('-', '', $id), 0, 24).':'.config('matrix.server_name'),
                'model' => $model, 'terms' => json_encode($terms), 'terms_hash' => $hash, 'daily_limit' => self::limited($limit),
                'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->put($id, $uid, true, $hash);
        });
        $this->sessions->audit($a, 'assistant.room_added', $uid, ['seat_id' => $id]);

        return $id;
    }

    /**
     * An admin puts the new terms to the room after the model or the tools of a seat changed. Every member is
     * asked again when the room asks every member.
     *
     * @throws \DomainException with a plain sentence
     */
    public function confirm(SocialSpace $space, User $user, object $seat): void
    {
        $uid = (string) $user->getKey();
        $this->admin($space, $uid);
        $a = $this->book->find((string) $seat->assistant_id);
        $now = $a === null ? null : $this->model->terms($seat, $a);
        if ($now === null) {
            throw new \DomainException(__('The model of this assistant is not available now.'));
        }
        DB::transaction(function () use ($seat, $now, $uid) {
            DB::table('room_assistants')->where('id', $seat->id)->update(['terms' => json_encode($now['terms']), 'terms_hash' => $now['hash'], 'confirmed_at' => now(), 'updated_at' => now()]);
            $this->put((string) $seat->id, $uid, true, $now['hash']);
        });
        $this->sessions->audit($a, 'assistant.room_confirmed', $uid, ['seat_id' => (string) $seat->id]);
    }

    /**
     * An admin lowers the number of answers a day. Only the admin whose model answers raises it, because
     * each answer uses that person's machine or account.
     *
     * @throws \DomainException with a plain sentence
     */
    public function setLimit(SocialSpace $space, User $user, object $seat, int $limit): void
    {
        $uid = (string) $user->getKey();
        $this->admin($space, $uid);
        if ((string) $seat->user_id !== $uid && self::limited($limit) > (int) $seat->daily_limit) {
            throw new \DomainException(__('Only the person whose model answers raises this number. You can lower it.'));
        }
        DB::table('room_assistants')->where('id', $seat->id)->update(['daily_limit' => self::limited($limit), 'updated_at' => now()]);
    }

    /**
     * A member says yes or no to an assistant. The hash is the one the member read, so a yes never counts
     * for terms that changed in between.
     *
     * @throws \DomainException with a plain sentence
     */
    public function answer(SocialSpace $space, User $user, object $seat, bool $yes, string $hash): void
    {
        $uid = (string) $user->getKey();
        if (! in_array($uid, $this->rooms->people($space)['members'], true)) {
            throw new \DomainException(__('Only a person in this room does that.'));
        }
        $a = $this->book->find((string) $seat->assistant_id);
        if ($yes && ($a === null || $hash !== $seat->terms_hash || ($this->model->terms($seat, $a)['hash'] ?? null) !== $hash)) {
            throw new \DomainException(__('The terms of this assistant changed. Read them again. An admin of the room confirms them first.'));
        }
        $this->put((string) $seat->id, $uid, $yes, (string) $seat->terms_hash);
    }

    /** @throws \DomainException with a plain sentence */
    public function setConsent(SocialSpace $space, User $user, string $consent): void
    {
        $uid = (string) $user->getKey();
        $this->admin($space, $uid);
        if (! in_array($consent, [self::ADMINS, self::EVERYONE], true)) {
            throw new \DomainException(__('Choose who decides about the assistants of this room.'));
        }
        $set = ['consent' => $consent, 'changed_by' => $uid, 'updated_at' => now()];
        DB::table('room_assistant_rules')->insertOrIgnore(['id' => (string) Str::uuid(), 'space_id' => (string) $space->id, 'created_at' => now()] + $set);
        DB::table('room_assistant_rules')->where('space_id', $space->id)->update($set);
    }

    /**
     * An admin of the room or the person who added the assistant removes it.
     *
     * @throws \DomainException with a plain sentence
     */
    public function remove(SocialSpace $space, User $user, object $seat): void
    {
        $uid = (string) $user->getKey();
        if ((string) $seat->user_id !== $uid) {
            $this->admin($space, $uid);
        }
        DB::table('room_assistants')->where('id', $seat->id)->update(['removed_at' => now(), 'removed_by' => $uid, 'updated_at' => now()]);
        DB::table('room_assistant_agreements')->where('room_assistant_id', $seat->id)->delete();
        if (($room = $this->rooms->roomFor($space)) !== null) {
            // It reads and answers nothing from this moment. The chat server takes it off its list when it can be reached.
            rescue(fn () => app(MatrixClientService::class)->kick((string) $room->matrix_room_id, (string) $seat->matrix_user_id, 'removed'), null, false);
        }
        if (($a = $this->book->find((string) $seat->assistant_id)) !== null) {
            $this->sessions->audit($a, 'assistant.room_removed', $uid, ['seat_id' => (string) $seat->id]);
        }
    }

    // -- Inside ---------------------------------------------------------------------------------

    /** @return array{members: list<string>, admins: list<string>} */
    private function admin(SocialSpace $space, string $uid): array
    {
        $people = $this->ready() ? $this->rooms->people($space) : ['members' => [], 'admins' => []];
        if (! $space->is_private || ! in_array($uid, $people['admins'], true)) {
            throw new \DomainException(__('Only an admin of this room does that.'));
        }

        return $people;
    }

    private function put(string $seatId, string $uid, bool $yes, string $hash): void
    {
        $where = ['user_id' => $uid, 'room_assistant_id' => $seatId];
        $old = DB::table('room_assistant_agreements')->where($where)->first();
        if ($old !== null && (bool) $old->agreed === $yes && $old->terms_hash === $hash) {
            // The time of a yes stays the first one: only messages after it are read.
            return;
        }
        $set = ['agreed' => $yes, 'terms_hash' => $hash, 'updated_at' => now()];
        $old !== null ? DB::table('room_assistant_agreements')->where('id', $old->id)->update($set)
            : DB::table('room_assistant_agreements')->insert($where + $set + ['id' => (string) Str::uuid(), 'created_at' => now()]);
    }

    /** Is this the chat name of a person in the room? @param list<string> $members */
    private function taken(string $name, array $members): bool
    {
        $name = CommandWords::norm($name);
        foreach (MatrixIdentity::query()->whereIn('user_id', $members)->pluck('matrix_localpart') as $l) {
            if (in_array($name, [CommandWords::norm((string) $l), CommandWords::norm(Str::after((string) $l, 'u-'))], true)) {
                return true;
            }
        }

        return false;
    }

    /** The tools by the names the pages show. @param array<mixed> $ids @return list<string> */
    private static function names(array $ids): array
    {
        return array_values(array_filter(array_map(fn ($id) => ($t = ToolCatalog::find((string) $id)) === null ? null : (string) __($t['name']), $ids)));
    }

    private static function limited(?int $limit): int
    {
        return max(1, min(self::LIMIT_MAX, $limit ?? self::LIMIT_FIRST));
    }

    public static function handle(string $mxid): string
    {
        return '@'.Str::before(Str::after($mxid, '@'), ':');
    }
}
