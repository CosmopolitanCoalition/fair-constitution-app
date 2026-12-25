<?php

namespace App\Services\Organizations;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1045: membership levels of an organization, a member list from a CSV file, and the check
 * a page for members of a level uses.
 *
 * An imported member list never makes a member (the same rule as an organization invite link,
 * OrganizationInvites). Each line becomes an OFFER to an email address at a level. A person who
 * signs in with that address sees the offer on their organizations page and accepts or declines
 * it. Accepting writes the active membership at the level: the organization agreed by importing
 * the list, the person agrees by accepting.
 *
 * Who manages: the agent of the organization, or a person the agent gave the membership task
 * (StaffTask::MEMBERSHIP).
 */
class OrgMemberLevels
{
    private static bool $facts = false;

    /** The most lines one CSV file holds. */
    public const MAX_LINES = 20000;

    /** The most levels one organization keeps. */
    public const MAX_LEVELS = 40;

    /** W-1097: the signs a level may carry as its badge (names of the icon set of the app). */
    public const BADGES = ['award', 'shield', 'flag', 'key', 'sparkles', 'globe', 'book-open', 'scale'];

    /** W-1099: the most characters of the cost text of a level. */
    public const MAX_COST_TEXT = 300;

    /** W-1101: the most characters of the reason a member writes on leaving. */
    public const MAX_LEAVE_NOTE = 500;

    /** Lines committed together. */
    private const CHUNK = 200;

    /** Column names of the email and the level in a member list (the names of Paid Memberships Pro included). */
    private const EMAIL_COLUMNS = ['email', 'user_email', 'e-mail', 'email address'];

    private const LEVEL_COLUMNS = ['level', 'membership', 'membership_name', 'membership level', 'level_name'];

    public function ready(): bool
    {
        return Schema::hasTable('org_member_levels') && Schema::hasTable('org_member_offers') && Schema::hasColumn('org_memberships', 'level_id');
    }

    /** May this person manage the members of the organization? */
    public function mayManage(User $by, string $orgId): bool
    {
        if (! Str::isUuid($orgId)) {
            return false;
        }
        $agent = DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->value('agent_user_id');
        if ($agent !== null && (string) $agent === (string) $by->getKey()) {
            return true;
        }

        return Schema::hasTable('org_staff_grants') && DB::table('org_staff_grants')->where('organization_id', $orgId)
            ->where('grantee_user_id', (string) $by->getKey())->where('task', StaffTask::MEMBERSHIP)->where('status', 'active')
            ->whereNull('deleted_at')->exists();
    }

    /** @return list<array{id: string, name: string}> */
    public function levels(string $orgId): array
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return [];
        }

        return DB::table('org_member_levels')->where('organization_id', $orgId)->orderBy('position')->orderBy('name')->limit(self::MAX_LEVELS)
            ->get(['id', 'name'])->map(fn ($l) => ['id' => (string) $l->id, 'name' => (string) $l->name])->values()->all();
    }

    /** Adds a level, or answers the one with that name. */
    public function addLevel(User $by, string $orgId, string $name): string
    {
        $this->needManage($by, $orgId);

        return $this->levelId($orgId, $name);
    }

    /** W-1097 to W-1099: do the levels carry a lock, a cost text and a badge on this box? Only a true answer is kept. */
    public function factsReady(): bool
    {
        if (self::$facts && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$facts = $this->ready() && Schema::hasColumn('org_member_levels', 'locked_at');
    }

    /**
     * The levels with what a person who wants to join reads: the cost text, the badge and the lock.
     *
     * @return list<array{id: string, name: string, locked: bool, cost_text: ?string, badge: ?string}>
     */
    public function levelFacts(string $orgId): array
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return [];
        }
        $facts = $this->factsReady();

        return DB::table('org_member_levels')->where('organization_id', $orgId)->orderBy('position')->orderBy('name')->limit(self::MAX_LEVELS)
            ->get($facts ? ['id', 'name', 'locked_at', 'cost_text', 'badge'] : ['id', 'name'])
            ->map(fn ($l) => ['id' => (string) $l->id, 'name' => (string) $l->name, 'locked' => $facts && $l->locked_at !== null,
                'cost_text' => $facts && $l->cost_text !== null ? (string) $l->cost_text : null, 'badge' => $facts && $l->badge !== null ? (string) $l->badge : null])->values()->all();
    }

    /**
     * An officer changes a level: its lock (W-1098), its cost text (W-1099), its badge (W-1097).
     * Only the keys given are changed. A lock stops new members; the present members stay.
     *
     * @param  array{locked?: bool, cost_text?: ?string, badge?: ?string}  $in
     */
    public function saveLevel(User $by, string $orgId, string $levelId, array $in): void
    {
        $this->needManage($by, $orgId);
        if (! $this->factsReady()) {
            throw new SiteRefused(__('This box is not ready for that yet.'));
        }
        $level = Str::isUuid($levelId) ? DB::table('org_member_levels')->where('organization_id', $orgId)->where('id', strtolower($levelId))->first() : null;
        if ($level === null) {
            throw new SiteRefused(__('That level was not found.'));
        }
        $set = [];
        if (array_key_exists('locked', $in)) {
            $set['locked_at'] = $in['locked'] ? ($level->locked_at ?? now()) : null;
        }
        if (array_key_exists('cost_text', $in)) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['cost_text'] ?? '')));
            if (mb_strlen($text) > self::MAX_COST_TEXT) {
                throw new SiteRefused(trans_choice('{1} Write the cost in :max_cost_text character or fewer.|[2,*] Write the cost in :max_cost_text characters or fewer.', self::MAX_COST_TEXT, ['max_cost_text' => self::MAX_COST_TEXT]));
            }
            $set['cost_text'] = $text !== '' ? $text : null;
        }
        if (array_key_exists('badge', $in)) {
            $badge = (string) ($in['badge'] ?? '');
            if ($badge !== '' && ! in_array($badge, self::BADGES, true)) {
                throw new SiteRefused(__('Choose a badge from the list.'));
            }
            $set['badge'] = $badge !== '' ? $badge : null;
        }
        if ($set !== []) {
            DB::table('org_member_levels')->where('id', $level->id)->update($set + ['updated_at' => now()]);
        }
    }

    /** The most members one read of the officer's list returns. */
    public const MEMBER_ROWS = 50;

    /**
     * W-1104: the active members with their level, for an officer who moves one to another level. A
     * name narrows the list. One read inside the members of the organization.
     *
     * @return array{members: list<array{user_id: string, name: string, level_id: ?string}>, more: bool}
     */
    public function levelMembers(User $by, string $orgId, string $q = ''): array
    {
        $this->needManage($by, $orgId);
        $q = mb_strtolower(trim($q));
        $rows = DB::table('org_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.organization_id', $orgId)->where('m.kind', 'member')
            ->where('m.status', 'active')->whereNull('m.deleted_at')
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
                $w->where(fn ($x) => $x->whereRaw("lower(u.name) like ? escape '!'", [$like])->orWhereRaw("lower(u.display_name) like ? escape '!'", [$like]));
            })
            ->orderBy('u.name')->limit(self::MEMBER_ROWS + 1)->get(['m.user_id', 'm.level_id', 'u.name', 'u.display_name']);

        return ['more' => $rows->count() > self::MEMBER_ROWS, 'members' => $rows->take(self::MEMBER_ROWS)->map(fn ($r) => ['user_id' => (string) $r->user_id,
            'name' => (string) ($r->display_name ?: $r->name), 'level_id' => $r->level_id !== null ? (string) $r->level_id : null])->values()->all()];
    }

    /** W-1098: an officer moves a member to a level, or to no level. A locked level takes no new member. */
    public function setMemberLevel(User $by, string $orgId, string $userId, ?string $levelId): void
    {
        $this->needManage($by, $orgId);
        if ($levelId !== null && $this->levelName($orgId, $levelId) === null) {
            throw new SiteRefused(__('That level was not found.'));
        }
        $m = Str::isUuid($userId) ? DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', strtolower($userId))->where('kind', 'member')
            ->where('status', 'active')->whereNull('deleted_at')->first(['id', 'level_id']) : null;
        if ($m === null) {
            throw new SiteRefused(__('That person is not a member.'));
        }
        $levelId = $levelId !== null ? strtolower($levelId) : null;
        if ((string) $m->level_id === (string) $levelId) {
            return;
        }
        $this->needOpen($levelId);
        DB::table('org_memberships')->where('id', $m->id)->update(['level_id' => $levelId, 'updated_at' => now()]);
        app(OrgMemberReport::class)->moved($orgId, $m->level_id !== null ? (string) $m->level_id : null, $levelId);
        \App\Services\Organizations\Discord\DiscordRoleSignal::changed($orgId, strtolower($userId)); // W-1106: the Discord role follows the level
        \App\Services\Payments\DuesSignal::changed((string) $m->id); // W-1104: the dues of the old level end
    }

    /**
     * W-1101: a member leaves, with a reason in their own words when they want. The membership
     * ends as "resigned"; the words are kept beside it for the officers.
     */
    public function leave(User $u, string $orgId, ?string $note): void
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        $note = trim((string) $note);
        if (mb_strlen($note) > self::MAX_LEAVE_NOTE) {
            throw new SiteRefused(trans_choice('{1} Write the reason in :max_leave_note character or fewer.|[2,*] Write the reason in :max_leave_note characters or fewer.', self::MAX_LEAVE_NOTE, ['max_leave_note' => self::MAX_LEAVE_NOTE]));
        }
        $m = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', (string) $u->getKey())->where('kind', 'member')
            ->where('status', 'active')->whereNull('deleted_at')->first(['id', 'level_id']);
        if ($m === null) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        $seats = app(OrgSeatGroups::class);
        $group = $seats->mine($u, $orgId);
        if ($group !== null && $group['used'] > 0) {
            throw new SiteRefused(__('You hold seats that are given to others. Take them back first.'));
        }
        $set = ['status' => 'ended', 'ended_at' => now(), 'end_reason' => 'resigned', 'updated_at' => now()];
        if ($note !== '' && Schema::hasColumn('org_memberships', 'leave_note')) {
            $set['leave_note'] = $note;
        }
        DB::transaction(function () use ($m, $set, $orgId, $seats) {
            DB::table('org_memberships')->where('id', $m->id)->update($set);
            app(OrgMemberReport::class)->left($orgId, $m->level_id !== null ? (string) $m->level_id : null);
            $seats->membershipEnded((string) $m->id); // W-1095: a member on a seat who leaves makes the seat free again
        });
        app(\App\Services\RoleService::class)->flushUser((string) $u->getKey());
        \App\Services\Organizations\Discord\DiscordRoleSignal::changed($orgId, (string) $u->getKey()); // W-1106
        \App\Services\Payments\DuesSignal::changed((string) $m->id); // W-1104
    }

    /**
     * W-1101: the reasons members wrote on leaving, newest first, for an officer. Read by the
     * organization and the day the membership ended, at most 50 at a time.
     *
     * @return list<array{name: string, ended_at: string, note: string}>
     */
    public function leaveNotes(User $by, string $orgId): array
    {
        $this->needManage($by, $orgId);
        if (! Schema::hasColumn('org_memberships', 'leave_note')) {
            return [];
        }
        $rows = DB::table('org_memberships')->where('organization_id', $orgId)->where('status', 'ended')->whereNotNull('leave_note')
            ->orderByDesc('ended_at')->limit(50)->get(['user_id', 'ended_at', 'leave_note']);
        $names = $rows->isEmpty() ? collect() : DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique()->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return $rows->map(fn ($r) => ['name' => (string) (($names[$r->user_id]->display_name ?? null) ?: ($names[$r->user_id]->name ?? '')),
            'ended_at' => (string) \Illuminate\Support\Carbon::parse($r->ended_at)->toIso8601String(), 'note' => (string) $r->leave_note])->values()->all();
    }

    /** W-1098: refuses a level that is locked. */
    private function needOpen(?string $levelId): void
    {
        if ($levelId === null || ! $this->factsReady()) {
            return;
        }
        $level = DB::table('org_member_levels')->where('id', $levelId)->first(['name', 'locked_at']);
        if ($level !== null && $level->locked_at !== null) {
            throw new SiteRefused(__('The level :name is locked. It takes no new member.', ['name' => $level->name]));
        }
    }

    /**
     * Imports a member list. One line per person, with a header line that names the email
     * column and, when the organization uses levels, the level column. A level the organization
     * does not have yet is made. A line read again (a second run of the same file) changes
     * nothing but the level. Committed every CHUNK lines.
     *
     * @param  callable(int, string): void|null  $progress
     * @return array{offered: int, updated: int, levels_made: list<string>, bad_lines: list<array{line: int, why: string}>, lines: int}
     */
    public function importCsv(User $by, string $orgId, string $path, ?callable $progress = null): array
    {
        $this->needManage($by, $orgId);
        $fh = @fopen($path, 'r');
        if ($fh === false) {
            throw new SiteRefused(__('The member list could not be read.'));
        }
        $out = ['offered' => 0, 'updated' => 0, 'levels_made' => [], 'bad_lines' => [], 'lines' => 0];
        try {
            $header = fgetcsv($fh, 0, ',', '"', '');
            if (! is_array($header)) {
                throw new SiteRefused(__('The member list is empty.'));
            }
            $header = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
            $emailAt = $this->column($header, self::EMAIL_COLUMNS);
            $levelAt = $this->column($header, self::LEVEL_COLUMNS);
            if ($emailAt === null) {
                throw new SiteRefused(__('The first line of the member list must name the email column.'));
            }
            $before = array_column($this->levels($orgId), 'name');
            $line = 1;
            $chunk = [];
            while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                $line++;
                if ($line - 1 > self::MAX_LINES) {
                    $out['bad_lines'][] = ['line' => $line, 'why' => trans_choice('{1} a list holds up to :max line; the rest was not read|[2,*] a list holds up to :max lines; the rest was not read', self::MAX_LINES, ['max' => self::MAX_LINES])];
                    break;
                }
                if ($row === [null] || $row === []) {
                    continue;
                }
                $chunk[] = [$line, $row];
                if (count($chunk) >= self::CHUNK) {
                    $this->chunk($by, $orgId, $chunk, $emailAt, $levelAt, $out);
                    $chunk = [];
                    if ($progress !== null) {
                        $progress($out['lines'], __('lines read'));
                    }
                }
            }
            if ($chunk !== []) {
                $this->chunk($by, $orgId, $chunk, $emailAt, $levelAt, $out);
                if ($progress !== null) {
                    $progress($out['lines'], __('lines read'));
                }
            }
            $out['levels_made'] = array_values(array_diff(array_column($this->levels($orgId), 'name'), $before));
        } finally {
            fclose($fh);
        }

        return $out;
    }

    /** @param  list<array{0: int, 1: array}>  $chunk */
    private function chunk(User $by, string $orgId, array $chunk, int $emailAt, ?int $levelAt, array &$out): void
    {
        DB::transaction(function () use ($by, $orgId, $chunk, $emailAt, $levelAt, &$out) {
            foreach ($chunk as [$line, $row]) {
                $out['lines']++;
                $email = strtolower(trim((string) ($row[$emailAt] ?? '')));
                if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $out['bad_lines'][] = ['line' => $line, 'why' => __('no valid email address')];

                    continue;
                }
                $levelName = $levelAt === null ? '' : trim((string) ($row[$levelAt] ?? ''));
                $levelId = $levelName === '' ? null : $this->levelId($orgId, $levelName);
                $hash = self::hash($email);
                $offer = DB::table('org_member_offers')->where('organization_id', $orgId)->where('email_hash', $hash)->first();
                // W-1098: a locked level takes no new member. A line that keeps a person at the level they have changes nothing.
                if ($levelId !== null && ($offer === null || (string) $offer->level_id !== $levelId) && $this->isLocked($levelId)) {
                    $out['bad_lines'][] = ['line' => $line, 'why' => __('the level :level is locked and takes no new member', ['level' => $levelName])];

                    continue;
                }
                if ($offer === null) {
                    DB::table('org_member_offers')->insert([
                        'id' => (string) Str::uuid(), 'organization_id' => $orgId, 'email' => Crypt::encryptString($email), 'email_hash' => $hash,
                        'level_id' => $levelId, 'state' => 'offered', 'imported_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $out['offered']++;

                    continue;
                }
                DB::table('org_member_offers')->where('id', $offer->id)->update(['level_id' => $levelId, 'updated_at' => now()]);
                if ((string) $offer->state === 'accepted') {
                    // The person is a member already: the list changes the level of the membership.
                    $userIds = DB::table('users')->where('email', $email)->limit(1)->pluck('id');
                    foreach (DB::table('org_memberships')->where('organization_id', $orgId)->whereIn('user_id', $userIds)->where('status', 'active')
                        ->whereNull('deleted_at')->limit(3)->get(['id', 'level_id', 'user_id']) as $m) {
                        DB::table('org_memberships')->where('id', $m->id)->update(['level_id' => $levelId, 'updated_at' => now()]);
                        \App\Services\Organizations\Discord\DiscordRoleSignal::changed($orgId, (string) $m->user_id); // W-1106
                        \App\Services\Payments\DuesSignal::changed((string) $m->id); // W-1104
                        app(OrgMemberReport::class)->moved($orgId, $m->level_id !== null ? (string) $m->level_id : null, $levelId);
                    }
                }
                $out['updated']++;
            }
        });
    }

    /**
     * The open offers for the person who is signed in. One read by the hash of their address.
     *
     * @return list<array{id: string, organization: string, organization_id: string, level: ?string}>
     */
    public function offersFor(User $u): array
    {
        if (! $this->ready() || trim((string) $u->email) === '') {
            return [];
        }
        $rows = DB::table('org_member_offers as o')->join('organizations as g', 'g.id', '=', 'o.organization_id')
            ->leftJoin('org_member_levels as l', 'l.id', '=', 'o.level_id')
            ->where('o.email_hash', self::hash((string) $u->email))->where('o.state', 'offered')->whereNull('g.deleted_at')
            ->orderBy('o.created_at')->limit(50)->get(['o.id', 'g.id as org_id', 'g.name as org_name', 'l.name as level_name']);

        return $rows->map(fn ($r) => ['id' => (string) $r->id, 'organization' => (string) $r->org_name, 'organization_id' => (string) $r->org_id,
            'level' => $r->level_name !== null ? (string) $r->level_name : null])->values()->all();
    }

    /** The person accepts an offer: the membership is written, active, at the level of the offer. */
    public function accept(User $u, string $offerId): string
    {
        $offer = $this->offer($u, $offerId);
        $orgId = (string) $offer->organization_id;

        // W-1095: the offer of a seat puts the membership on that seat, when the group still has the seat.
        $seat = isset($offer->seat_group_id) && $offer->seat_group_id !== null ? (string) $offer->seat_group_id : null;
        $onSeat = $seat !== null ? ['seat_group_id' => $seat] : [];

        return DB::transaction(function () use ($u, $offer, $orgId, $seat, $onSeat) {
            $uid = (string) $u->getKey();
            $have = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $uid)->where('kind', 'member')
                ->whereIn('status', ['active', 'applied'])->whereNull('deleted_at')->first(['id', 'status', 'level_id']);
            $level = $offer->level_id !== null ? (string) $offer->level_id : null;
            // W-1098: a locked level takes no new member. A member who is at the level already stays.
            if ($have === null || (string) $have->status !== 'active' || (string) $have->level_id !== (string) $level) {
                $this->needOpen($level);
            }
            $report = app(OrgMemberReport::class);
            if ($have !== null) {
                DB::table('org_memberships')->where('id', $have->id)->update([
                    'status' => 'active', 'accepted_at' => now(), 'accepted_by_user_id' => (string) $offer->imported_by, 'level_id' => $offer->level_id, 'updated_at' => now(),
                ] + $onSeat);
                $id = (string) $have->id;
                (string) $have->status === 'active' ? $report->moved($orgId, $have->level_id !== null ? (string) $have->level_id : null, $level) : $report->joined($orgId, $level);
            } else {
                $id = (string) Str::uuid();
                DB::table('org_memberships')->insert([
                    'id' => $id, 'organization_id' => $orgId, 'user_id' => $uid, 'kind' => 'member', 'status' => 'active',
                    'applied_at' => now(), 'accepted_at' => now(), 'accepted_by_user_id' => (string) $offer->imported_by,
                    'level_id' => $offer->level_id, 'created_at' => now(), 'updated_at' => now(),
                ] + $onSeat);
                $report->joined($orgId, $level);
            }
            DB::table('org_member_offers')->where('id', $offer->id)->update(['state' => 'accepted', 'answered_at' => now(), 'updated_at' => now()]);
            if ($seat !== null) {
                app(OrgSeatGroups::class)->seated((string) $offer->id, $uid, $id);
            }
            app(OrgReferrals::class)->joined($id); // W-1105
            \App\Services\Organizations\Discord\DiscordRoleSignal::changed($orgId, $uid); // W-1106
            \App\Services\Payments\DuesSignal::changed($id); // W-1104

            return $id;
        });
    }

    public function decline(User $u, string $offerId): void
    {
        $offer = $this->offer($u, $offerId);
        DB::table('org_member_offers')->where('id', $offer->id)->update(['state' => 'declined', 'answered_at' => now(), 'updated_at' => now()]);
        if (isset($offer->seat_group_id) && $offer->seat_group_id !== null) {
            app(OrgSeatGroups::class)->freed((string) $offer->id); // W-1095: the seat is free again
        }
    }

    /**
     * Is the person an active member of the organization, at the level when one is named? One
     * read by the organization and the person.
     */
    public function isMember(?string $userId, string $orgId, ?string $levelId = null): bool
    {
        if ($userId === null || ! Str::isUuid($orgId) || ! Schema::hasTable('org_memberships')) {
            return false;
        }
        $q = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('status', 'active')->whereNull('deleted_at');
        if ($levelId !== null) {
            if (! Schema::hasColumn('org_memberships', 'level_id')) {
                return false;
            }
            $q->where('level_id', $levelId);
        }

        return $q->exists();
    }

    /** W-1098: is the level locked? */
    public function isLocked(string $levelId): bool
    {
        return $this->factsReady() && Str::isUuid($levelId) && DB::table('org_member_levels')->where('id', $levelId)->whereNotNull('locked_at')->exists();
    }

    /** The name of a level of the organization, or null. */
    public function levelName(string $orgId, string $levelId): ?string
    {
        if (! $this->ready() || ! Str::isUuid($levelId)) {
            return null;
        }
        $name = DB::table('org_member_levels')->where('organization_id', $orgId)->where('id', $levelId)->value('name');

        return $name === null ? null : (string) $name;
    }

    public static function hash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    private function offer(User $u, string $offerId): object
    {
        $offer = $this->ready() && Str::isUuid($offerId) ? DB::table('org_member_offers')->where('id', strtolower($offerId))->first() : null;
        if ($offer === null || ! hash_equals((string) $offer->email_hash, self::hash((string) $u->email)) || (string) $offer->state !== 'offered') {
            throw new SiteRefused(__('That offer was not found.'));
        }

        return $offer;
    }

    private function levelId(string $orgId, string $name): string
    {
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 60);
        if ($name === '') {
            throw new SiteRefused(__('Write the name of the level.'));
        }
        $id = DB::table('org_member_levels')->where('organization_id', $orgId)->where('name', $name)->value('id');
        if ($id !== null) {
            return (string) $id;
        }
        $count = DB::table('org_member_levels')->where('organization_id', $orgId)->count();
        if ($count >= self::MAX_LEVELS) {
            throw new SiteRefused(trans_choice('{1} An organization keeps up to :max_levels level.|[2,*] An organization keeps up to :max_levels levels.', self::MAX_LEVELS, ['max_levels' => self::MAX_LEVELS]));
        }
        $id = (string) Str::uuid();
        DB::table('org_member_levels')->insert(['id' => $id, 'organization_id' => $orgId, 'name' => $name, 'position' => $count, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function column(array $header, array $names): ?int
    {
        foreach ($header as $i => $h) {
            if (in_array($h, $names, true)) {
                return (int) $i;
            }
        }

        return null;
    }

    private function needManage(User $by, string $orgId): void
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for membership levels yet.'));
        }
        if (! $this->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }
}
