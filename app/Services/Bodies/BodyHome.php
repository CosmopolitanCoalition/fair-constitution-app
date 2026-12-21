<?php

namespace App\Services\Bodies;

use App\Services\Household\Households;
use App\Services\Organizations\OrgAssets;
use App\Support\LockedArea;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0624 (lane body-homes) - the parts of the home page of a body that no other page served.
 *
 * The household home is the household page opened on one household. This class adds what the
 * household holds: the coming events of its calendars, the open tasks of its task lists, and its
 * notes. The organization home is the organization page. This class adds its list of members.
 *
 * Every read checks belonging at the moment of the read and gives nothing to a person outside.
 * Every read is bounded.
 */
class BodyHome
{
    /** The most rows one list of a home gives. */
    private const ROWS = 50;

    /** The most organizations the page of the person's organizations lists. */
    private const ORGS = 200;

    /**
     * What one household holds, for a member of it. A guest reads it too. Null for anyone else.
     * The shape is the one the organization assets give, so one section draws both.
     *
     * @return array{calendars: list<array<string, mixed>>, task_lists: list<array<string, mixed>>, notes: list<array<string, mixed>>}|null
     */
    public function household(string $userId, string $householdId, ?Request $request = null): ?array
    {
        if (! Str::isUuid($householdId) || ! Schema::hasTable('household_members')
            || app(Households::class)->membership($userId, $householdId) === null) {
            return null;
        }
        $out = ['calendars' => [], 'task_lists' => [], 'notes' => []];
        if ($this->has('personal_calendars', 'household_id') && Schema::hasTable('personal_events')) {
            $calendars = DB::table('personal_calendars')->where('household_id', $householdId)->orderBy('name')->limit(self::ROWS)->get(['id', 'name']);
            $events = $calendars->isEmpty() ? collect() : DB::table('personal_events')->whereIn('calendar_id', $calendars->pluck('id')->all())
                ->whereNull('deleted_at')->where('status', '!=', 'cancelled')
                ->where('ends_at', '>=', CarbonImmutable::now('UTC')->subDay()->format('Y-m-d H:i:s'))
                ->orderBy('starts_at')->limit(self::ROWS)->get(['id', 'calendar_id', 'title', 'starts_at', 'ends_at', 'location'])->groupBy('calendar_id');
            foreach ($calendars as $c) {
                $out['calendars'][] = ['id' => (string) $c->id, 'name' => (string) $c->name,
                    'items' => collect($events->get($c->id, []))->map(fn ($e) => ['id' => (string) $e->id, 'title' => (string) $e->title,
                        'starts_at' => (string) $e->starts_at, 'ends_at' => (string) $e->ends_at, 'location' => $e->location])->values()->all()];
            }
        }
        if ($this->has('task_projects', 'household_id') && Schema::hasTable('personal_tasks')) {
            $lists = DB::table('task_projects')->where('household_id', $householdId)->orderBy('name')->limit(self::ROWS)->get(['id', 'name']);
            $tasks = $lists->isEmpty() ? collect() : DB::table('personal_tasks')->whereIn('project_id', $lists->pluck('id')->all())
                ->whereNull('deleted_at')->where('status', 'open')
                ->orderBy('created_at')->limit(self::ROWS)->get(['id', 'project_id', 'title', 'due_at'])->groupBy('project_id');
            foreach ($lists as $l) {
                $out['task_lists'][] = ['id' => (string) $l->id, 'name' => (string) $l->name,
                    'items' => collect($tasks->get($l->id, []))->map(fn ($t) => ['id' => (string) $t->id, 'title' => (string) $t->title,
                        'due_at' => $t->due_at !== null ? (string) $t->due_at : null])->values()->all()];
            }
        }
        if ($this->has('personal_notes', 'household_id')) {
            $q = DB::table('personal_notes')->where('household_id', $householdId)->whereNull('deleted_at')->where('status', 'active');
            // A note its writer locked stays out, unless the writer opened the locked area in this session.
            LockedArea::exclude($q, $request, $userId, 'note', 'personal_notes.id', 'personal_notes.user_id');
            $out['notes'] = $q->orderByDesc('updated_at')->limit(self::ROWS)->get(['id', 'title', 'body', 'updated_at'])
                ->map(fn ($n) => ['id' => (string) $n->id, 'title' => $n->title, 'body' => mb_substr((string) $n->body, 0, 400), 'updated_at' => (string) $n->updated_at])->all();
        }

        return $out;
    }

    /**
     * The members of one organization, for a person who belongs to it. Null for anyone else.
     *
     * @return array{agent_user_id: ?string, members: list<array{user_id: string, name: string, kind: ?string, agent: bool, me: bool}>, more: bool}|null
     */
    public function organizationMembers(string $userId, string $organizationId): ?array
    {
        $assets = app(OrgAssets::class);
        if (! $assets->sees($userId, $organizationId)) {
            return null;
        }
        $agent = DB::table('organizations')->where('id', $organizationId)->value('agent_user_id');
        $rows = collect();
        if (Schema::hasTable('org_memberships')) {
            $kind = Schema::hasColumn('org_memberships', 'kind');
            $rows = DB::table('org_memberships')->where('organization_id', $organizationId)->where('status', 'active')
                ->when(Schema::hasColumn('org_memberships', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                // Ordered by kind only: the index on (organization_id, kind) of active rows gives the first rows of a
                // large organization with no sort of every member.
                ->when($kind, fn ($q) => $q->orderBy('kind'))->limit(self::ROWS + 1)->get($kind ? ['user_id', 'kind'] : ['user_id']);
        }
        // A person who is a member in two ways (member and shareholder) shows once.
        $ids = $rows->take(self::ROWS)->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        if ($agent !== null && ! in_array((string) $agent, $ids, true)) {
            $ids[] = (string) $agent;
        }
        // A read by primary key of at most ROWS + 1 people.
        $people = $ids === [] ? collect() : DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])->keyBy('id');
        $kinds = $rows->keyBy(fn ($r) => (string) $r->user_id);
        $pictures = app(\App\Services\Account\AccountPictures::class)->urls($ids); // W-1103: one read by the keys
        $members = [];
        foreach ($ids as $id) {
            $p = $people[$id] ?? null;
            if ($p === null) {
                continue;
            }
            $members[] = ['user_id' => $id, 'name' => (string) (($p->display_name ?? null) ?: $p->name),
                'picture' => $pictures[$id] ?? null,
                'kind' => isset($kinds[$id]) ? ($kinds[$id]->kind ?? null) : null, 'agent' => $agent !== null && (string) $agent === $id, 'me' => $id === $userId];
        }

        return ['agent_user_id' => $agent !== null ? (string) $agent : null, 'members' => $members, 'more' => $rows->count() > self::ROWS];
    }

    /**
     * Every organization the person belongs to, by name, for the page the menu's "more" link opens.
     *
     * @return list<array{id: string, name: string, officer: bool}>
     */
    public function organizations(string $userId): array
    {
        if (! Schema::hasTable('organizations')) {
            return [];
        }
        $ids = app(OrgAssets::class)->orgsOf($userId);
        if ($ids === []) {
            return [];
        }

        return DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->orderBy('id')->limit(self::ORGS)->get(['id', 'name', 'agent_user_id'])
            ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name, 'officer' => (string) ($o->agent_user_id ?? '') === $userId])->values()->all();
    }

    private function has(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }
}
