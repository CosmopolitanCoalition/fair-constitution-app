<?php

namespace App\Console\Commands;

use App\Services\Account\AccountClose;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lane account-close-export (W-0651): the operator reopens a closed account at the person's request.
 *
 *   php artisan account:reopen person@example.test --reason="Asked on 2027-01-10 by phone"
 *
 * It works only inside the waiting period, before the private rows are removed. The act is recorded
 * with the reason. The person signs in again; their households do not come back by themselves.
 */
class AccountReopenCommand extends Command
{
    protected $signature = 'account:reopen
                            {email : The email address of the closed account}
                            {--reason= : Why the account is reopened, for example when the person asked}
                            {--by= : The email address of the operator who reopens it}';

    protected $description = 'Reopen a closed account at the person\'s request, inside the waiting period.';

    public function handle(AccountClose $close): int
    {
        // A closed account is a real person. The email lookup rides the unique email index.
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $userId = DB::table('users')->where('email', $email)->value('id');
        if ($userId === null) {
            $this->error('No account on this node has that email address.');

            return self::FAILURE;
        }
        $by = $this->option('by') ? DB::table('users')->where('email', mb_strtolower(trim((string) $this->option('by'))))->where('is_operator', true)->value('id') : null;
        if ($this->option('by') && $by === null) {
            $this->error('The --by address is not an operator of this node.');

            return self::FAILURE;
        }
        $problem = $close->reopen((string) $userId, $by !== null ? (string) $by : null, (string) $this->option('reason'));
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->info('The account is open again. The person can sign in.');

        return self::SUCCESS;
    }
}
