<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * tour:prove (lane T1): plays the whole grand tour headless on the database of this box.
 *
 * It is `flows:prove-practice --tour` under the name of the tour (FlowsProvePracticeCommand has the
 * contract and the proof). The lines it prints: the coverage of the tour file, one line per step
 * (pass, or the database error), one line per flow, then the steps walked, the flows covered, the
 * flows the tour cannot play and why, and that the audit chain head is unchanged.
 *
 * Safe on a live box: every step runs inside the rehearsal that practice itself uses, which always
 * rolls back.
 *
 * Usage:
 *   php artisan tour:prove
 *   php artisan tour:prove --flow=chamber-vote      # only these flows of the tour
 *   php artisan tour:prove --as=<user id or email>
 *
 * Exit code 0: every flow of the tour played and nothing stayed. 1: otherwise.
 */
class TourProveCommand extends Command
{
    protected $signature = 'tour:prove
                            {--flow=* : Only these flows of the tour}
                            {--as= : The person who watches: a user id or an email (default: an operator account, else any account)}
                            {--no-counts : sqlite only: do not count rows}';

    protected $description = 'Play the grand tour of the guided flows headless: steps walked, flows covered, audit chain head unchanged';

    public function handle(): int
    {
        $args = ['--tour' => true, '--flow' => (array) $this->option('flow')];
        if ($this->option('as') !== null) {
            $args['--as'] = $this->option('as');
        }
        if ($this->option('no-counts')) {
            $args['--no-counts'] = true;
        }
        if ($this->output->isVerbose()) {
            $args['-v'] = true;
        }

        return $this->call('flows:prove-practice', $args);
    }
}
