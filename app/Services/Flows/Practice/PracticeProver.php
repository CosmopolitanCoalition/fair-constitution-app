<?php

namespace App\Services\Flows\Practice;

use App\Models\User;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\Worlds\SampleOffices;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;

/**
 * Lane GF2b: the proof of practice on the database of the box (`php artisan flows:prove-practice`).
 *
 * The sample worlds were first proven on the sqlite test bench only. PostgreSQL holds rules the
 * bench cannot (a trigger, a rule that needs a PostgreSQL function, anything a later migration
 * adds). This walks every practice flow end to end on the live database: each read, each act with
 * a sample answer, each scripted move of the sample others, and says for each step whether it ran
 * or which database error stopped it.
 *
 * SAFE ON A LIVE BOX BY DESIGN. Every step runs through FlowActs::read and FlowActs::rehearse, the
 * same two methods the practice page calls, so every row is written inside a Rehearsal: one
 * transaction that always rolls back, with jobs, mail, notices, HTTP and processes held. The walk
 * keeps its run in memory: no flow_runs row, no completion, no kept read. guard() first proves on
 * this box that the rehearsal holds (it writes one sample row inside a rehearsal and looks for it
 * after); the command refuses to walk when it does not.
 *
 * BOUNDED (lane GF10). On PostgreSQL no query here reads a whole table. "No row stays" is proven
 * from the database's own bookkeeping of each rehearsal transaction (Proof\RehearsalLedger,
 * Proof\PgTransactionWitness): each was one outermost transaction from start to end, each ended
 * aborted, and no writing statement ran outside one. The audit chain is checked by its head (one
 * indexed read) and, when other use of the box moved it, by the transaction id (xmin) of each entry
 * written meanwhile, read by seq range in pages. Row counts (counts(), TABLES) remain only for
 * sqlite, the test bench: there they are cheap and PostgreSQL's bookkeeping does not exist.
 *
 * THE WALKS. A scenario file lists them under `prove`:
 *   [{ name, answers: { <step>: <answer> }, sealed: { <act step>: { <key>: <value> } }, expect: { <act step>: <status> } }]
 * An answer is what the page would keep for the step. A text "read.<step>.<path>" is the value at
 * that path in what the walk read on that step (`*` takes every item of a list), so an own screen
 * answers with the ids it was shown. A check step is answered with its right answers. An act is
 * expected to be accepted unless `expect` names another status. Every act step and every scripted
 * move of the flow must be reached by some walk.
 */
final class PracticeProver
{
    /**
     * The tables the sample worlds and the acts of the practice flows write. Counted by name.
     * The two ballot tables are not here: only BallotBox may touch them (the secrecy pin). A sample
     * ballot that stayed would show in the audit chain head, which a cast moves.
     */
    public const TABLES = [
        'users', 'jurisdictions', 'residency_claims', 'residency_confirmations', 'elections', 'election_races', 'candidacies',
        'organizations', 'boards', 'board_seats', 'legislatures', 'legislature_members', 'legislature_sessions', 'session_attendance',
        'bills', 'bill_versions', 'motions', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'judiciaries', 'judicial_seats',
        'advocates', 'cases', 'case_filings', 'case_parties', 'panels', 'panel_judges', 'verdicts', 'personal_tasks', 'public_records',
        'audit_log', 'clock_timers', 'achievements', 'laws', 'law_versions', 'jobs', 'failed_jobs', FlowRuns::TABLE, PracticeCompletions::TABLE,
        // Lane GF5-C (Flows/Home): the home flows' rows.
        'routines', 'routine_runs', 'device_pairings', 'personal_calendars', 'personal_events', 'households', 'household_members',
        'household_homes', 'household_link_invites', 'invites', 'assistant_refusals', 'sign_in_tries',
        // Lane GF6-B: the executive, election board and organization flows' rows.
        'executives', 'executive_members', 'executive_orders', 'election_boards', 'election_board_members', 'tabulations', 'tabulation_rounds', 'published_rankings',
        'race_results', 'election_certifications', 'terms',
        'node_bundles', 'node_public_access', 'credential_assets', // rows W-0498, W-0527, W-0673: the guides of a box
        'map_bundle_settings', // rows W-0779, W-0793: the map-data guide
        'map_choices', 'atlas_people_optins', // row W-1116: the map guide
        'juries', 'jury_members', 'matrix_identities', // lane GF6-A: the court room guides
        // Lane GF9: referendum, petition start, committee preferences, emergency powers, department governors.
        'referendum_questions', 'petitions', 'petition_signatures', 'committees', 'committee_preferences', 'committee_seats',
        'chamber_vote_proposals', 'emergency_powers', 'emergency_power_renewals', 'departments', 'appointments',
        // Lane GF12: memberships, workers, agreements, endorsements.
        'org_memberships', 'org_workers', 'org_contracts', 'resident_agreements', 'resident_agreement_signers', 'clauses', 'redlines',
        'endorsements', 'endorsement_requests',
        // Work rows W-0892, W-0898: the meetings, motions and disputes of a body, and a change of structure.
        'body_meetings', 'body_motions', 'body_motion_votes', 'body_cases', 'org_ownership_stakes', 'org_restructures', 'org_restructure_consents',
        // Lane GF11: the box guides' rows.
        'relationship_invites', 'join_requests', 'node_connections', 'federation_peers', 'instance_settings', 'user_integrations', 'node_choices', 'backup_events',
        // Lane GF14: budgets, department reports, judicial nominations.
        'currencies', 'budgets', 'budget_lines', 'appropriations', 'department_reports', 'judicial_nominations',
    ];

    /** @var list<string> what the application reported while a step ran (a practice step reports its cause) */
    private array $reported = [];

    private bool $listening = false;

    private ?Proof\RehearsalLedger $ledger = null;

    private bool $listeningToStatements = false;

    public function __construct(private readonly FlowRegistry $flows, private readonly FlowActs $acts, private readonly Scenarios $scenarios) {}

    /**
     * Proves on this box that a rehearsal holds. Empty: it does.
     *
     * @return list<string>
     */
    public function guard(): array
    {
        if (Rehearsal::open()) {
            return ['A rehearsal is already open in this process.'];
        }
        $conn = DB::connection();
        $level = $conn->transactionLevel();
        $before = [Queue::getFacadeRoot(), Bus::getFacadeRoot(), Mail::getFacadeRoot(), Notification::getFacadeRoot(), Cache::getFacadeRoot()];
        $faults = [];
        $probe = null;
        try {
            $out = app(Rehearsal::class)->run(function () use ($conn, $level, &$faults) {
                if (! Rehearsal::open()) {
                    $faults[] = 'The rehearsal does not say it is open.';
                }
                if ($conn->transactionLevel() <= $level) {
                    $faults[] = 'The rehearsal opened no transaction on the database.';
                }
                foreach ([[Queue::getFacadeRoot(), QueueFake::class, 'queue'], [Bus::getFacadeRoot(), HeldBus::class, 'job dispatcher'],
                    [Mail::getFacadeRoot(), HeldMail::class, 'mail'], [Notification::getFacadeRoot(), HeldNotifications::class, 'notices'],
                    [Cache::getFacadeRoot(), PracticeCache::class, 'cache']] as [$root, $class, $what]) {
                    if (! $root instanceof $class) {
                        $faults[] = 'The rehearsal does not hold the '.$what.'.';
                    }
                }
                if ($faults !== []) {
                    return null;
                }
                // One sample row, written the way a sample world writes it.
                $id = SampleOffices::place('Sample place of the practice proof');

                return DB::table('jurisdictions')->where('id', $id)->exists() ? $id : null;
            });
            $probe = $out['value'];
        } catch (\Throwable $e) {
            $faults[] = 'The rehearsal could not run: '.self::short($e->getMessage());
        }
        if ($faults !== []) {
            return $faults;
        }
        if (! is_string($probe)) {
            return ['The sample row of the proof could not be written inside the rehearsal.'];
        }
        if (Rehearsal::open() || $conn->transactionLevel() !== $level) {
            $faults[] = 'The rehearsal did not close its transaction.';
        }
        if ($before !== [Queue::getFacadeRoot(), Bus::getFacadeRoot(), Mail::getFacadeRoot(), Notification::getFacadeRoot(), Cache::getFacadeRoot()]) {
            $faults[] = 'The rehearsal did not give back the queue, the mail, the notices or the cache.';
        }
        if (DB::table('jurisdictions')->where('id', $probe)->exists()) {
            // The one row this proof wrote itself, by its own id.
            DB::table('jurisdictions')->where('id', $probe)->delete();
            $faults[] = 'THE ROLLBACK DID NOT HOLD: the sample row of the proof stayed after the rehearsal (it is removed now). Practice is not safe on this box.';
        }

        return $faults;
    }

    /** The practice flows of the box: every flow with a practice mode and a scenario. */
    public function practiceFlows(): array
    {
        $out = [];
        foreach ($this->flows->all() as $def) {
            if (in_array('practice', (array) ($def['modes'] ?? []), true)) {
                $out[(string) $def['id']] = $def;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Walks every proof walk of one flow as $person. One line per step.
     *
     * @param  \Closure(array): void|null  $tell  called with each line as it is known
     * @return list<array{flow: string, walk: string, step: string, kind: string, ok: bool, note: string, ms: int}>
     */
    public function flow(array $def, User $person, ?\Closure $tell = null): array
    {
        $lines = [];
        $flow = (string) $def['id'];
        $say = function (string $walk, string $step, string $kind, bool $ok, string $note, float $from) use (&$lines, $flow, $tell) {
            $line = ['flow' => $flow, 'walk' => $walk, 'step' => $step, 'kind' => $kind, 'ok' => $ok, 'note' => $note,
                'ms' => (int) round((microtime(true) - $from) * 1000)];
            $lines[] = $line;
            if ($tell !== null) {
                $tell($line);
            }
        };
        $scenario = is_string($def['practice'] ?? null) ? $this->scenarios->play($def['practice']) : null;
        $walks = array_values(array_filter((array) ($scenario['prove'] ?? []), 'is_array'));
        if ($scenario === null || $walks === []) {
            $say('-', '-', 'flow', false, 'The scenario of this flow lists no proof walk (`prove`).', microtime(true));

            return $lines;
        }
        $this->listen();
        $kept = config('flows.practice.keep_reads');
        config(['flows.practice.keep_reads' => false]); // every step builds its world: the proof is of the build
        $reached = [];
        $moved = [];
        try {
            foreach ($walks as $i => $walk) {
                $this->walk($def, $scenario, $walk, (string) ($walk['name'] ?? 'walk '.($i + 1)), FlowHolder::person($person), $say, $reached, $moved);
            }
        } finally {
            config(['flows.practice.keep_reads' => $kept ?? true]);
        }
        foreach ((array) $def['steps'] as $s) {
            if (($s['kind'] ?? null) === 'act' && ! isset($reached[$s['id']])) {
                $say('-', (string) $s['id'], 'act', false, 'No proof walk reaches this act.', microtime(true));
            }
        }
        foreach (array_values((array) ($scenario['moves'] ?? [])) as $i => $mv) {
            if (! isset($moved[$i])) {
                $say('-', (string) ($mv['after'] ?? '?'), 'move', false, 'No proof walk runs move '.($i + 1).' (by '.($mv['by'] ?? '?').').', microtime(true));
            }
        }

        return $lines;
    }

    /**
     * Lane T1: plays one flow as the grand tour plays it (Tour/FlowTour): every proof walk (work row
     * W-1029: each walk is a branch of the flow and a stop of the tour), each on a run with the
     * subject of its tour run. One line per step. A walk is the script of the tour page, so a step
     * that passes here is a step the tour can play.
     *
     * @param  \Closure(array): void|null  $tell  called with each line as it is known
     * @return list<array{flow: string, walk: string, step: string, kind: string, ok: bool, note: string, ms: int}>
     */
    public function tour(array $def, User $person, ?\Closure $tell = null): array
    {
        $lines = [];
        $flow = (string) $def['id'];
        $say = function (string $walk, string $step, string $kind, bool $ok, string $note, float $from) use (&$lines, $flow, $tell) {
            $line = ['flow' => $flow, 'walk' => $walk, 'step' => $step, 'kind' => $kind, 'ok' => $ok, 'note' => $note,
                'ms' => (int) round((microtime(true) - $from) * 1000)];
            $lines[] = $line;
            if ($tell !== null) {
                $tell($line);
            }
        };
        $plan = app(\App\Services\Flows\Tour\FlowTour::class);
        $scenario = is_string($def['practice'] ?? null) ? $this->scenarios->play($def['practice']) : null;
        $walks = array_map(Scenarios::walkWords(...), $plan->walks($def));
        if ($scenario === null || $walks === []) {
            $say('-', '-', 'flow', false, 'The scenario of this flow lists no proof walk (`prove`): the tour cannot play it.', microtime(true));

            return $lines;
        }
        $this->listen();
        $kept = config('flows.practice.keep_reads');
        config(['flows.practice.keep_reads' => false]);
        $reached = [];
        $moved = [];
        try {
            foreach ($walks as $walk) {
                $this->walk($def, $scenario, $walk, (string) $walk['name'], FlowHolder::person($person), $say, $reached, $moved, $plan->subject($def, (string) $walk['name']));
            }
        } finally {
            config(['flows.practice.keep_reads' => $kept ?? true]);
        }

        return $lines;
    }

    private function walk(array $def, array $scenario, array $walk, string $name, FlowHolder $holder, \Closure $say, array &$reached, array &$moved, string $subject = ''): void
    {
        $row = (object) ['id' => (string) Str::uuid(), 'flow_id' => (string) $def['id'], 'flow_version' => (int) ($def['version'] ?? 1),
            'holder' => $holder->key, 'user_id' => $holder->userId(), 'mode' => 'practice', 'subject_ref' => $subject, 'at' => null,
            'answers' => '{}', 'acts' => '{}', 'pass' => 1, 'finished_at' => null,
            // A walk may name the variant of the flow it follows (the first start: the list of a new box).
            'variant' => is_string($walk['variant'] ?? null) ? $walk['variant'] : null];
        $answers = [];
        $acts = [];
        $reads = [];
        $facts = FlowRuns::facts($row, $holder);
        $at = FlowPath::path($def, $answers, $facts)[0] ?? null;
        for ($n = 0; $at !== null && $n <= count($def['steps']) + 2; $n++) {
            $step = FlowPath::step($def, $at);
            $kind = (string) ($step['kind'] ?? 'own');
            $from = microtime(true);
            $this->reported = [];
            $row->answers = FlowRuns::encode($answers);
            $row->acts = FlowRuns::encode($acts);
            try {
                if (is_string($step['read']['service'] ?? null) && in_array($kind, ['info', 'own'], true)) {
                    $reads[$at] = $this->acts->read($def, $row, $holder, $at);
                    if ($this->reported !== []) {
                        throw new \RuntimeException('an earlier act could not be replayed');
                    }
                }
                if ($kind === 'act') {
                    $reached[$at] = true;
                    $sealed = FlowActs::sealedValues($step, self::resolve((array) ($walk['sealed'][$at] ?? []), $reads));
                    $record = $this->acts->rehearse($def, $row, $holder, $step, $sealed);
                    $status = (string) ($record['status'] ?? '?');
                    $want = (string) ($walk['expect'][$at] ?? 'accepted');
                    $moves = array_keys(array_filter(array_values((array) ($scenario['moves'] ?? [])), fn ($mv) => ($mv['after'] ?? null) === $at));
                    $others = (array) ($record['others'] ?? []);
                    $bad = [];
                    if ($status !== $want) {
                        $bad[] = 'the act answered '.$status.', not '.$want.self::why($record);
                    }
                    if ($status === 'accepted') {
                        if (count($others) !== count($moves)) {
                            $bad[] = count($others).' of '.count($moves).' scripted moves ran';
                        }
                        foreach ($others as $j => $o) {
                            if (in_array($o['status'] ?? null, ['accepted', 'read'], true)) {
                                if (isset($moves[$j])) {
                                    $moved[$moves[$j]] = true;
                                }
                            } else {
                                $bad[] = 'the move of '.($o['by'] ?? '?').' answered '.($o['status'] ?? '?').self::why($o);
                            }
                        }
                    }
                    if ($bad === [] && $this->reported !== [] && $status !== 'refused') {
                        $bad[] = 'an earlier act could not be replayed';
                    }
                    if ($bad !== []) {
                        throw new \RuntimeException(implode('; ', $bad));
                    }
                    $acts[$at] = ['status' => $status, 'pass' => 1];
                    $answers[$at] = ['status' => $status];
                    $say($name, $at, $kind, true, $status.($moves !== [] && $status === 'accepted' ? ', '.count($others).' scripted moves' : ''), $from);
                } else {
                    $note = isset($reads[$at]) ? 'read' : 'shown';
                    if ($kind === 'check') {
                        $values = [];
                        foreach ((array) ($step['questions'] ?? []) as $q) {
                            $values[$q['id']] = $q['answer'] ?? null;
                        }
                        $answers[$at] = FlowRuns::grade($step, ['values' => $values]);
                        $note = 'graded '.$answers[$at]['right'].' of '.$answers[$at]['of'];
                    } elseif (array_key_exists($at, (array) ($walk['answers'] ?? []))) {
                        $answers[$at] = app(FlowRuns::class)->checked($step, self::resolve($walk['answers'][$at], $reads));
                        $note .= ', answered';
                    } elseif (in_array($kind, ['choice', 'input'], true) && empty($step['optional'])) {
                        throw new \RuntimeException('the walk has no answer for this step');
                    }
                    $say($name, $at, $kind, true, $note, $from);
                }
            } catch (\Throwable $e) {
                $say($name, $at, $kind, false, self::short($e->getMessage()).$this->cause(), $from);

                return;
            }
            $at = FlowPath::next($def, $at, $answers, $facts);
        }
    }

    /**
     * The value of a walk answer: a text "read.<step>.<path>" is read from what the walk read.
     */
    private static function resolve(mixed $v, array $reads): mixed
    {
        if (is_array($v)) {
            return array_map(fn ($x) => self::resolve($x, $reads), $v);
        }
        if (! is_string($v) || ! str_starts_with($v, 'read.')) {
            return $v;
        }
        $at = [$reads];
        foreach (array_slice(explode('.', $v), 1) as $part) {
            $next = [];
            foreach ($at as $node) {
                if ($part === '*' && is_array($node)) {
                    array_push($next, ...array_values($node));
                } elseif (is_array($node) && array_key_exists($part, $node)) {
                    $next[] = $node[$part];
                }
            }
            $at = $next;
        }

        return str_contains($v, '.*') ? $at : ($at[0] ?? null);
    }

    /** The reason an act record gives, for a line. */
    private static function why(array $record): string
    {
        return is_string($record['reason'] ?? null) ? ' ('.self::short($record['reason']).')' : '';
    }

    /** The first thing the application reported during the step: the database error behind a plain answer. */
    private function cause(): string
    {
        return $this->reported === [] ? '' : ' :: '.$this->reported[0];
    }

    private static function short(string $m): string
    {
        $m = trim((string) preg_replace('/\s+/', ' ', $m));

        return mb_strlen($m) > 600 ? mb_substr($m, 0, 600).' ...' : $m;
    }

    private function listen(): void
    {
        if ($this->listening) {
            return;
        }
        $this->listening = true;
        $handler = app(ExceptionHandler::class);
        if (method_exists($handler, 'reportable')) {
            $handler->reportable(function (\Throwable $e) {
                $this->reported[] = class_basename($e).': '.self::short($e->getMessage()).' @ '.basename($e->getFile()).':'.$e->getLine();
            });
        }
    }

    /**
     * Lane GF10: witnesses every rehearsal transaction and every statement from now until unwatch().
     */
    public function watch(Proof\RehearsalLedger $ledger): void
    {
        $this->ledger = $ledger;
        Rehearsal::witness($ledger);
        if (! $this->listeningToStatements) {
            $this->listeningToStatements = true;
            DB::listen(function (QueryExecuted $q) {
                $this->ledger?->statement($q->sql, Rehearsal::open());
            });
        }
    }

    public function unwatch(): void
    {
        $this->ledger = null;
        Rehearsal::witness(null);
    }

    /**
     * Lane GF10: the audit entries written after seq $from up to seq $to (by other use of the box
     * while the walk ran) whose transaction id is one of the rehearsals'. Read by seq range on its
     * unique index, $page entries at a time. A rehearsal entry cannot stay (its transaction is
     * aborted); this shows it from the side of the chain, entry by entry.
     *
     * @param  array<int, true>  $xmins
     * @return array{read: int, rehearsal: list<int>}
     */
    public function auditBetween(int $from, int $to, array $xmins, int $page = 1000): array
    {
        $read = 0;
        $hits = [];
        $at = $from;
        // xmin is a system column of PostgreSQL; the sqlite bench stands it in with a plain column.
        $x = DB::connection()->getDriverName() === 'pgsql' ? 'xmin::text' : 'xmin';
        while ($at < $to) {
            $rows = DB::select('SELECT seq, '.$x.' AS x FROM audit_log WHERE seq > ? AND seq <= ? ORDER BY seq LIMIT '.max(1, $page), [$at, $to]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $read++;
                if (isset($xmins[(int) $r->x])) {
                    $hits[] = (int) $r->seq;
                }
                $at = (int) $r->seq;
            }
        }

        return ['read' => $read, 'rehearsal' => $hits];
    }

    /**
     * The head of the audit chain: its number and hash. One indexed read.
     *
     * @return array{0: int, 1: string}|null
     */
    public function chainHead(): ?array
    {
        if (! Schema::hasTable('audit_log')) {
            return null;
        }
        $h = DB::table('audit_log')->orderByDesc('seq')->first(['seq', 'hash']);

        return $h === null ? null : [(int) $h->seq, (string) $h->hash];
    }

    /**
     * The row count of each named table: a number, null for a table this box does not have, or
     * the text of why it was not counted. One statement per table, each under the time limit.
     * For sqlite (the test bench) only: on PostgreSQL the command proves through the ledger.
     *
     * @param  list<string>  $tables
     * @param  \Closure(string, int|string|null): void|null  $tell
     * @return array<string, int|string|null>
     */
    public function counts(array $tables, int $seconds, ?\Closure $tell = null): array
    {
        $out = [];
        $conn = DB::connection();
        $pg = $conn->getDriverName() === 'pgsql';
        foreach ($tables as $table) {
            if (! preg_match('/^[a-z_][a-z0-9_]*$/', $table) || ! Schema::hasTable($table)) {
                $out[$table] = null;
            } else {
                try {
                    if ($pg) {
                        $conn->statement('SET statement_timeout = '.max(1, $seconds) * 1000);
                    }
                    $out[$table] = (int) $conn->table($table)->count();
                } catch (\Throwable $e) {
                    $out[$table] = 'not counted: '.self::short($e->getMessage());
                } finally {
                    if ($pg) {
                        try {
                            $conn->statement('RESET statement_timeout');
                        } catch (\Throwable) {
                            // The session ends with the command.
                        }
                    }
                }
            }
            if ($tell !== null) {
                $tell($table, $out[$table]);
            }
        }

        return $out;
    }
}
