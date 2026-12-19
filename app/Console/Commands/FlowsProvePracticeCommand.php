<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * flows:prove-practice (lane GF2b): walks the practice of every guided flow end to end on the
 * database of this box and prints one line per flow and step: pass, or the database error.
 *
 * Safe on a live box by design (Practice/PracticeProver): every step runs inside the rehearsal
 * that practice itself uses, which always rolls back; the walk keeps its run in memory. The
 * command first proves that the rehearsal holds on this box and refuses to walk when it does not.
 * It then reads the head of the audit chain and the row counts of the tables the sample worlds
 * write, before and after, and compares them.
 *
 * Usage:
 *   php artisan flows:prove-practice
 *   php artisan flows:prove-practice --flow=chamber-vote --flow=court-hearing
 *   php artisan flows:prove-practice --as=<user id or email>   # the person who practises
 *   php artisan flows:prove-practice --count-seconds=60        # the time limit of one row count
 *   php artisan flows:prove-practice --no-counts               # the chain head only
 *
 * Exit code 0: every step passed and nothing stayed. 1: a step failed, the rehearsal does not
 * hold, or a count or the chain head differs. On a box in use a count may differ because a
 * person wrote a row meanwhile: run it again at a quiet time to tell the two apart.
 */
class FlowsProvePracticeCommand extends Command
{
    protected $signature = 'flows:prove-practice
                            {--flow=* : Only these flows (default: every flow with a practice mode)}
                            {--as= : The person who practises: a user id or an email (default: an operator account, else any account)}
                            {--count-seconds=30 : The time limit of the row count of one table}
                            {--no-counts : Do not count rows; compare the audit chain head only}';

    protected $description = 'Walk the practice of every guided flow on this database inside the rolled-back rehearsal; one line per step';

    public function handle(PracticeProver $prover): int
    {
        if (! FlowRuns::available()) {
            $this->error('This box has not run its database update yet (no flow_runs table).');

            return self::FAILURE;
        }
        $person = $this->person();
        if ($person === null) {
            $this->error('No account to practise as. Make an account first, or name one with --as.');

            return self::FAILURE;
        }
        $this->line('Database: '.DB::connection()->getDriverName().'. Practising as account '.$person->getKey().'.');

        // The guard: no walk unless a rehearsal is proven to hold on this box.
        $faults = $prover->guard();
        if ($faults !== []) {
            foreach ($faults as $f) {
                $this->error('GUARD  '.$f);
            }
            $this->error('The rehearsal guard is not active. Nothing was walked.');

            return self::FAILURE;
        }
        $this->info('GUARD  the rehearsal holds: a sample row written inside it is gone after it.');

        $flows = $prover->practiceFlows();
        $only = array_values(array_filter((array) $this->option('flow')));
        foreach ($only as $id) {
            if (! isset($flows[$id])) {
                $this->error('No practice flow '.$id.'. The practice flows: '.implode(', ', array_keys($flows)).'.');

                return self::FAILURE;
            }
        }
        if ($only !== []) {
            $flows = array_intersect_key($flows, array_flip($only));
        }

        $seconds = max(1, (int) $this->option('count-seconds'));
        $count = ! $this->option('no-counts');
        $headBefore = $prover->chainHead();
        $this->line('Before: audit chain head '.self::head($headBefore).'.');
        $before = $count ? $this->count($prover, $seconds, 'before') : [];

        $failed = 0;
        $steps = 0;
        $started = microtime(true);
        $builds = Scenarios::$builds;
        $n = 0;
        foreach ($flows as $def) {
            $n++;
            $this->line(sprintf('-- flow %d of %d: %s', $n, count($flows), $def['id']));
            $prover->flow($def, $person, function (array $l) use (&$failed, &$steps) {
                $steps++;
                $text = sprintf('%s  %-18s %-10s %-14s %-7s %6d ms  %s', $l['ok'] ? 'PASS' : 'FAIL', $l['flow'], $l['walk'], $l['step'], $l['kind'], $l['ms'], $l['note']);
                if ($l['ok']) {
                    $this->line($text);
                } else {
                    $failed++;
                    $this->error($text);
                }
            });
        }
        $this->line(sprintf('Walked %d steps in %.1f s; %d sample worlds were built and rolled back.', $steps, microtime(true) - $started, Scenarios::$builds - $builds));

        $headAfter = $prover->chainHead();
        $this->line('After:  audit chain head '.self::head($headAfter).'.');
        $left = 0;
        if ($headAfter !== $headBefore) {
            $left++;
            $this->error('CHAIN  the audit chain head changed during the walk. A rehearsal writes no entry that stays: an entry was written by other use of the box, or practice leaked one.');
        } else {
            $this->info('CHAIN  the audit chain head is unchanged.');
        }
        if ($count) {
            $after = $this->count($prover, $seconds, 'after');
            foreach ($before as $table => $was) {
                $now = $after[$table] ?? null;
                if ($was === null && $now === null) {
                    continue;
                }
                if (! is_int($was) || ! is_int($now)) {
                    $this->warn(sprintf('COUNT  %-24s not compared (%s)', $table, is_int($was) ? (string) $now : (string) $was));
                } elseif ($was !== $now) {
                    $left++;
                    $this->error(sprintf('COUNT  %-24s %d before, %d after (%+d)', $table, $was, $now, $now - $was));
                }
            }
            if ($left === 0) {
                $this->info('COUNT  every counted table holds the same number of rows as before.');
            }
        }

        if ($failed === 0 && $left === 0) {
            $this->info('Practice is proven on this database: every step passed and nothing stayed.');

            return self::SUCCESS;
        }
        if ($failed > 0) {
            $this->error($failed.' step(s) failed.');
        }
        if ($left > 0) {
            $this->error('Something differs after the walk. On a box in use, run the command again at a quiet time: a difference that comes back is a leak.');
        }

        return self::FAILURE;
    }

    /** @return array<string, int|string|null> */
    private function count(PracticeProver $prover, int $seconds, string $when): array
    {
        $tables = PracticeProver::TABLES;
        $started = microtime(true);
        $i = 0;
        $out = $prover->counts($tables, $seconds, function (string $table, int|string|null $n) use (&$i, $tables, $when, $started) {
            $i++;
            if ($this->output->isVerbose()) {
                $this->line(sprintf('count %s %d of %d: %-24s %s (%.1f s so far)', $when, $i, count($tables), $table, $n ?? 'no such table', microtime(true) - $started));
            }
        });
        $this->line(sprintf('Counted %d tables %s the walk in %.1f s (-v lists each).', count($tables), $when, microtime(true) - $started));

        return $out;
    }

    private function person(): ?User
    {
        $as = (string) ($this->option('as') ?? '');
        if ($as !== '') {
            return Str::isUuid($as) ? User::query()->find($as) : User::query()->where('email', $as)->first();
        }

        return User::query()->where('is_operator', true)->first() ?? User::query()->first();
    }

    private static function head(?array $h): string
    {
        return $h === null ? 'none' : 'seq '.$h[0].' '.substr($h[1], 0, 12);
    }
}
