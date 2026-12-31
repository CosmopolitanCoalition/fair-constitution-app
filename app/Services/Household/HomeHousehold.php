<?php

namespace App\Services\Household;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * household-of-one lane (W-0491): every real person has exactly one home household.
 *
 * Ruling 2026-11-02: an individual is a household of one. The home household is made when a person
 * signs in for the first time, or at their first household read. ensure() is the one method that
 * finds or makes it. The person is the key of household_homes, so when two requests meet only one
 * row is written and the other request reads it.
 *
 * Nothing here runs over the people table. A simulated person or a demo person gets a household only
 * when they sign in.
 *
 * A household of one asks for no rule, no second adult and no confirmation while it has one adult.
 * When a second person joins, the same household becomes shared: no row moves. A person who joins
 * another household keeps their household of one or leaves it. A person who leaves the household
 * that is their home gets a new household of one, so nobody ends with none.
 */
class HomeHousehold
{
    private ?bool $ready = null;

    /** The household of the person on their other box, {id, name}, while this box makes that person (WhoWhere::goOnAs). */
    public static ?array $from = null;

    /** True when this node keeps the home of each person. Older test fixtures do not. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('household_homes') && Schema::hasTable('households') && Schema::hasTable('household_members');
    }

    /** The person's home household. Finds it, or makes it once. */
    public function ensure(string $userId): object
    {
        // A person who comes from another box of their own keeps the same household: the same id and name.
        $newId = Str::isUuid(self::$from['id'] ?? '') && ! DB::table('households')->where('id', self::$from['id'])->exists() ? (string) self::$from['id'] : null;
        $newName = ($n = mb_substr(trim((string) (self::$from['name'] ?? '')), 0, 120)) !== '' ? $n : null;
        if (! $this->ready()) {
            return $this->existing($userId) ?? $this->households()->create($userId, $newName ?? $this->defaultName($userId), $newId);
        }
        for ($try = 0; $try < 3; $try++) {
            $row = DB::table('household_homes')->where('user_id', $userId)->first();
            if ($row) {
                $home = $this->valid($userId, (string) $row->household_id);
                if ($home) {
                    return $home;
                }
                // The household closed, or the person is no longer in it. A new household of one replaces it.
                if ($home = $this->replace($userId, (string) $row->household_id)) {
                    return $home;
                }

                continue;
            }
            // A person from before this change keeps the household the older reader chose for them.
            $old = $this->existing($userId);
            $id = $old ? (string) $old->id : ($newId ?? (string) Str::uuid());
            $won = DB::transaction(function () use ($userId, $id, $old, $newName): bool {
                // The row is written first. A second request that meets this one writes nothing here and reads this row.
                $won = DB::table('household_homes')->insertOrIgnore(['user_id' => $userId, 'household_id' => $id, 'created_at' => now(), 'updated_at' => now()]) === 1;
                if ($won && ! $old) {
                    $this->households()->create($userId, $newName ?? $this->defaultName($userId), $id);
                }

                return $won;
            });
            if ($won) {
                return DB::table('households')->find($id);
            }
        }

        throw new \RuntimeException(__('Your household could not be read. Try again.'));
    }

    /** Called when a person signs in. Makes their home household when they have none. Never stops a sign-in. */
    public function atSignIn(string $userId): void
    {
        // Only a node that keeps home rows makes a household at sign-in. A node before its database
        // update makes it at the first household read, as it did before.
        if (! $this->ready()) {
            return;
        }
        $this->ensure($userId);
    }

    /** Called after a person left a household. When it was their home, they get a new household of one. */
    public function afterLeaving(string $userId, string $householdId): void
    {
        if (! $this->ready()) {
            return;
        }
        $row = DB::table('household_homes')->where('user_id', $userId)->first();
        if ($row && (string) $row->household_id === $householdId && ! $this->valid($userId, $householdId)) {
            $this->replace($userId, $householdId);
        }
    }

    /** True while one person is in the household: no other member, nobody invited, nobody on another node. */
    public function justYou(string $householdId): bool
    {
        $people = DB::table('household_members')->where('household_id', $householdId)->whereIn('status', ['active', 'invited'])->count();

        return $people <= 1 && ! $this->hasRemoteMembers($householdId);
    }

    /** True while the household has one adult here and no adult on another node. Such a household acts as one adult. */
    public function oneAdult(string $householdId): bool
    {
        return $this->alone(app(HouseholdKit::class)->adults($householdId), $householdId);
    }

    /** The same answer for a caller that already read the adults of the household. */
    public function alone(array $adults, string $householdId): bool
    {
        return count($adults) <= 1 && ! app(HouseholdAcross::class)->hasRemoteAdults($householdId);
    }

    /**
     * The choice a person makes after joining another household: keep the household of one, or
     * leave it. Null when there is nothing to choose.
     *
     * @return array{home_id: string, home_name: string, joined: list<array{id: string, name: string}>}|null
     */
    public function choice(string $userId): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $row = DB::table('household_homes')->where('user_id', $userId)->first();
        if (! $row || $row->kept_at !== null) {
            return null;
        }
        $homeId = (string) $row->household_id;
        $home = $this->valid($userId, $homeId);
        if (! $home || ! $this->justYou($homeId)) {
            return null;
        }
        $joined = [];
        $others = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'active')->where('m.household_id', '!=', $homeId)
            ->orderBy('m.joined_at')->limit(20)->get(['h.id', 'h.name']);
        foreach ($others as $h) {
            if (! $this->justYou((string) $h->id)) {
                $joined[] = ['id' => (string) $h->id, 'name' => (string) $h->name];
            }
        }

        return $joined === [] ? null : ['home_id' => $homeId, 'home_name' => (string) $home->name, 'joined' => $joined];
    }

    /** The person keeps their household of one. The question is not asked again. */
    public function keep(string $userId): ?string
    {
        if ($this->choice($userId) === null) {
            return __('There is nothing to choose now.');
        }
        DB::table('household_homes')->where('user_id', $userId)->update(['kept_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /**
     * The person leaves their household of one. The household they joined first becomes their home.
     * The household of one closes. Every row the person owns stays theirs: nothing is moved or deleted.
     */
    public function leave(string $userId): ?string
    {
        $choice = $this->choice($userId);
        if ($choice === null) {
            return __('There is nothing to choose now.');
        }
        $homeId = $choice['home_id'];
        if (DB::table('households')->where('id', $homeId)->value('organization_id') !== null) {
            return __('Your household is registered with a community. Withdraw the registration first.');
        }
        // The readers of calendars, lists, notes and files show a household's rows only while the
        // household stands. A household that still shares something does not close, so nothing is hidden.
        if ($this->holdsShared($homeId)) {
            return __('Your household still shares calendars, lists, notes, files, contacts or rooms. Move or delete them first.');
        }
        $to = $choice['joined'][0]['id'];
        $done = DB::transaction(function () use ($userId, $homeId, $to): bool {
            // The home row changes only while it still names the household of one, so two requests make one change.
            if (DB::table('household_homes')->where('user_id', $userId)->where('household_id', $homeId)
                ->update(['household_id' => $to, 'kept_at' => null, 'updated_at' => now()]) !== 1) {
                return false;
            }
            DB::table('household_members')->where('household_id', $homeId)->where('user_id', $userId)->update(['status' => 'left', 'updated_at' => now()]);
            DB::table('households')->where('id', $homeId)->update(['deleted_at' => now(), 'updated_at' => now()]);

            return true;
        });

        return $done ? null : __('Something changed. Open the page again and try again.');
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The household, when it stands and the person is an active member of it. */
    private function valid(string $userId, string $householdId): ?object
    {
        return DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
            ->where('h.id', $householdId)->whereNull('h.deleted_at')->where('m.user_id', $userId)->where('m.status', 'active')
            ->select('h.*')->first();
    }

    /** Replaces a home that no longer holds the person with a new household of one. Null when another request changed it first. */
    private function replace(string $userId, string $staleId): ?object
    {
        $id = (string) Str::uuid();
        $won = DB::transaction(function () use ($userId, $staleId, $id): bool {
            if (DB::table('household_homes')->where('user_id', $userId)->where('household_id', $staleId)
                ->update(['household_id' => $id, 'kept_at' => null, 'updated_at' => now()]) !== 1) {
                return false;
            }
            $this->households()->create($userId, $this->defaultName($userId), $id);

            return true;
        });

        return $won ? DB::table('households')->find($id) : null;
    }

    /** The household the earlier reader chose: one the person made, else the one they joined first. */
    private function existing(string $userId): ?object
    {
        return DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('h.deleted_at')
            ->orderByRaw('case when h.created_by = ? then 0 else 1 end', [$userId])->orderBy('h.created_at')->select('h.*')->first();
    }

    /** The name a new household of one gets. The page shows it as "Just you" while one person is in it. */
    private function defaultName(string $userId): string
    {
        $person = DB::table('users')->where('id', $userId)->first(['name', 'display_name']);
        $name = trim((string) (($person->display_name ?? null) ?: ($person->name ?? '')));

        return mb_substr($name !== '' ? __(':name household', ['name' => $name]) : __('My household'), 0, 120);
    }

    /** The stores whose rows a household owns by household_id. */
    private const SHARED_STORES = ['personal_calendars', 'task_projects', 'personal_notes', 'household_files', 'crm_contacts', 'music_playlists', 'music_rooms', 'home_rooms'];

    /** True when the household still owns a row in one of the shared stores. One indexed check per store. */
    private function holdsShared(string $householdId): bool
    {
        foreach (self::SHARED_STORES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'household_id')) {
                continue;
            }
            $q = DB::table($table)->where('household_id', $householdId);
            if (Schema::hasColumn($table, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if ($q->exists()) {
                return true;
            }
        }

        return false;
    }

    private function hasRemoteMembers(string $householdId): bool
    {
        if (! Schema::hasTable('household_remote_members')) {
            return false;
        }

        return DB::table('household_remote_members')->where('household_id', $householdId)->where('status', 'active')->exists();
    }

    private function households(): Households
    {
        return app(Households::class);
    }
}
