<?php

namespace App\Services\Home;

use App\Models\Election;
use App\Models\Petition;
use App\Models\ResidencyClaim;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;

/**
 * W-0593 - what the home page shows as "right now": the person's own next events and counts,
 * and what their community has for them.
 *
 * Every read is by the person's own id, or by the short list of places the person lives in,
 * and every list has a limit. Nothing is stored. Only the signed-in person receives the answer.
 * The community part reads public facts only: the phase of an election and the title of a
 * petition. It never reads a ballot, an envelope or a signature.
 */
class HomeNow
{
    /** The most elections, and the most petitions, the home page lists. */
    private const ITEM_CAP = 3;

    /** The most places read for one person. A chain of places is far shorter than this. */
    private const PLACE_CAP = 16;

    /** The election phases in which a resident can vote. */
    private const VOTING = [Election::STATUS_APPROVAL_OPEN, Election::STATUS_RANKED_OPEN];

    public function __construct(private readonly RoleService $roles) {}

    /**
     * The person's own "right now" values. `$full` adds the values only the workspace API gives.
     *
     * @return array<string, mixed>
     */
    public function personal(string $uid, bool $full = false): array
    {
        return $this->bounded(function () use ($uid, $full) {
            $tasks = fn () => DB::table('personal_tasks')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'open');
            $out = [
                'events' => $this->part(fn () => DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
                    ->where('ends_at', '>=', now())->where('starts_at', '<', now()->endOfDay())->orderBy('starts_at')->limit(5)->get(['id', 'title', 'starts_at', 'location'])->map(fn ($row) => (array) $row)->all(), []),
                'tasks_open' => $this->part(fn () => $tasks()->count(), 0),
                'mail_unread' => $this->part(fn () => DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->where('is_read', false)->count(), 0),
                'questions' => $this->part(fn () => DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')->count(), 0),
            ];
            if ($full) {
                $out['tasks_next'] = $this->part(fn () => $tasks()->orderByRaw('due_at is null')->orderBy('due_at')->limit(3)->get(['id', 'title', 'due_at'])->map(fn ($row) => (array) $row)->all(), []);
                $out['notes'] = $this->part(fn () => DB::table('personal_notes')->where('user_id', $uid)->whereNull('deleted_at')->where('status', 'active')->count(), 0);
                $out['services'] = $this->part(fn () => DB::table('user_integrations')->where('user_id', $uid)->where('enabled', true)->limit(50)->pluck('provider')->all(), []);
            }

            return $out;
        });
    }

    /**
     * What the community has for this person, or null when it has nothing. Null hides the block.
     *
     * @return array{place: ?array{name: string, adm_level: int}, claim: ?string, items: list<array<string, mixed>>}|null
     */
    public function community(User $user): ?array
    {
        return $this->bounded(function () use ($user) {
            $uid = (string) $user->getKey();
            // The places the person lives in, largest first. The last one is the person's own place.
            $places = array_slice($this->part(fn () => $this->roles->associationsFor($user), []), -self::PLACE_CAP);
            $claim = $this->part(fn () => DB::table('residency_claims')->where('user_id', $uid)->whereNull('deleted_at')
                ->whereIn('status', ResidencyClaim::OPEN_STATUSES)->orderByDesc('declared_at')->limit(1)->value('status'), null);

            if ($places === []) {
                // A person who has said where they live sees that it is being confirmed. Anyone else sees no block.
                return $claim === null ? null : ['place' => null, 'claim' => (string) $claim, 'items' => []];
            }

            $ids = array_column($places, 'id');
            $names = array_column($places, 'name', 'id');
            $items = [];
            foreach ($this->part(fn () => DB::table('elections')->whereIn('jurisdiction_id', $ids)->whereIn('status', self::VOTING)->whereNull('deleted_at')
                ->orderBy('ranked_closes_at')->limit(self::ITEM_CAP)->get(['id', 'status', 'jurisdiction_id', 'ranked_closes_at'])->all(), []) as $row) {
                $items[] = ['type' => 'election', 'id' => (string) $row->id, 'phase' => (string) $row->status, 'place' => (string) ($names[$row->jurisdiction_id] ?? ''),
                    'closes_at' => $row->ranked_closes_at, 'href' => '/elections/'.$row->id];
            }
            foreach ($this->part(fn () => DB::table('petitions')->whereIn('jurisdiction_id', $ids)->where('status', Petition::STATUS_GATHERING)->whereNull('deleted_at')
                ->orderByDesc('created_at')->limit(self::ITEM_CAP)->get(['id', 'title', 'jurisdiction_id'])->all(), []) as $row) {
                $items[] = ['type' => 'petition', 'id' => (string) $row->id, 'title' => (string) $row->title, 'place' => (string) ($names[$row->jurisdiction_id] ?? ''),
                    'href' => '/civic/petitions/'.$row->id];
            }
            $own = $places[count($places) - 1];

            return ['place' => ['name' => (string) $own['name'], 'adm_level' => (int) $own['adm_level']], 'claim' => $claim === null ? null : (string) $claim, 'items' => $items];
        });
    }

    /**
     * Runs the reads with a short time limit each, so a slow database does not hold a web worker.
     * The limit is a setting of the database session and is put back when the reads end.
     */
    private function bounded(callable $read): mixed
    {
        $limited = false;
        $previous = '0';
        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                // Keep the limit in force before (the web request's own limit, lane page-abort W-0672) to put it back.
                $previous = (string) (DB::selectOne("SELECT current_setting('statement_timeout') AS v")?->v ?? '0');
                DB::statement('SET statement_timeout = '.max(100, (int) config('cga.home_read_timeout_ms', 1500)));
                $limited = true;
            }
        } catch (\Throwable) {
            // The reads still run. Each one has a limit on its rows.
        }
        try {
            return $read();
        } finally {
            if ($limited) {
                try {
                    DB::select("SELECT set_config('statement_timeout', ?, false)", [$previous]);
                } catch (\Throwable) {
                    // The connection closes with the request.
                }
            }
        }
    }

    /** One read. A read that fails or runs out of time gives the empty value, and the page still opens. */
    private function part(callable $read, mixed $empty): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }
}
