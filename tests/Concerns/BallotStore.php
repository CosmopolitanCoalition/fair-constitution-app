<?php

namespace Tests\Concerns;

use App\Models\AuditEntry;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\BaselineTables;

/**
 * Lane zo-ballot: the election tables of the ballot path on sqlite, made from the baseline and the
 * migrations after it (BaselineTables), and an audit writer that keeps one plain row per entry.
 * The ballot box, the count and the jobs of a test are the real ones.
 */
trait BallotStore
{
    use BaselineTables;

    protected function ballotStore(array $more = []): void
    {
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->pgTables(array_merge(['users', 'jurisdictions', 'elections', 'election_races', 'candidacies', 'referendum_questions',
            'ballot_envelopes', 'ballots', 'tabulations', 'tabulation_rounds', 'race_results'], $more));
        Schema::dropIfExists('audit_log');
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
        });
        // The audit chain is a PostgreSQL statement. Here an append writes one plain row.
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref, 'actor_user_id' => $actorId, 'rejected' => $rejected]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event]);
            }
        });
    }

    protected function ballotVoter(string $name = 'Voter'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(14)).'@example.test', 'password' => 'x', 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * One open election with one race and some people standing.
     *
     * @return array{0: Election, 1: ElectionRace, 2: list<string>} election, race, candidacy ids
     */
    protected function openRace(int $standing = 3, int $seats = 2): array
    {
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Boxville', 'slug' => 'boxville-'.Str::lower(Str::random(8)), 'adm_level' => 2, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        $election = Election::create(['jurisdiction_id' => $place, 'kind' => Election::KIND_GENERAL, 'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'manual', 'voting_method' => 'stv_droop']);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey($election); // the opening step makes the key pair (W-0762)
        $race = ElectionRace::create(['election_id' => $election->id, 'jurisdiction_id' => $place, 'seat_kind' => ElectionRace::SEAT_KIND_TYPE_A, 'seats' => $seats, 'finalist_count' => 15, 'status' => Election::STATUS_RANKED_OPEN]);
        $ids = [];
        for ($i = 0; $i < $standing; $i++) {
            $ids[] = $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election->id, 'race_id' => $race->id, 'user_id' => $this->ballotVoter('Standing '.$i)->id,
                'status' => 'finalist', 'residency_attested_at' => now(), 'validated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$election->refresh(), $race->refresh(), $ids];
    }
}
