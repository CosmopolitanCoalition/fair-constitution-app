<?php

namespace App\Services\Flows\Practice;

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

/**
 * Lane GF2: the rehearsal. Practice mode of a guided flow runs the SAME act through the SAME gates
 * (ConstitutionalEngine::file, every validator, the handler) and shows the same answer, then leaves
 * nothing behind. How each kind of effect is held:
 *
 *   rows        one transaction on every database connection, ALWAYS rolled back: those open when
 *               the rehearsal begins, and any the act opens during it (a ConnectionEstablished
 *               listener opens the transaction the moment the connection is made, so a separate
 *               session such as the districting beat connection commits nothing). The act's
 *               rows, its audit chain entry, a rejection entry, a clock row, a seat, a vote, a
 *               filing, a notifier row, a federation outbox row. A Postgres NOTIFY is delivered
 *               only on commit, so it never leaves. A sequence number may be used up; no row stays.
 *   after-commit callbacks  dropped with the rollback (they run only when the outermost commits).
 *   jobs        the queue and the job dispatcher are held fakes: nothing is queued and no job runs,
 *               sync jobs included. A queued event listener goes to the held queue.
 *   broadcasts  a broadcast event goes through the job dispatcher (now) or the queue (queued):
 *               both are held, so no broadcast leaves. Counted apart from the other jobs.
 *   mail, notifications  held fakes: nothing is sent.
 *   HTTP        the Http client answers 503 to every request and sends none.
 *   processes   the Process facade runs no command (exit code 1).
 *   cache       an overlay store: reads see the real cache, writes stay in this process only.
 *
 * What it cannot hold: a write that does not go through these channels (a raw file write, a raw
 * socket, a raw shell command, Redis called directly). RehearsalScan finds those in the code an act runs; the linter refuses practice
 * for a flow that uses such a form, and the page says practice is not available for that step.
 * A service that took the real mailer or queue in its constructor before the rehearsal began keeps
 * it: the act code resolves its services fresh, so none does today.
 *
 * Events: the real event dispatcher stays, so a listener that writes rows writes them inside the
 * rolled-back transaction, and the framework's own transaction listeners still see the rollback.
 */
final class Rehearsal
{
    private static bool $open = false;

    /** @var array<string, int> connection => its transaction level before the rehearsal */
    private static array $levels = [];

    /** The event dispatcher the connection listener is on (one per application). */
    private static ?\WeakReference $listeningOn = null;

    /** Lane GF10: the ledger of `flows:prove-practice`, told of each transaction while it watches. */
    private static ?Proof\RehearsalLedger $ledger = null;

    /** Lane GF10: sets (or clears) the ledger that witnesses every rehearsal transaction. */
    public static function witness(?Proof\RehearsalLedger $ledger): void
    {
        self::$ledger = $ledger;
    }

    /** True while a rehearsal runs in this process. */
    public static function open(): bool
    {
        return self::$open;
    }

    /**
     * Runs $fn with every effect held and rolls everything back.
     *
     * @return array{value: mixed, held: array{jobs: int, broadcasts: int, mail: int, notifications: int, http: int, processes: int}}
     */
    public function run(\Closure $fn): array
    {
        if (self::$open) {
            throw new \LogicException('A rehearsal is already open in this process.');
        }
        $app = app();
        $saved = [
            'queue' => Queue::getFacadeRoot(),
            'bus' => Bus::getFacadeRoot(),
            'mail' => Mail::getFacadeRoot(),
            'notification' => Notification::getFacadeRoot(),
            'http' => Http::getFacadeRoot(),
            'process' => Process::getFacadeRoot(),
            'cache' => Cache::getFacadeRoot(),
            'cache.store' => $app->make('cache.store'),
        ];

        $queue = new QueueFake($app, [], $saved['queue']);
        $bus = new HeldBus($saved['bus']);
        $mail = new HeldMail($saved['mail']);
        $notes = new HeldNotifications;
        $http = (new HttpFactory($app->make('events')))->fake(fn () => HttpFactory::response('', 503));
        $processes = 0;
        $proc = (new ProcessFactory)->fake(function () use (&$processes) {
            $processes++;

            return new FakeProcessResult(exitCode: 1, errorOutput: __('Practice: no command runs.'));
        });
        $cache = new PracticeCache($app, $saved['cache']);

        // The connections: the default one and every one already open in this request. A connection
        // the act opens later joins through the listener below.
        $names = array_values(array_unique([DB::getDefaultConnection(), ...array_keys(DB::getConnections())]));
        self::$levels = [];
        $events = $app->make('events');
        if (self::$listeningOn?->get() !== $events) {
            self::$listeningOn = \WeakReference::create($events);
            $events->listen(ConnectionEstablished::class, function (ConnectionEstablished $e) {
                if (self::$open && ! array_key_exists($e->connectionName, self::$levels)) {
                    self::$levels[$e->connectionName] = $e->connection->transactionLevel();
                    $e->connection->beginTransaction();
                    self::$ledger?->opened($e->connectionName, $e->connection, self::$levels[$e->connectionName]);
                }
            });
        }

        self::$open = true;
        Queue::swap($queue);
        Bus::swap($bus);
        Mail::swap($mail);
        Notification::swap($notes);
        Http::swap($http);
        Process::swap($proc);
        Cache::swap($cache);
        $app->instance('cache.store', $cache->store());
        try {
            foreach ($names as $name) {
                $c = DB::connection($name);
                if (! array_key_exists($name, self::$levels)) {
                    self::$levels[$name] = $c->transactionLevel();
                    $c->beginTransaction();
                    self::$ledger?->opened($name, $c, self::$levels[$name]);
                }
            }
            $value = $fn();
        } finally {
            self::$open = false;
            foreach (array_reverse(self::$levels, true) as $name => $level) {
                self::$ledger?->closing($name, DB::connection($name));
                try {
                    DB::connection($name)->rollBack($level);
                } catch (\Throwable $e) {
                    report($e);
                }
                self::$ledger?->closed($name, DB::connection($name));
            }
            self::$levels = [];
            Queue::swap($saved['queue']);
            Bus::swap($saved['bus']);
            Mail::swap($saved['mail']);
            Notification::swap($saved['notification']);
            Http::swap($saved['http']);
            Process::swap($saved['process']);
            Cache::swap($saved['cache']);
            $app->instance('cache.store', $saved['cache.store']);
        }

        $jobs = 0;
        $broadcasts = 0;
        $count = function (mixed $job) use (&$jobs, &$broadcasts) {
            $job instanceof BroadcastEvent ? $broadcasts++ : $jobs++;
        };
        foreach ($queue->pushedJobs() as $pushes) {
            foreach ($pushes as $push) {
                $count($push['job'] ?? null);
            }
        }
        $jobs += count($queue->rawPushes());
        foreach ($bus->held as $command) {
            $count($command);
        }

        return ['value' => $value, 'held' => [
            'jobs' => $jobs, 'broadcasts' => $broadcasts, 'mail' => count($mail->held),
            'notifications' => $notes->held, 'http' => $http->recorded()->count(), 'processes' => $processes,
        ]];
    }
}
