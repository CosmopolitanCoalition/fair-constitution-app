<?php

namespace App\Console\Commands;

use App\Services\Auth\AccountClosure;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * Closes one account from the console of the node, or marks the person as deceased.
 *
 *   php artisan account:close person@example.test
 *   php artisan account:close person@example.test --deceased
 *
 * The person's households pass to the successor they named. The account no longer signs in.
 * The account and its records are kept.
 */
class AccountCloseCommand extends Command
{
    protected $signature = 'account:close
                            {email : The email address of the account}
                            {--deceased : Mark the person as deceased}
                            {--force : Do not ask before closing}';

    protected $description = 'Close an account, or mark the person as deceased. Their households pass to the named successor.';

    public function handle(AccountClosure $closure): int
    {
        $person = RealPeople::byEmail((string) $this->argument('email'));
        if (! $person) {
            $this->error('No account on this node has that email address.');

            return self::FAILURE;
        }
        $status = $this->option('deceased') ? 'deceased' : 'closed';
        if (! $this->option('force') && ! $this->confirm("Set the account {$person->email} to {$status}? The person will no longer sign in.")) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        $done = $closure->close((string) $person->id, $status);
        if (! $done['changed']) {
            $this->line("The account is already {$done['status']}. Nothing was changed.");

            return self::SUCCESS;
        }
        $this->info("The account is now {$status}. Sessions ended: {$done['sessions_ended']}.");
        foreach ($done['households'] as $h) {
            $line = match ($h['outcome']) {
                'passed_on' => "Household {$h['household_id']}: the head role passed to {$h['head_user_id']}.",
                'closed' => "Household {$h['household_id']}: closed. It had no other member.",
                'no_head' => "Household {$h['household_id']}: it has no head now. Its other members are children or guests.",
                default => "Household {$h['household_id']}: the person left.",
            };
            $this->line($line);
            if ($h['registration_problem'] !== null) {
                $this->warn("  The registration of this household was not changed: {$h['registration_problem']}");
                $this->line("  To repair it: php artisan household:appoint-head {$h['household_id']} <email of an adult member>");
            }
        }

        return self::SUCCESS;
    }
}
