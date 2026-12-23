<?php

namespace App\Console\Commands;

use App\Console\Concerns\GuardsSyntheticData;
use App\Models\User;
use App\Services\Dev\RoleUsers;
use App\Services\RoleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * demo:role-users - one test user per role, for the test harness of the desk (plan item
 * PLAN-user-types, row W-0795).
 *
 *   php artisan demo:role-users --list
 *   php artisan demo:role-users --out=/tmp/x                    the made-up person of each role
 *   php artisan demo:role-users --fill --out=/tmp/x             and first make the missing records through the forms
 *   php artisan demo:role-users --kinds=speaker,judge --place=<slug or id> --out=/tmp/x
 *
 * It takes a made-up person who holds the role, gives that person a new random password, and writes
 * one line per kind to a new file of mode 600: kind, sign-in name, password, roles, separated by
 * tabs. scripts/ops/fleet/box_test_users.sh runs it and moves the lines to ~/.statecraft-test-users.
 * The output of the command holds no sign-in name and no password.
 *
 * It runs on a demo class box only (scale_demo or sandbox). A live box refuses it.
 */
final class DemoRoleUsersCommand extends Command
{
    use GuardsSyntheticData;

    protected $signature = 'demo:role-users
        {--list : Print the kinds and their roles, and stop}
        {--kinds= : Only these kinds, with commas}
        {--place= : The place (slug or id) the people come from first}
        {--fill : Make the missing records through the forms first}
        {--out= : The new file for the sign-in lines (mode 600)}';

    protected $description = 'Take one made-up person per role as a test user, on a demo class box only.';

    public function handle(RoleUsers $people, RoleService $roles): int
    {
        if ($this->option('list')) {
            foreach (RoleUsers::kinds() as $kind) {
                $this->line($kind."\t".(RoleUsers::KINDS[$kind] ?? 'household').(in_array($kind, RoleUsers::FILLABLE, true) ? "\tfill" : ''));
            }

            return self::SUCCESS;
        }
        if (! $this->guardSyntheticData()) {
            return self::FAILURE;
        }
        $kinds = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('kinds'))))) ?: RoleUsers::kinds();
        if ($unknown = array_diff($kinds, RoleUsers::kinds())) {
            $this->error('Unknown kind: '.implode(', ', $unknown).'. See --list.');

            return self::INVALID;
        }
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('Name the file for the sign-in lines with --out. They are not printed.');

            return self::INVALID;
        }
        $place = $people->place($this->option('place'));
        if ($place === null) {
            $this->error('No place was found in the time of one lookup. Name one with --place=<slug>.');

            return self::FAILURE;
        }
        $this->line("place\t{$place->name} ({$place->slug})");

        $found = $people->adopt($kinds, (string) $place->id);
        $before = array_keys($found);
        if ($this->option('fill') && ($missing = array_values(array_diff($kinds, $before))) !== []) {
            $people->fill($missing, (string) $place->id);
            $found = $people->adopt($kinds, (string) $place->id);
        }

        // The file is new and belongs to this run only: an existing file or link is refused.
        $old = umask(0077);
        $file = @fopen($out, 'x');
        umask($old);
        if ($file === false) {
            $this->error('The file for the sign-in lines exists already or cannot be made.');

            return self::FAILURE;
        }
        chmod($out, 0600);
        foreach ($kinds as $kind) {
            $user = $found[$kind] ?? null;
            if ($user === null) {
                $this->line("{$kind}\tnone\t".($people->why[$kind] ?? 'nobody on this box holds it'));

                continue;
            }
            $roles->flushUser((string) $user->getKey());
            $held = implode(',', $roles->rolesFor($user));
            $secret = $this->newSecret($user);
            fwrite($file, implode("\t", [$kind, $user->email, $secret, $held])."\n");
            $this->line("{$kind}\t".(in_array($kind, $before, true) ? 'found' : 'made')."\t{$held}");
        }
        fclose($file);
        $this->line('total'."\t".count($found).' of '.count($kinds));

        return self::SUCCESS;
    }

    /** A random password on a made-up person. The person must be made up: checked again at the write. */
    private function newSecret(User $user): string
    {
        if (! RoleUsers::madeUp($user)) {
            throw new \LogicException('A test user is a made-up person.');
        }
        $secret = 'Dt1!'.bin2hex(random_bytes(24));
        DB::transaction(fn () => $user->forceFill(['password' => $secret, 'email_verified_at' => $user->email_verified_at ?? now(), 'terms_accepted_at' => $user->terms_accepted_at ?? now()])->save());

        return $secret;
    }
}
