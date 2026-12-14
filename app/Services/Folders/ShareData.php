<?php

namespace App\Services\Folders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane home-shares (W-0729): the node data that the share settings are made from. It reads only
 * the small tables: the live share sign-ins, and the households and memberships of those people.
 * The users table is read by id for the names of people with a sign-in, never scanned.
 */
class ShareData
{
    public const SETTINGS = 'folder_share_settings';

    public function __construct(private readonly SharePasswords $passwords) {}

    /**
     * The input of ShareConfig::generate().
     *
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $logins = $this->passwords->live();
        $ids = array_keys($logins);

        // The name of each person with a sign-in, for the comment of the own folder.
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'name', 'display_name']) as $u) {
                $logins[(string) $u->id]['name'] = (string) (($u->display_name ?? '') !== '' ? $u->display_name : $u->name);
            }
        }

        $households = [];
        if ($ids !== [] && Schema::hasTable('household_members') && Schema::hasTable('households')) {
            $memberships = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (DB::table('household_members')->whereIn('user_id', $chunk)->where('status', 'active')->get(['household_id', 'user_id', 'role']) as $m) {
                    $memberships[(string) $m->household_id][] = ['user_id' => (string) $m->user_id, 'role' => (string) $m->role];
                }
            }
            $settings = $this->settingsFor(array_keys($memberships));
            foreach (array_chunk(array_keys($memberships), 500) as $chunk) {
                $q = DB::table('households')->whereIn('id', $chunk);
                if (Schema::hasColumn('households', 'deleted_at')) {
                    $q->whereNull('deleted_at');
                }
                foreach ($q->get(['id', 'name']) as $h) {
                    $s = $settings[(string) $h->id] ?? self::defaults();
                    $households[] = ['id' => (string) $h->id, 'name' => (string) $h->name, 'child_write' => $s['child_write'],
                        'guest_access' => $s['guest_access'], 'members' => $memberships[(string) $h->id]];
                }
            }
        }

        return [
            'server_name' => (string) config('folders.server_name', 'statecraft'),
            'bind_address' => (string) config('folders.bind_address', '127.0.0.1'),
            'home_network' => (string) config('folders.home_network', ''),
            'root' => (string) config('folders.container_root', '/shares'),
            'group_id' => (int) config('folders.group_id', 33),
            'never_shared' => (array) config('folders.never_shared', ['locked']),
            'logins' => $logins,
            'households' => $households,
        ];
    }

    /** @return array{child_write: bool, guest_access: string} */
    public static function defaults(): array
    {
        return ['child_write' => true, 'guest_access' => 'read'];
    }

    /**
     * The share settings of these households.
     *
     * @param  list<string>  $householdIds
     * @return array<string, array{child_write: bool, guest_access: string}>
     */
    public function settingsFor(array $householdIds): array
    {
        $out = [];
        if ($householdIds === [] || ! Schema::hasTable(self::SETTINGS)) {
            return $out;
        }
        foreach (array_chunk($householdIds, 500) as $chunk) {
            foreach (DB::table(self::SETTINGS)->whereIn('household_id', $chunk)->get() as $s) {
                $out[(string) $s->household_id] = ['child_write' => (bool) $s->child_write, 'guest_access' => $s->guest_access === 'none' ? 'none' : 'read'];
            }
        }

        return $out;
    }

    /** The head of a household saves its share settings. */
    public function save(string $householdId, string $byUserId, bool $childWrite, string $guestAccess): void
    {
        $values = ['child_write' => $childWrite, 'guest_access' => $guestAccess === 'none' ? 'none' : 'read', 'updated_by' => $byUserId, 'updated_at' => now()];
        if (DB::table(self::SETTINGS)->where('household_id', $householdId)->update($values) === 0) {
            DB::table(self::SETTINGS)->insert($values + ['household_id' => $householdId, 'created_at' => now()]);
        }
    }
}
