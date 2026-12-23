<?php

namespace App\Console\Commands;

use App\Services\Node\PublicAccess;
use App\Support\SecretInput;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * W-0539 - stores the tunnel token and the public address of this box without the page
 * "Reach this node from outside". The token comes on standard input by a pipe. It is sealed in the
 * vault under the node operator, the same way the page does it, and the box then starts the tunnel
 * by its host step. The token is never printed, never logged and never an argument.
 */
class NodeTunnelTokenInCommand extends Command
{
    protected $signature = 'node:tunnel-token-in {host : The public address, for example home.example.org}
        {--operator= : The email of the node operator who owns the token. Needed when the box has more than one}';

    protected $description = 'Store the tunnel token from standard input and the public address of this box';

    public function handle(PublicAccess $access, SecretInput $input): int
    {
        if (! $access->ready()) {
            $this->error('Run the database update first.');

            return self::FAILURE;
        }
        if ($input->isTerminal()) {
            $this->error('Send the token by a pipe on standard input. It is not typed here and it is never an argument.');

            return self::FAILURE;
        }

        $email = trim((string) $this->option('operator'));
        $q = DB::table('users')->where('is_operator', true)->whereNull('deleted_at');
        if ($email !== '') {
            $q->where('email', $email);
        }
        // Two rows at most are read: one is the answer, two means the choice is not clear.
        $operators = $q->orderBy('created_at')->limit(2)->pluck('id')->all();
        if (count($operators) !== 1) {
            $this->error($operators === [] ? 'No node operator was found.' : 'This box has more than one node operator. Name one with --operator.');

            return self::FAILURE;
        }

        $token = $input->read();
        if ($token === '') {
            $this->error('Nothing came on standard input.');

            return self::FAILURE;
        }
        try {
            $access->save((string) $operators[0], ['method' => 'tunnel', 'host' => (string) $this->argument('host'), 'token' => $token]);
        } catch (ValidationException $e) {
            $this->error((string) collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }
        $this->info('The tunnel token is stored and the address is saved. The box starts the tunnel by itself. Check it on the page "Reach this node from outside".');

        return self::SUCCESS;
    }
}
