<?php

namespace App\Services\Household;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Households and what they share. Every person has a household; the first one is made for them
 * when they first open the page, with them as its head. A person may belong to several.
 *
 * Roles: the head manages members and shared spaces. An adult and a child read and write what is
 * shared. A guest reads only.
 */
class Households
{
    public const ROLES = ['head', 'adult', 'child', 'guest'];

    /** The person's own household, made on first use. */
    public function home(string $userId): object
    {
        $h = DB::table('households as h')->join('household_members as m', 'm.household_id', '=', 'h.id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('h.deleted_at')
            ->orderByRaw("case when h.created_by = ? then 0 else 1 end", [$userId])->orderBy('h.created_at')->select('h.*')->first();
        if ($h) {
            return $h;
        }
        $name = (string) (DB::table('users')->where('id', $userId)->value('display_name') ?: DB::table('users')->where('id', $userId)->value('name'));

        return $this->create($userId, mb_substr(trim($name) !== '' ? trim($name).' household' : 'My household', 0, 120));
    }

    public function create(string $userId, string $name): object
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $userId, $name) {
            DB::table('households')->insert(['id' => $id, 'name' => $name, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $userId, 'role' => 'head',
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        });

        return DB::table('households')->find($id);
    }

    /** The person's membership in a household, when it is active. */
    public function membership(string $userId, string $householdId): ?object
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.household_id', $householdId)->where('m.user_id', $userId)->where('m.status', 'active')->select('m.*')->first();
    }

    /** @return list<string> ids of the households the person is an active member of */
    public function ids(string $userId, bool $writable = false): array
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->where('m.status', 'active')->when($writable, fn ($q) => $q->where('m.role', '!=', 'guest'))
            ->pluck('m.household_id')->map(fn ($v) => (string) $v)->all();
    }

    /** @return list<string> ids of the rows of $table (calendars or task lists) shared with the person */
    public function shared(string $userId, string $table, bool $writable = false): array
    {
        $ids = $this->ids($userId, $writable);

        return $ids ? DB::table($table)->whereIn('household_id', $ids)->pluck('id')->map(fn ($v) => (string) $v)->all() : [];
    }

    /** Invite a person who has an account on this node. Returns a sentence when it cannot be done. */
    public function invite(string $byId, string $householdId, string $email, string $role, ?string $relationship): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head') {
            return 'Only the head of the household invites people.';
        }
        $user = DB::table('users')->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->whereNull('deleted_at')->first();
        if (! $user) {
            return 'No account on this node has that email address. The person makes an account first.';
        }
        $row = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $user->id)->first();
        if ($row && $row->status !== 'left') {
            return $row->status === 'active' ? 'That person is already a member.' : 'That person is already invited.';
        }
        $set = ['role' => in_array($role, ['adult', 'child', 'guest'], true) ? $role : 'adult', 'relationship' => $relationship ? mb_substr(trim($relationship), 0, 60) : null,
            'status' => 'invited', 'invited_by' => $byId, 'joined_at' => null, 'updated_at' => now()];
        $row ? DB::table('household_members')->where('id', $row->id)->update($set)
            : DB::table('household_members')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $user->id, 'created_at' => now()]);

        return null;
    }

    public function respond(string $userId, string $householdId, bool $accept): bool
    {
        return DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->where('status', 'invited')
            ->update($accept ? ['status' => 'active', 'joined_at' => now(), 'updated_at' => now()] : ['status' => 'left', 'updated_at' => now()]) === 1;
    }

    /** A member leaves, or the head removes one. The last head stays. */
    public function remove(string $byId, string $householdId, string $userId): ?string
    {
        $by = $this->membership($byId, $householdId);
        $target = DB::table('household_members')->where('household_id', $householdId)->where('user_id', $userId)->whereIn('status', ['active', 'invited'])->first();
        if (! $by || ! $target || ($byId !== $userId && $by->role !== 'head')) {
            return 'You cannot remove this member.';
        }
        if ($target->role === 'head' && DB::table('household_members')->where('household_id', $householdId)->where('role', 'head')->where('status', 'active')->count() < 2) {
            return 'A household keeps one head. Make another member the head first.';
        }
        DB::table('household_members')->where('id', $target->id)->update(['status' => 'left', 'updated_at' => now()]);

        return null;
    }

    public function setRole(string $byId, string $householdId, string $userId, string $role, ?string $relationship): ?string
    {
        if ($this->membership($byId, $householdId)?->role !== 'head' || ! in_array($role, self::ROLES, true)) {
            return 'Only the head of the household changes roles.';
        }
        $target = $this->membership($userId, $householdId);
        if (! $target) {
            return 'That person is not an active member.';
        }
        if ($target->role === 'head' && $role !== 'head' && DB::table('household_members')->where('household_id', $householdId)->where('role', 'head')->where('status', 'active')->count() < 2) {
            return 'A household keeps one head. Make another member the head first.';
        }
        DB::table('household_members')->where('id', $target->id)->update(['role' => $role, 'relationship' => $relationship ? mb_substr(trim($relationship), 0, 60) : null, 'updated_at' => now()]);

        return null;
    }

    /** A new shared calendar or task list, owned by the household. Any member but a guest makes one. */
    public function addSpace(string $userId, string $householdId, string $kind, string $name): ?string
    {
        $m = $this->membership($userId, $householdId);
        if (! $m || $m->role === 'guest') {
            return 'Guests read what is shared. They do not add to it.';
        }
        $row = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'household_id' => $householdId, 'name' => mb_substr(trim($name), 0, 80), 'created_at' => now(), 'updated_at' => now()];
        $kind === 'calendar' ? DB::table('personal_calendars')->insert($row + ['source' => 'native']) : DB::table('task_projects')->insert($row);

        return null;
    }

    /** What the household page shows. */
    public function view(string $userId): array
    {
        $home = $this->home($userId);
        $mine = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.user_id', $userId)->whereIn('m.status', ['active', 'invited'])->orderBy('h.created_at')->get(['h.id', 'h.name', 'h.organization_id', 'm.role', 'm.status', 'm.invited_by']);
        $names = fn ($ids) => DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name', 'email'])->keyBy('id');
        $out = ['home_id' => $home->id, 'households' => [], 'invitations' => []];
        foreach ($mine as $h) {
            if ($h->status === 'invited') {
                $by = $h->invited_by ? $names([$h->invited_by])->first() : null;
                $out['invitations'][] = ['id' => $h->id, 'name' => $h->name, 'role' => $h->role, 'by' => $by ? ($by->display_name ?: $by->name) : ''];

                continue;
            }
            $members = DB::table('household_members')->where('household_id', $h->id)->whereIn('status', ['active', 'invited'])->orderBy('created_at')->get();
            $people = $names($members->pluck('user_id'));
            $out['households'][] = [
                'id' => $h->id, 'name' => $h->name, 'my_role' => $h->role, 'registered' => $h->organization_id !== null,
                'members' => $members->map(fn ($m) => ['user_id' => $m->user_id, 'name' => ($people[$m->user_id]->display_name ?? null) ?: ($people[$m->user_id]->name ?? ''),
                    'email' => $h->role === 'head' ? ($people[$m->user_id]->email ?? null) : null, 'role' => $m->role, 'relationship' => $m->relationship, 'status' => $m->status, 'me' => (string) $m->user_id === $userId])->values(),
                'calendars' => DB::table('personal_calendars')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'task_lists' => DB::table('task_projects')->where('household_id', $h->id)->orderBy('name')->get(['id', 'name']),
                'notes' => DB::table('personal_notes')->where('household_id', $h->id)->whereNull('deleted_at')->where('status', 'active')->count(),
            ];
        }

        return $out;
    }
}
