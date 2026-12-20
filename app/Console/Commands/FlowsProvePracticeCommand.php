<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Proof\PgTransactionWitness;
use App\Services\Flows\Practice\Proof\RehearsalLedger;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Tour\FlowTour;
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
 *
 * THE PROOF THAT NOTHING STAYED (lane GF10). On PostgreSQL no table is scanned. The ledger
 * (Practice/Proof/RehearsalLedger) reads the database's own bookkeeping of every rehearsal
 * transaction: one outermost transaction from start to end, its id aborted after the rollback,
 * the rows it wrote per table; and it sees every statement: none ended a transaction inside a
 * rehearsal, none wrote outside one. A row written by an aborted transaction is never visible.
 * The audit chain: the entries other use of the box wrote during the walk carry no rehearsal
 * transaction id (read by seq range, in pages). On sqlite (the test bench) the command counts
 * the rows of the tables the worlds write, before and after, as before.
 *
 * Usage:
 *   php artisan flows:prove-practice
 *   php artisan flows:prove-practice --flow=chamber-vote --flow=court-hearing
 *   php artisan flows:prove-practice --as=<user id or email>   # the person who practises
 *   php artisan flows:prove-practice -v                        # the rows written per table
 *   php artisan flows:prove-practice --tour                    # lane T1: the grand tour (the same as `php artisan tour:prove`)
 *
 * --tour (lane T1) plays the whole grand tour headless: the coverage of the tour file first (every
 * flow in exactly one chapter, a walk for each or a reason), then the flows in the order of the
 * tour, each as the tour page plays it (every walk, each on its tour run). The same guard, the same
 * proof that nothing stayed and that the audit chain head is unchanged. Its last lines say the
 * steps walked, the flows covered and the flows the tour cannot play.
 *
 * Exit code 0: every step passed and nothing stayed. 1: a step failed, the rehearsal does not
 * hold, or the proof found a fault.
 */
class FlowsProvePracticeCommand extends Command
{
    protected $signature = 'flows:prove-practice
                            {--flow=* : Only these flows (default: every flow with a practice mode)}
                            {--tour : Lane T1: play the grand tour: the flows in the order of the tour, every walk of each (Tour/FlowTour)}
                            {--as= : The person who practises: a user id or an email (default: an operator account, else any account)}
                            {--count-seconds=30 : sqlite only: the time limit of the row count of one table}
                            {--no-counts : sqlite only: do not count rows}';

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

        $tour = (bool) $this->option('tour');
        $plan = app(FlowTour::class);
        $flows = $prover->practiceFlows();
        if ($tour) {
            // The coverage of the tour file: every flow in one chapter, a walk for each or a reason.
            // Work row W-1024: every built page family has a tour or a listed reason.
            $faults = array_merge($plan->faults(), $plan->pageFaults());
            foreach ($faults as $f) {
                $this->error('TOUR   '.$f);
            }
            if ($faults !== []) {
                $this->error('The tour file does not cover the flows. Nothing was walked.');

                return self::FAILURE;
            }
            $ordered = [];
            foreach ($plan->order() as $id) {
                if (isset($flows[$id])) {
                    $ordered[$id] = $flows[$id];
                }
            }
            $flows = $ordered;
            $this->info(sprintf('TOUR   %d chapters hold every flow file once; the tour plays %d flows in %d walks (every branch of every flow).',
                count($plan->chapters()), count($flows), count($plan->stops())));
        }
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
        $pg = DB::connection()->getDriverName() === 'pgsql';
        $count = ! $pg && ! $this->option('no-counts');
        $headBefore = $prover->chainHead();
        $this->line('Before: audit chain head '.self::head($headBefore).'.');
        $before = $count ? $this->count($prover, $seconds, 'before') : [];
        $ledger = $pg ? new RehearsalLedger(new PgTransactionWitness) : null;

        $failed = 0;
        $steps = 0;
        $started = microtime(true);
        $builds = Scenarios::$builds;
        $n = 0;
        if ($ledger !== null) {
            $prover->watch($ledger);
        }
        $covered = 0;
        $walked = [];
        $chapter = null;
        try {
            foreach ($flows as $def) {
                $n++;
                if ($tour && ($c = $plan->chapterOf((string) $def['id'])) !== $chapter) {
                    $chapter = $c;
                    $this->line('== chapter '.$chapter);
                }
                $flowStarted = microtime(true);
                $flowFailed = $failed;
                $flowSteps = $steps;
                $prover->{$tour ? 'tour' : 'flow'}($def, $person, function (array $l) use (&$failed, &$steps, &$walked, $def) {
                    $steps++;
                    if ($l['walk'] !== '-') {
                        $walked[$def['id'].' '.$l['walk']] = true;
                    }
                    $text = sprintf('%s  %-18s %-10s %-14s %-7s %6d ms  %s', $l['ok'] ? 'PASS' : 'FAIL', $l['flow'], $l['walk'], $l['step'], $l['kind'], $l['ms'], $l['note']);
                    if ($l['ok']) {
                        $this->line($text);
                    } else {
                        $failed++;
                        $this->error($text);
                    }
                });
                $this->line(sprintf('-- flow %d of %d: %s, %d steps, %d failed, %.1f s', $n, count($flows), $def['id'],
                    $steps - $flowSteps, $failed - $flowFailed, microtime(true) - $flowStarted));
                $covered += $failed === $flowFailed && $steps > $flowSteps ? 1 : 0;
            }
        } finally {
            if ($ledger !== null) {
                $prover->unwatch();
            }
        }
        $this->line(sprintf('Walked %d steps in %.1f s; %d sample worlds were built and rolled back.', $steps, microtime(true) - $started, Scenarios::$builds - $builds));

        $headAfter = $prover->chainHead();
        $this->line('After:  audit chain head '.self::head($headAfter).'.');
        $left = $ledger !== null ? $this->proveByLedger($prover, $ledger, $headBefore, $headAfter) : $this->proveByCounts($prover, $seconds, $count, $before, $headBefore, $headAfter);

        if ($tour) {
            $cannot = $plan->cannot();
            $this->line(sprintf('TOUR   %d steps walked in %d walks; %d of %d flows covered%s.', $steps, count($walked), $covered, count($flows),
                $only !== [] ? ' (only the flows named with --flow)' : ''));
            $this->line('TOUR   '.($cannot === [] ? 'every flow file is played.'
                : count($cannot).' flow(s) cannot be toured today: '.implode(', ', array_map(fn ($id, $why) => $id.' ('.$why.')', array_keys($cannot), $cannot)).'.'));
            $pages = $plan->pageReport();
            $this->line(sprintf('TOUR   %d page families: %d have a tour, %d are tools with a listed reason, %d wait for a guide%s.',
                count($pages['toured']) + count($pages['tool']) + count($pages['open']), count($pages['toured']), count($pages['tool']), count($pages['open']),
                $pages['open'] === [] ? '' : ' ('.implode(', ', $pages['open']).')'));
            $this->line('TOUR   audit chain head '.($headAfter === $headBefore ? 'unchanged' : 'moved by other use of the box (see CHAIN)').': '.self::head($headAfter).'.');
        }
        if ($failed === 0 && $left === 0) {
            $this->info('Practice is proven on this database: every step passed and nothing stayed.');

            return self::SUCCESS;
        }
        if ($failed > 0) {
            $this->error($failed.' step(s) failed.');
        }
        if ($left > 0) {
            $this->error('The proof found '.$left.' fault(s) after the walk.');
        }

        return self::FAILURE;
    }

    /** PostgreSQL: the transaction ledger and the audit entries by transaction id. The number of faults. */
    private function proveByLedger(PracticeProver $prover, RehearsalLedger $ledger, ?array $headBefore, ?array $headAfter): int
    {
        $r = $ledger->report();
        $left = 0;
        foreach ($r['faults'] as $f) {
            $left++;
            $this->error('PROOF  '.$f);
        }
        $rows = [0, 0, 0];
        foreach ($r['writes'] as $table => $w) {
            $rows = [$rows[0] + $w[0], $rows[1] + $w[1], $rows[2] + $w[2]];
            if ($this->output->isVerbose()) {
                $this->line(sprintf('wrote  %-32s %6d inserted %6d updated %6d deleted', $table, ...$w));
            }
        }
        if ($r['witnessed'] === 0) {
            $left++;
            $this->error('PROOF  no rehearsal transaction was witnessed.');
        }
        if ($left === 0) {
            $this->info(sprintf('PROOF  %d rehearsal transactions, each one transaction from start to end and each aborted after it: no row they wrote can stay.', $r['witnessed']));
        }
        $this->line(sprintf('PROOF  inside them: %d rows inserted, %d updated, %d deleted in %d tables (-v lists them)%s.', $rows[0], $rows[1], $rows[2], count($r['writes']),
            $r['unread'] > 0 ? '; '.$r['unread'].' transactions had a failed statement, their rows were not read (the aborted status still covers them)' : ''));
        $audit = $r['writes']['audit_log'][0] ?? 0;
        if ($headBefore === null || $headAfter === null || $headAfter === $headBefore) {
            $this->info(sprintf('CHAIN  %d audit entries were written inside rehearsals, all aborted; the chain head is unchanged.', $audit));
        } else {
            $seen = $prover->auditBetween($headBefore[0], $headAfter[0], $ledger->xmins());
            if ($seen['rehearsal'] !== []) {
                $left++;
                $this->error('CHAIN  audit entries that stayed carry a rehearsal transaction id: seq '.implode(', ', array_slice($seen['rehearsal'], 0, 20)).'.');
            } else {
                $this->info(sprintf('CHAIN  %d audit entries were written inside rehearsals, all aborted; the %d entries other use of the box wrote meanwhile carry no rehearsal transaction id.', $audit, $seen['read']));
            }
        }

        return $left;
    }

    /** sqlite (the test bench): the row counts before and after, and the chain head. The number of differences. */
    private function proveByCounts(PracticeProver $prover, int $seconds, bool $count, array $before, ?array $headBefore, ?array $headAfter): int
    {
        $left = 0;
        if ($headAfter !== $headBefore) {
            $left++;
            $this->error('CHAIN  the audit chain head changed during the walk.');
        } else {
            $this->info('CHAIN  the audit chain head is unchanged.');
        }
        if ($count) {
            $after = $this->count($prover, $seconds, 'after');
            $diff = 0;
            foreach ($before as $table => $was) {
                $now = $after[$table] ?? null;
                if ($was === null && $now === null) {
                    continue;
                }
                if (! is_int($was) || ! is_int($now)) {
                    $this->warn(sprintf('COUNT  %-24s not compared (%s)', $table, is_int($was) ? (string) $now : (string) $was));
                } elseif ($was !== $now) {
                    $diff++;
                    $this->error(sprintf('COUNT  %-24s %d before, %d after (%+d)', $table, $was, $now, $now - $was));
                }
            }
            if ($diff === 0) {
                $this->info('COUNT  every counted table holds the same number of rows as before.');
            }
            $left += $diff;
        }

        return $left;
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
