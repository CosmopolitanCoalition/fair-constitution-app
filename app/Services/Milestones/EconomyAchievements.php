<?php

namespace App\Services\Milestones;

use App\Domain\Achievements\AchievementCatalog as Catalog;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane milestones (W-0706): a person's own economy achievements (ACH-ECO-*).
 *
 * The rows live in economy_achievements, on this node only. They are not written to the
 * achievements ledger, because that ledger federates and is append-only, and an economy first
 * is private. Only the person sees them, until the person chooses to show one on their profile.
 *
 * The proof is the person's own economy record: a tax return filed, an answer to a request for
 * help, a listing, a settled trade, a joint ledger, a work posting, a vote on a budget, a budget
 * drafted. Three acts award at once, where the act is filed: the tax return (TaxReturns), the
 * budget draft (the F-LEG-039 handler), and nothing else waits longer than the nightly sweep. Economy records name an account, never a
 * person. The account is tied to a person by economic_account_bindings, read for one batch of
 * accounts at a time. Only the fact of the act is kept: never an amount, never a balance.
 * Receiving a stipend or asking for help earns nothing (the agency rule of the K-2 catalog).
 *
 * The sweep reads each source by primary key in bounded batches with a saved cursor
 * ("ECO:<source>" in achievement_sweep_cursors), the same shape as PlaceMilestoneSweep.
 */
class EconomyAchievements
{
    /**
     * source => [award key, table]. The query for each is in queryFor().
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const SOURCES = [
        'tax_filings' => ['ACH-ECO-001', 'tax_filings'],
        'help_answers' => ['ACH-ECO-004', 'assistance_responses'],
        'listings' => ['ACH-ECO-005', 'marketplace_listings'],
        'trades_bought' => ['ACH-ECO-006', 'marketplace_orders'],
        'trades_sold' => ['ACH-ECO-006', 'marketplace_orders'],
        'joint_ledgers' => ['ACH-ECO-008', 'joint_ledger_parties'],
        'work_postings' => ['ACH-ECO-007', 'work_postings'],
        'budget_votes' => ['ACH-ECO-002', 'chamber_vote_proposals'],
    ];

    /**
     * Sources whose rows name the person directly (column usr), with no account between. A member's
     * vote in a chamber is a public act of a named member. A work posting is made by the agent of
     * the organization, who is named on the organization's public page.
     */
    private const PERSON_SOURCES = ['work_postings', 'budget_votes'];

    public static function ready(): bool
    {
        return Schema::hasTable('economy_achievements');
    }

    public static function cursorKey(string $source): string
    {
        return 'ECO:'.$source;
    }

    /**
     * A fresh query for one source: k_id (keyset id), acct (the account that acted), ts.
     *
     * @return array{0: Builder, 1: string}|null
     */
    public function queryFor(string $source): ?array
    {
        $table = self::SOURCES[$source][1] ?? null;
        if ($table === null || ! Schema::hasTable($table)) {
            return null;
        }
        if (in_array($source, self::PERSON_SOURCES, true)) {
            return $this->personQueryFor($source);
        }
        if (! Schema::hasTable('economic_account_bindings')) {
            return null;
        }

        return match ($source) {
            'tax_filings' => [DB::table('tax_filings')->select('id as k_id', 'account_id as acct', 'created_at as ts'), 'id'],
            'help_answers' => [DB::table('assistance_responses')->select('id as k_id', 'responder_account_id as acct', 'created_at as ts'), 'id'],
            'listings' => [DB::table('marketplace_listings')->whereNull('deleted_at')->select('id as k_id', 'seller_account_id as acct', 'created_at as ts'), 'id'],
            'trades_bought' => [DB::table('marketplace_orders')->where('status', 'settled')->select('id as k_id', 'buyer_account_id as acct', 'updated_at as ts'), 'id'],
            'trades_sold' => Schema::hasTable('marketplace_listings') ? [
                DB::table('marketplace_orders as o')->join('marketplace_listings as l', 'l.id', '=', 'o.listing_id')
                    ->where('o.status', 'settled')->select('o.id as k_id', 'l.seller_account_id as acct', 'o.updated_at as ts'),
                'o.id',
            ] : null,
            'joint_ledgers' => [DB::table('joint_ledger_parties')->select('id as k_id', 'account_id as acct', 'created_at as ts'), 'id'],
            default => null,
        };
    }

    /**
     * A fresh query for a source that names the person: k_id, usr (the person), ts.
     *
     * work_postings: the person is the agent of the organization that posted. The table keeps no
     * poster, so the agent at the time of the sweep stands for the organization.
     * budget_votes: a member's vote cast in the chamber vote of a budget enactment (F-LEG-039).
     * Yes, no and abstain all count: the act is taking part, never the side. The walk is over
     * the budget enactment proposals, a small table read by its key. The votes of one batch of
     * proposals are then read by vote id (votersOf). The large table of votes is never walked.
     *
     * @return array{0: Builder, 1: string}|null
     */
    private function personQueryFor(string $source): ?array
    {
        return match ($source) {
            'work_postings' => Schema::hasTable('organizations') ? [
                DB::table('work_postings as w')->join('organizations as o', 'o.id', '=', 'w.organization_id')
                    ->whereNull('w.deleted_at')->whereNotNull('o.agent_user_id')
                    ->select('w.id as k_id', 'o.agent_user_id as usr', 'w.created_at as ts'),
                'w.id',
            ] : null,
            'budget_votes' => Schema::hasTable('vote_casts') && Schema::hasTable('legislature_members') ? [
                DB::table('chamber_vote_proposals')
                    ->where('kind', \App\Models\ChamberVoteProposal::KIND_BUDGET_ENACTMENT)->whereNotNull('vote_id')
                    ->select('id as k_id', 'vote_id as vote'),
                'id',
            ] : null,
            default => null,
        };
    }

    /** The most votes read in one query: one chamber vote holds at most one vote for each member. */
    private const VOTES_PER_READ = 20;

    /**
     * The members who voted in these chamber votes: person => the time of the first vote. The
     * votes are read by vote id, a few votes at a time.
     *
     * @param  list<string>  $voteIds
     * @return array<string, \Carbon\CarbonInterface>
     */
    private function votersOf(array $voteIds): array
    {
        $firsts = [];
        foreach (array_chunk(array_values(array_unique($voteIds)), self::VOTES_PER_READ) as $ids) {
            $rows = DB::table('vote_casts as c')->join('legislature_members as m', 'm.id', '=', 'c.member_id')
                ->whereIn('c.vote_id', $ids)->whereNotNull('m.user_id')
                ->get(['m.user_id as usr', 'c.cast_at as ts']);
            foreach ($rows as $row) {
                $ts = $row->ts === null ? Carbon::now() : Carbon::parse($row->ts);
                $usr = (string) $row->usr;
                if (! isset($firsts[$usr]) || $ts->lt($firsts[$usr])) {
                    $firsts[$usr] = $ts;
                }
            }
        }

        return $firsts;
    }

    /** Award one personal economy achievement to one person now. False when the person holds it already. */
    public function awardOne(string $key, string $userId, ?\Carbon\CarbonInterface $at = null): bool
    {
        return $userId !== '' && $this->awardMany($key, [$userId => $at ?? Carbon::now()]) > 0;
    }

    /**
     * Read one source in batches from its saved cursor and award the people its rows prove.
     *
     * @param  callable(array{source:string,scanned:int,awarded:int,batch:int,cursor:?string}):void  $progress
     * @return array{scanned: int, awarded: int, finished: bool}
     */
    public function runSource(string $source, int $batch, ?int $maxBatches, callable $progress): array
    {
        $spec = $this->queryFor($source);
        if ($spec === null || ! self::ready()) {
            return ['scanned' => 0, 'awarded' => 0, 'finished' => true];
        }
        [, $keyset] = $spec;
        $key = self::SOURCES[$source][0];
        $cursor = $this->cursor($source);
        $scanned = 0;
        $awarded = 0;
        $batches = 0;

        while (true) {
            if ($maxBatches !== null && $batches >= $maxBatches) {
                return ['scanned' => $scanned, 'awarded' => $awarded, 'finished' => false];
            }
            [$q] = $this->queryFor($source);
            $q->orderBy($keyset);
            if ($cursor !== null) {
                $q->where($keyset, '>', $cursor);
            }
            $rows = $q->limit($batch)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $batches++;

            // Accounts of this batch -> their people, one indexed read.
            $direct = in_array($source, self::PERSON_SOURCES, true);
            $accounts = $direct ? [] : $rows->pluck('acct')->filter()->map(fn ($a) => (string) $a)->unique()->values()->all();
            $owners = $accounts === [] ? collect() : DB::table('economic_account_bindings')
                ->where('owner_type', 'users')->whereIn('account_id', $accounts)->pluck('owner_id', 'account_id');
            $firsts = $source === 'budget_votes' ? $this->votersOf($rows->pluck('vote')->filter()->map(fn ($v) => (string) $v)->all()) : [];
            foreach ($rows as $row) {
                $scanned++;
                $cursor = (string) $row->k_id;
                if ($source === 'budget_votes') {
                    continue; // the voters of this batch are read above
                }
                $owner = $direct ? ($row->usr ?? null) : ($owners[(string) $row->acct] ?? null);
                if ($owner === null) {
                    continue;
                }
                $owner = (string) $owner;
                $ts = $row->ts === null ? Carbon::now() : Carbon::parse($row->ts);
                if (! isset($firsts[$owner]) || $ts->lt($firsts[$owner])) {
                    $firsts[$owner] = $ts;
                }
            }
            $awarded += $this->awardMany($key, $firsts);

            $this->saveCursor($source, $cursor);
            $progress(['source' => $source, 'scanned' => $scanned, 'awarded' => $awarded, 'batch' => $rows->count(), 'cursor' => $cursor]);

            if ($rows->count() < $batch) {
                break;
            }
        }
        $this->saveCursor($source, null);

        return ['scanned' => $scanned, 'awarded' => $awarded, 'finished' => true];
    }

    /**
     * Award one key to many people at once. A person who holds it already is left as is.
     *
     * @param  array<string, \Carbon\CarbonInterface>  $firsts  user id => date of the act
     */
    public function awardMany(string $key, array $firsts): int
    {
        if (! self::ready() || $firsts === []) {
            return 0;
        }
        $meta = Catalog::get($key);
        if ($meta['scope'] !== Catalog::SCOPE_PERSONAL || ! str_starts_with($key, 'ACH-ECO-')) {
            throw new \InvalidArgumentException("[{$key}] is not a personal economy achievement.");
        }
        $have = DB::table('economy_achievements')->where('award_key', $key)
            ->whereIn('user_id', array_keys($firsts))->pluck('user_id')->map(fn ($u) => (string) $u)->all();
        $rows = [];
        foreach ($firsts as $userId => $at) {
            if (in_array((string) $userId, $have, true)) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::uuid(),
                'user_id' => (string) $userId,
                'award_key' => $key,
                'earned_at' => $at,
                'shown_on_profile' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        return $rows === [] ? 0 : DB::table('economy_achievements')->insertOrIgnore($rows);
    }

    /**
     * The person's own economy achievements, newest first. For that person only.
     *
     * @return list<array{award_key: string, title_key: string, earned_at: string, shown: bool}>
     */
    public function mine(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }

        return DB::table('economy_achievements')->where('user_id', $userId)->orderByDesc('earned_at')
            ->get(['award_key', 'earned_at', 'shown_on_profile'])
            ->filter(fn ($r) => Catalog::has((string) $r->award_key))
            ->map(fn ($r) => [
                'award_key' => (string) $r->award_key,
                'title_key' => Catalog::get((string) $r->award_key)['title_key'],
                'earned_at' => Carbon::parse($r->earned_at)->toIso8601String(),
                'shown' => (bool) $r->shown_on_profile,
            ])->values()->all();
    }

    /** Show or hide one earned achievement on the profile. False when the person has not earned it. */
    public function setShown(string $userId, string $key, bool $shown): bool
    {
        if (! self::ready()) {
            return false;
        }

        return DB::table('economy_achievements')->where('user_id', $userId)->where('award_key', $key)
            ->update(['shown_on_profile' => $shown, 'updated_at' => now()]) > 0;
    }

    /**
     * The profile list: the ledger rows, plus the economy rows the viewer may see. The person
     * sees all of their own. Anyone else sees only the ones the person chose to show.
     *
     * @param  list<array<string, mixed>>  $ledgerRows  JourneyService::achievementsFor()
     * @return list<array<string, mixed>>
     */
    public function mergeForProfile(array $ledgerRows, string $subjectId, bool $isSelf): array
    {
        if (! self::ready()) {
            return $ledgerRows;
        }
        $q = DB::table('economy_achievements')->where('user_id', $subjectId);
        if (! $isSelf) {
            $q->where('shown_on_profile', true);
        }
        foreach ($q->get(['id', 'award_key', 'earned_at']) as $r) {
            if (! Catalog::has((string) $r->award_key)) {
                continue;
            }
            $ledgerRows[] = [
                'id' => (string) $r->id,
                'award_key' => (string) $r->award_key,
                'title' => Catalog::get((string) $r->award_key)['title_key'],
                'earned_at' => Carbon::parse($r->earned_at)->toIso8601String(),
            ];
        }
        usort($ledgerRows, fn ($a, $b) => strcmp((string) ($b['earned_at'] ?? ''), (string) ($a['earned_at'] ?? '')));

        return $ledgerRows;
    }

    public function cursor(string $source): ?string
    {
        if (! Schema::hasTable('achievement_sweep_cursors')) {
            return null;
        }
        $v = DB::table('achievement_sweep_cursors')->where('key', self::cursorKey($source))->value('cursor');

        return $v === null ? null : (string) $v;
    }

    public function resetCursor(string $source): void
    {
        $this->saveCursor($source, null);
    }

    private function saveCursor(string $source, ?string $cursor): void
    {
        if (! Schema::hasTable('achievement_sweep_cursors')) {
            return;
        }
        DB::table('achievement_sweep_cursors')->updateOrInsert(
            ['key' => self::cursorKey($source)],
            ['cursor' => $cursor, 'updated_at' => now()],
        );
    }
}
