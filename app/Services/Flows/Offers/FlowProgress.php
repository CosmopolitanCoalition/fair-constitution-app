<?php

namespace App\Services\Flows\Offers;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeCompletions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane GF8: a person's own progress through the guided flows (the Learn by doing page).
 *
 *   flows   by flow id: practised, passed, done for real, and the check answers right the first time
 *   paths   by group (voter, legislator, judge, ...): the guides of the group, how many are done, the
 *           next one, and whether the person holds a role the group is for ("Legislator: 1 of 3")
 *
 * Only the person's own rows are read. No answer is read or kept: the first try is two counts on
 * flow_completions (first_right_count, first_question_count).
 *
 * The paths award nothing. The achievement ledger is written by AchievementService for a filed act
 * or a fact table, and a practice writes no act (PracticeCompletions::grants is empty until the
 * operator rules on practice and training). So there is no award here.
 */
final class FlowProgress
{
    private static ?bool $firstTry = null;

    public function __construct(private readonly FlowRegistry $flows, private readonly OfferFacts $facts) {}

    /**
     * @return array{flows: array<string, array>, paths: list<array>}
     */
    public function of(?User $user): array
    {
        // A flow with "listed": false (the first start) has no card, so it is in no path either.
        $defs = array_filter($this->flows->all(), fn ($d) => ($d['listed'] ?? true) !== false
            && ($d['runs'] ?? FlowRuns::TABLE) === FlowRuns::TABLE
            && in_array('person', (array) ($d['holders'] ?? []), true));
        $uid = $user !== null ? (string) $user->getKey() : null;
        $practice = $uid !== null ? $this->completions($uid) : [];
        $real = $uid !== null ? $this->realDone($uid) : [];
        $roles = $user !== null ? $this->facts->roles($user) : [];

        $flows = [];
        $groups = [];
        foreach ($defs as $id => $def) {
            $c = $practice[$id] ?? null;
            $flows[$id] = [
                'practised' => $c !== null,
                'passed' => (bool) ($c['passed'] ?? false),
                'real_done' => isset($real[$id]),
                'first_right' => $c['first_right'] ?? null,
                'first_of' => $c['first_of'] ?? null,
            ];
            $groups[is_string($def['group'] ?? null) ? $def['group'] : 'everyone'][] = $id;
        }
        $paths = [];
        foreach ($groups as $group => $ids) {
            usort($ids, fn ($a, $b) => [(int) ($defs[$a]['minutes'] ?? 0), $a] <=> [(int) ($defs[$b]['minutes'] ?? 0), $b]);
            $done = array_values(array_filter($ids, fn ($id) => $flows[$id]['practised'] || $flows[$id]['real_done']));
            $next = collect($ids)->first(fn ($id) => ! in_array($id, $done, true));
            $mine = false;
            foreach ($ids as $id) {
                $aud = (array) ($defs[$id]['audience'] ?? []);
                $mine = $mine || array_intersect($aud, $roles) !== [];
            }
            $paths[] = ['group' => $group, 'flows' => $ids, 'done' => count($done), 'of' => count($ids), 'next' => $next, 'mine' => $mine];
        }

        return ['flows' => $flows, 'paths' => $paths];
    }

    /** @return array<string, array{passed: bool, first_right: ?int, first_of: ?int}> */
    private function completions(string $uid): array
    {
        if (! PracticeCompletions::available()) {
            return [];
        }
        $first = self::firstTry();
        $out = [];
        foreach (DB::table(PracticeCompletions::TABLE)->where('user_id', $uid)->get() as $r) {
            $out[(string) $r->flow_id] = [
                'passed' => (bool) $r->passed,
                'first_right' => $first && $r->first_question_count !== null ? (int) $r->first_right_count : null,
                'first_of' => $first && $r->first_question_count !== null ? (int) $r->first_question_count : null,
            ];
        }

        return $out;
    }

    /** @return array<string, true> */
    private function realDone(string $uid): array
    {
        if (! FlowRuns::available()) {
            return [];
        }
        $out = [];
        foreach (DB::table(FlowRuns::TABLE)->where('user_id', $uid)->where('mode', 'real')->whereNotNull('finished_at')->distinct()->pluck('flow_id') as $id) {
            $out[(string) $id] = true;
        }

        return $out;
    }

    /** True when flow_completions has the first-try counts (migration 2027_01_14_100100). */
    public static function firstTry(): bool
    {
        try {
            // Only a yes is kept, and only on a box. A test run makes and drops tables in one process, so it reads each time.
            if (app()->runningUnitTests()) {
                return Schema::hasColumn(PracticeCompletions::TABLE, 'first_question_count');
            }

            return (self::$firstTry ?? false) ?: (self::$firstTry = Schema::hasColumn(PracticeCompletions::TABLE, 'first_question_count'));
        } catch (\Throwable) {
            return false;
        }
    }

    public static function reset(): void
    {
        self::$firstTry = null;
    }
}
