<?php

namespace App\Console\Commands;

use App\Services\Auth\SecretTries;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane sec-signin (W-0655): the check for the operator's live sign-in run (docs/operations/SECURITY_RUN.md).
 * Prints the limit of each place a secret is tried, and the wrong tries and refusals of the last hours.
 * It reads only: it changes nothing and sends nothing off the node.
 *
 *   php artisan signin:check
 *   php artisan signin:check --hours=2
 */
class SignInCheckCommand extends Command
{
    /** The places a secret is tried that use the shared counts. */
    private const KINDS = ['password', 'operator_password', 'second_factor', 'second_factor_step', 'password_check', 'reset_link', 'passkey', 'api_key', 'app_password', 'pairing_code', 'hook_secret', 'oidc_client'];

    protected $signature = 'signin:check {--hours=24 : How many hours of records to count}';

    protected $description = 'Show the limits on wrong sign-in tries and the tries recorded lately';

    public function handle(SecretTries $tries): int
    {
        $rows = [];
        foreach (self::KINDS as $kind) {
            $l = $tries->limits($kind);
            $rows[] = [$kind, $l['pair']['tries'].' in '.$l['pair']['seconds'].' s', $l['subject']['tries'].' in '.$l['subject']['seconds'].' s',
                $l['share']['tries'], $l['address']['tries'].' in '.$l['address']['seconds'].' s'];
        }
        $this->table(['Place', 'Account and address', 'Account, every address', 'One address adds at most', 'One address, every account'], $rows);

        if (! Schema::hasTable('sign_in_tries')) {
            $this->warn('The table sign_in_tries is missing. Run the migrations.');

            return self::FAILURE;
        }
        $hours = max(1, (int) $this->option('hours'));
        // The created_at index bounds this read to the last hours.
        $counts = DB::table('sign_in_tries')->where('created_at', '>=', now()->subHours($hours))
            ->select('kind', 'outcome', DB::raw('count(*) as n'))->groupBy('kind', 'outcome')->orderBy('kind')->get()
            ->map(fn ($r) => [$r->kind, $r->outcome, (int) $r->n])->all();
        $this->line('');
        $this->line("Records of the last $hours hours:");
        $counts === [] ? $this->line('No wrong tries.') : $this->table(['Place', 'Outcome', 'Count'], $counts);

        return self::SUCCESS;
    }
}
