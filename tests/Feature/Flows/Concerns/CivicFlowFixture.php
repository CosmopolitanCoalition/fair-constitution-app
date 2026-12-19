<?php

namespace Tests\Feature\Flows\Concerns;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\ClockTimer;
use App\Models\Law;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\AuditService;
use App\Services\ClockService;
use App\Services\EnactmentService;
use App\Services\Flows\FlowRuns;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;

/**
 * Lane GF3-A: the fixture of the civic flow tests (chamber vote, court hearing).
 *
 * The tests run on the sqlite fixture connection. Each table is made from the BASELINE itself
 * (database/schema/pgsql-schema.sql): the same column names, the same NOT NULL rules and the same
 * plain defaults. A practice world that names a column the baseline does not hold, or leaves a
 * required column out, fails here. The check constraints, the triggers and the indexes of the
 * baseline are not carried.
 *
 * What runs for real: the flow API, FlowActs, the rehearsal, the scenario builders, the engine with
 * its role gate (RoleService over the real seat rows), its training gate and its validator, the form
 * handlers, the chamber vote service, the bill service, the case services, the public record
 * service. What is stood in: the audit append (a sqlite twin that keeps the hash chain), the settings
 * resolver (it answers each default), the clock and achievement services, and the enactment service
 * (it numbers a law under a Postgres lock).
 */
trait CivicFlowFixture
{
    /** The tables the role derivation reads (RoleService::rolesFor), beside the ones a flow writes. */
    protected const ROLE_TABLES = [
        'residency_claims', 'residency_confirmations', 'candidacies', 'elections', 'endorsements', 'election_board_members',
        'election_boards', 'organizations', 'committee_seats', 'committees', 'org_memberships', 'org_workers', 'board_seats', 'boards',
        'executive_members', 'executives', 'appointments', 'terms', 'judicial_seats', 'judiciaries', 'advocates', 'jury_members', 'juries',
        'admin_offices', 'legislatures', 'legislature_members',
    ];

    private static ?string $baseline = null;

    /** Every exception the app reported during the test. A practice step that fails reports its cause. */
    protected array $reported = [];

    /** An act record with what the app reported, for the message of a failed check. */
    protected function told(array $record): string
    {
        return json_encode(['record' => $record, 'reported' => $this->reported]);
    }

    /** Makes one sqlite table with the columns of the baseline table of the same name. */
    protected function pgTable(string $name): void
    {
        self::$baseline ??= (string) file_get_contents(base_path('database/schema/pgsql-schema.sql'));
        if (! preg_match('/^CREATE TABLE public\.'.preg_quote($name, '/').' \((.*?)^\);/ms', self::$baseline, $m)) {
            throw new \RuntimeException("The baseline holds no table {$name}.");
        }
        $cols = [];
        foreach (preg_split('/\R/', trim($m[1])) as $line) {
            $line = rtrim(trim($line), ',');
            if ($line === '' || str_starts_with($line, 'CONSTRAINT') || ! preg_match('/^"?([a-z_0-9]+)"?\s+(.*)$/', $line, $c)) {
                continue;
            }
            [$col, $rest] = [$c[1], $c[2]];
            $int = preg_match('/^(bigint|integer|smallint)\b/', $rest) === 1;
            if ($col === 'seq' && $int) {
                $cols[] = '"seq" INTEGER PRIMARY KEY AUTOINCREMENT';

                continue;
            }
            $default = preg_match('/ DEFAULT (.+?)(?: NOT NULL)?$/', $rest, $d) ? $d[1] : null;
            $lit = null;
            if ($default !== null) {
                if (preg_match("/^'((?:[^']|'')*)'::/", $default, $q)) {
                    $lit = $int && is_numeric($q[1]) ? $q[1] : "'".$q[1]."'";
                } elseif (preg_match('/^-?\d+(\.\d+)?$/', $default)) {
                    $lit = $default;
                } elseif ($default === 'true' || $default === 'false') {
                    $lit = $default === 'true' ? '1' : '0';
                } elseif (in_array($default, ['CURRENT_TIMESTAMP', 'now()'], true)) {
                    $lit = 'CURRENT_TIMESTAMP';
                }
            }
            $sql = '"'.$col.'" '.($int ? 'INTEGER' : (str_starts_with($rest, 'boolean') ? 'BOOLEAN' : 'TEXT'));
            if ($lit !== null) {
                $sql .= ' DEFAULT '.$lit;
            }
            // A default the database computes (a new uuid) has no sqlite twin: the column stays open.
            if (str_ends_with($rest, 'NOT NULL') && ($default === null || $lit !== null)) {
                $sql .= ' NOT NULL';
            }
            $cols[] = $sql;
        }
        Schema::dropIfExists($name);
        DB::statement('CREATE TABLE "'.$name.'" ('.implode(', ', $cols).')');
    }

    /** The tables, the stand-ins and the request posture of a civic flow test. */
    protected function bootCivic(array $tables): void
    {
        config(['cga.demo_session_capture' => false]);
        foreach (array_unique(array_merge(['users', 'instance_settings', 'audit_log', 'public_records', 'jurisdictions'], self::ROLE_TABLES, $tables)) as $table) {
            $this->pgTable($table);
        }
        foreach (['org_staff_grants', 'flow_runs', 'flow_completions', 'education_tracks', 'education_modules'] as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2026_09_13_190000_org_staff_grants.php'))->up();
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        (require base_path('database/migrations/2027_01_13_110000_create_flow_completions_table.php'))->up();
        // The two tables the training gate reads to know a training is published (TrainingGateService::hasLiveTraining).
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        FlowRuns::forget();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'module' => 'system', 'event' => 'genesis', 'payload' => '{}',
            'prev_hash' => str_repeat('0', 64), 'hash' => hash('sha256', 'genesis')]);

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null,
                ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $prev = (string) DB::table('audit_log')->orderByDesc('seq')->value('hash');
                $canonical = AuditService::canonicalJson($payload);
                $id = (string) Str::uuid();
                $hash = AuditService::chainHash($prev, $canonical);
                $seq = DB::table('audit_log')->insertGetId(['id' => $id, 'module' => $module, 'event' => $event, 'ref' => $ref, 'actor_user_id' => $actorId,
                    'jurisdiction_id' => $jurisdictionId, 'payload' => $canonical, 'prev_hash' => $prev, 'hash' => $hash,
                    'rejected' => $rejected, 'blocked_reason' => $blockedReason], 'seq');

                return (new AuditEntry)->forceFill(['seq' => $seq, 'id' => $id, 'module' => $module, 'event' => $event, 'hash' => $hash, 'rejected' => $rejected]);
            }
        });
        $this->mock(SettingsResolver::class, function (MockInterface $m) {
            $m->shouldReceive('resolveInt')->andReturnUsing(fn ($place, $column, $default) => $default);
            $m->shouldReceive('resolve')->andReturnNull();
            $m->shouldReceive('warm')->andReturnNull();
        });
        $this->mock(ClockService::class, fn (MockInterface $m) => $m->shouldReceive('arm')->andReturn(new ClockTimer));
        $this->mock(AchievementService::class, fn (MockInterface $m) => $m->shouldReceive('awardSelf')->andReturn(false));
        $this->mock(EnactmentService::class, fn (MockInterface $m) => $m->shouldReceive('enact')
            ->andReturnUsing(fn () => (new Law)->forceFill(['id' => (string) Str::uuid()])));
        $this->mock(AssistantAccess::class, fn (MockInterface $m) => $m->shouldReceive('households')->andReturn([]));
        $this->mock(LockedAnswers::class, fn (MockInterface $m) => $m->shouldReceive('filter')->andReturnNull());

        $this->reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) {
            $this->reported[] = get_class($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine();
        });

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        app(RoleService::class)->flush();
    }

    protected function dropCivic(): void
    {
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('flow_completions');
        FlowRuns::forget();
        app(RoleService::class)->flush();
    }

    protected function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::slug($name).'-'.Str::random(6).'@example.test',
            'password' => Hash::make('pw'), 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Publishes the training of the track that gates a form, so the training gate asks for it. */
    protected function publishTraining(string $formId): string
    {
        $track = (string) config('cga.education.gated_forms')[$formId];
        $id = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $id, 'key' => $track, 'status' => 'live']);
        DB::table('education_modules')->insert(['id' => (string) Str::uuid(), 'track_id' => $id, 'status' => 'live']);

        return $track;
    }

    /**
     * Every table of the box with its row count and a hash of its rows, except the two tables a
     * practice run keeps by design (its own run and its completion).
     *
     * @return array<string, array{int, string}>
     */
    protected function everything(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
            if (in_array($t->name, ['flow_runs', 'flow_completions'], true)) {
                continue;
            }
            $rows = DB::table($t->name)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all();
            $out[$t->name] = [count($rows), md5(implode("\n", $rows))];
        }

        return $out;
    }

    /** @return array{int, string} */
    protected function chainHead(): array
    {
        $h = DB::table('audit_log')->orderByDesc('seq')->first();

        return [(int) $h->seq, (string) $h->hash];
    }

    /** The keys of the lines a read answered. */
    protected function keys(array $read): array
    {
        return array_column($read['lines'] ?? [], 'key');
    }

    /** The line with a key, or null. */
    protected function line(array $read, string $key): ?array
    {
        foreach ($read['lines'] ?? [] as $l) {
            if ($l['key'] === $key) {
                return $l;
            }
        }

        return null;
    }
}
