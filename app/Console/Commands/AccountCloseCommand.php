<?php

namespace App\Console\Commands;

use App\Services\Account\AccountClose;
use App\Support\RealPeople;
use Illuminate\Console\Command;

/**
 * Closes one account from the console of the node, or marks the person as deceased.
 *
 *   php artisan account:close person@example.test
 *   php artisan account:close person@example.test --deceased
 *
 * The close is the same as the close on the person's My data page (AccountClose): the person's
 * households pass to the successor they named, roles are vacated, keys and shared credentials end,
 * and the account no longer signs in. The private rows are kept for the waiting period.
 */
class AccountCloseCommand extends Command
{
    protected $signature = 'account:close
                            {email : The email address of the account}
                            {--deceased : Mark the person as deceased}
                            {--force : Do not ask before closing}';

    protected $description = 'Close an account, or mark the person as deceased. Their households pass to the named successor.';

    public function handle(AccountClose $close): int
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

        $done = $close->close((string) $person->id, $status);
        if ($done['held'] !== []) {
            $this->error('The account was not closed. The person is the agent of these organizations. Name a new agent or close each one first:');
            foreach ($done['held'] as $org) {
                $this->line("  {$org['name']} ({$org['id']})");
            }

            return self::FAILURE;
        }
        if (! $done['changed']) {
            $this->line("The account is already {$done['status']}. Nothing was changed.");

            return self::SUCCESS;
        }
        $report = $done['report'];
        $this->info("The account is now {$status}. Sessions ended: {$report['sessions_ended']}. Keys ended: {$report['access']['keys']}. Devices removed: {$report['access']['devices']}.");
        $this->line("Shared keys ended: {$report['credentials']['ended']}. Copies on other boxes stopped: {$report['copies']['stopped']}.");
        $roles = $report['roles'];
        $this->line("Roles vacated: board seats {$roles['board_seats']}, staff tasks {$roles['staff_tasks']}, memberships {$roles['memberships']}, worker rows {$roles['workers']}, legislature seats {$roles['legislature_seats']}.");
        foreach ($roles['problems'] as $problem) {
            $this->warn("  Not vacated: {$problem}");
        }
        foreach ($report['households'] as $h) {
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
        $this->line('The private data is kept for '.AccountClose::waitDays().' days. Within that time: php artisan account:reopen '.$person->email.' --reason="..."');

        return self::SUCCESS;
    }
}
