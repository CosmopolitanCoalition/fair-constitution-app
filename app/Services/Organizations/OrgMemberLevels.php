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
    /** The most lines one CSV file holds. */
    public const MAX_LINES = 20000;

    /** The most levels one organization keeps. */
    public const MAX_LEVELS = 40;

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
            throw new SiteRefused('The member list could not be read.');
        }
        $out = ['offered' => 0, 'updated' => 0, 'levels_made' => [], 'bad_lines' => [], 'lines' => 0];
        try {
            $header = fgetcsv($fh, 0, ',', '"', '');
            if (! is_array($header)) {
                throw new SiteRefused('The member list is empty.');
            }
            $header = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
            $emailAt = $this->column($header, self::EMAIL_COLUMNS);
            $levelAt = $this->column($header, self::LEVEL_COLUMNS);
            if ($emailAt === null) {
                throw new SiteRefused('The first line of the member list must name the email column.');
            }
            $before = array_column($this->levels($orgId), 'name');
            $line = 1;
            $chunk = [];
            while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                $line++;
                if ($line - 1 > self::MAX_LINES) {
                    $out['bad_lines'][] = ['line' => $line, 'why' => 'a list holds up to '.self::MAX_LINES.' lines; the rest was not read'];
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
                        $progress($out['lines'], 'lines read');
                    }
                }
            }
            if ($chunk !== []) {
                $this->chunk($by, $orgId, $chunk, $emailAt, $levelAt, $out);
                if ($progress !== null) {
                    $progress($out['lines'], 'lines read');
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
                    $out['bad_lines'][] = ['line' => $line, 'why' => 'no valid email address'];

                    continue;
                }
                $levelName = $levelAt === null ? '' : trim((string) ($row[$levelAt] ?? ''));
                $levelId = $levelName === '' ? null : $this->levelId($orgId, $levelName);
                $hash = self::hash($email);
                $offer = DB::table('org_member_offers')->where('organization_id', $orgId)->where('email_hash', $hash)->first();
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
                    DB::table('org_memberships')->where('organization_id', $orgId)->whereIn('user_id', $userIds)->where('status', 'active')
                        ->whereNull('deleted_at')->update(['level_id' => $levelId, 'updated_at' => now()]);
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

        return DB::transaction(function () use ($u, $offer, $orgId) {
            $uid = (string) $u->getKey();
            $have = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $uid)->where('kind', 'member')
                ->whereIn('status', ['active', 'applied'])->whereNull('deleted_at')->first(['id']);
            if ($have !== null) {
                DB::table('org_memberships')->where('id', $have->id)->update([
                    'status' => 'active', 'accepted_at' => now(), 'accepted_by_user_id' => (string) $offer->imported_by, 'level_id' => $offer->level_id, 'updated_at' => now(),
                ]);
                $id = (string) $have->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('org_memberships')->insert([
                    'id' => $id, 'organization_id' => $orgId, 'user_id' => $uid, 'kind' => 'member', 'status' => 'active',
                    'applied_at' => now(), 'accepted_at' => now(), 'accepted_by_user_id' => (string) $offer->imported_by,
                    'level_id' => $offer->level_id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('org_member_offers')->where('id', $offer->id)->update(['state' => 'accepted', 'answered_at' => now(), 'updated_at' => now()]);

            return $id;
        });
    }

    public function decline(User $u, string $offerId): void
    {
        $offer = $this->offer($u, $offerId);
        DB::table('org_member_offers')->where('id', $offer->id)->update(['state' => 'declined', 'answered_at' => now(), 'updated_at' => now()]);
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
            throw new SiteRefused('That offer was not found.');
        }

        return $offer;
    }

    private function levelId(string $orgId, string $name): string
    {
        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 60);
        if ($name === '') {
            throw new SiteRefused('Write the name of the level.');
        }
        $id = DB::table('org_member_levels')->where('organization_id', $orgId)->where('name', $name)->value('id');
        if ($id !== null) {
            return (string) $id;
        }
        $count = DB::table('org_member_levels')->where('organization_id', $orgId)->count();
        if ($count >= self::MAX_LEVELS) {
            throw new SiteRefused('An organization keeps up to '.self::MAX_LEVELS.' levels.');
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
            throw new SiteRefused('This box is not ready for membership levels yet.');
        }
        if (! $this->mayManage($by, $orgId)) {
            throw new SiteRefused('You do not manage the members of that organization.');
        }
    }
}
