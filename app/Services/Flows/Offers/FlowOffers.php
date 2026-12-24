<?php

namespace App\Services\Flows\Offers;

use App\Support\ReaderLanguage;
use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Notifier\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF8: the guides the box offers a person now. One owner of the decision.
 *
 *   for(user)               the offers, most relevant first (the Today strip shows the first three)
 *   newCount(user)          the offers not shown yet (the badge of the Learn menu)
 *   seen(user, ids)         the Today strip showed them: each offer shows as new once
 *   dismiss(user, id, ever) "Not now" hides it for SNOOZE_DAYS; "Do not show again" for good
 *   noticeRoleGains(user)   one notice for each role the person gained since the last check; a role
 *                           whose training is still owed gets the notice to complete the training
 *
 * THE RULES ARE DATA. Each flow file lists its rules under `offer` (OfferRules has the format): a
 * role the person holds, work open to the person now, or a tool not used yet. A flow with no rule
 * is not offered. The facts are the person's own (OfferFacts); the decision reads no other person.
 *
 * NEVER AGAIN AFTER DONE. A flow the person finished, in practice (flow_completions) or for real (a
 * finished real run in flow_runs), is not offered. The Learn by doing page and the spoken list still
 * list every guide: a person who asks gets it.
 *
 * Ordering: open work weighs most, then a role, then an empty tool (OfferRules::WEIGHT). An offer
 * not shown yet comes first among equals. Ties keep the order of the flow ids.
 */
final class FlowOffers
{
    public const TABLE = 'flow_offer_marks';

    /** The row of a person that keeps the roles seen at the last check. Not a flow id (ids start with a letter). */
    public const ROLES_ROW = '_roles';

    public const SNOOZE_DAYS = 7;

    public const TODAY_MAX = 3;

    private const UNSEEN_BONUS = 50;

    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly OfferFacts $facts,
        private readonly SpokenWords $words,
    ) {}

    public static function available(): bool
    {
        return OfferFacts::has(self::TABLE);
    }

    /**
     * The offers of a person now, most relevant first.
     *
     * @return list<array<string, mixed>>
     */
    public function for(?User $user): array
    {
        // A box that has not run the database update of this lane offers nothing.
        if ($user === null || ! self::available()) {
            return [];
        }
        // The facts are read fresh for each decision: one object may serve several requests.
        $this->facts->forget();
        $uid = (string) $user->getKey();
        $marks = $this->marks($uid);
        $done = $this->finished($uid);
        $out = [];
        $order = 0;
        foreach ($this->flows->all() as $id => $def) {
            $order++;
            if (! self::offerable($def) || isset($done[$id]) || self::hidden($marks[$id] ?? null)) {
                continue;
            }
            $best = null;
            foreach (OfferRules::of($def) as $rule) {
                $fact = $this->fact($user, $uid, $rule);
                if ($fact !== null && ($best === null || OfferRules::WEIGHT[$rule['kind']] > OfferRules::WEIGHT[$best[0]['kind']])) {
                    $best = [$rule, $fact];
                }
            }
            if ($best === null) {
                continue;
            }
            $new = ($marks[$id]->seen_at ?? null) === null;
            $out[] = $this->offer($def, $best[0], $best[1], $new) + ['_rank' => OfferRules::WEIGHT[$best[0]['kind']] + ($new ? self::UNSEEN_BONUS : 0), '_order' => $order];
        }
        usort($out, fn ($a, $b) => [$b['_rank'], $a['_order']] <=> [$a['_rank'], $b['_order']]);

        return array_map(function ($o) {
            unset($o['_rank'], $o['_order']);

            return $o;
        }, $out);
    }

    /** The number of offers not shown yet. */
    public function newCount(?User $user): int
    {
        return count(array_filter($this->for($user), fn ($o) => $o['new']));
    }

    /** The Today strip showed these offers: each shows as new only once. Returns the number marked. */
    public function seen(User $user, array $flowIds): int
    {
        if (! self::available()) {
            return 0;
        }
        $uid = (string) $user->getKey();
        $ids = array_values(array_filter(array_unique($flowIds), fn ($id) => is_string($id) && $this->flows->get($id) !== null));
        $n = 0;
        foreach (array_slice($ids, 0, 20) as $id) {
            $this->ensure($uid, $id);
            $n += DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', $id)->whereNull('seen_at')
                ->update(['seen_at' => now(), 'updated_at' => now()]);
        }

        return $n;
    }

    /** "Not now" hides the offer for SNOOZE_DAYS; "Do not show again" ($forever) hides it for good. */
    public function dismiss(User $user, string $flowId, bool $forever): bool
    {
        if (! self::available() || $this->flows->get($flowId) === null) {
            return false;
        }
        $uid = (string) $user->getKey();
        $this->ensure($uid, $flowId);
        $row = DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', $flowId);
        $row->clone()->update($forever ? ['never' => true, 'updated_at' => now()]
            : ['snoozed_until' => now()->addDays(self::SNOOZE_DAYS), 'updated_at' => now()]);
        $row->clone()->whereNull('seen_at')->update(['seen_at' => now()]);

        return true;
    }

    /**
     * One notice for each role the person gained since the last check, through the one notifier.
     * The first check of a person keeps the roles and sends nothing: a role held before this box
     * offered guides is not news. A role lost and gained again is a new gain. Two checks at the
     * same moment send one notice: only the check that moves the kept roles sends.
     *
     * @return list<string> the roles a notice went out for
     */
    public function noticeRoleGains(User $user): array
    {
        if (! self::available()) {
            return [];
        }
        $this->facts->forget();
        $uid = (string) $user->getKey();
        $roles = $this->facts->roles($user);
        sort($roles);
        $now = json_encode($roles);
        $row = DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', self::ROLES_ROW)->first();
        if ($row === null) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => $uid, 'flow_id' => self::ROLES_ROW,
                'roles' => $now, 'never' => false, 'created_at' => now(), 'updated_at' => now()]);

            return [];
        }
        if ($row->roles === $now) {
            return [];
        }
        $old = json_decode((string) $row->roles, true);
        $gained = array_values(array_diff($roles, is_array($old) ? $old : []));
        $moved = DB::table(self::TABLE)->where('id', $row->id)->where('roles', $row->roles)->update(['roles' => $now, 'updated_at' => now()]);
        if ($moved !== 1 || $gained === []) {
            return [];
        }
        $marks = $this->marks($uid);
        $done = $this->finished($uid);
        $sent = [];
        // Ruling 2026-12-19 (rubric flow-office-offer): a person who gains an office gets a notice
        // to complete its training. The owed tracks come from the one reader of seated holders.
        $owed = rescue(fn () => app(\App\Services\Education\SeatedMemberTrainingService::class)->owedTracks($user, $gained), [], false);
        foreach ($gained as $role) {
            if (isset($owed[$role])) {
                $start = app(\App\Services\Education\TrainingStart::class);
                $flow = $start->flow($user, $owed[$role]);
                $def = $flow !== null ? $this->flows->get($flow) : null;
                // Lane reader-language: the notice is made in the language of the person who gets it.
                ReaderLanguage::as($user, function () use ($def, $uid, $start, $user, $owed, $role) {
                    $body = __('The training is a short guide of the tools of the office, followed by a few questions. It starts when you open the tools of the office.');
                    if ($def !== null) {
                        $body .= ' '.__('You can also start it now in Learn: :title.', ['title' => $this->words->t($def, $def['title'] ?? null)]);
                    }
                    // Work row W-0963: the notice carries the address of the training (the guide the lesson names, in
                    // practice mode; with none, the lesson page of the track). A tap on the notice opens it.
                    $body .= ' '.__('Open this notice to start the training.');
                    app(Notifier::class)->toPerson($uid, 'learn', 2, __('Complete the training of your new office'), $body,
                        'office-training:'.$owed[$role].':'.now()->format('YmdHis'), ['open' => $start->href($user, $owed[$role])]);
                });
                $sent[] = $role;

                continue;
            }
            foreach ($this->flows->all() as $id => $def) {
                if (! self::offerable($def) || isset($done[$id]) || ($marks[$id]->never ?? false)) {
                    continue;
                }
                $rule = collect(OfferRules::of($def))->first(fn ($r) => $r['kind'] === 'role' && $r['value'] === $role);
                if ($rule === null) {
                    continue;
                }
                $detail = $this->facts->roleDetail($uid, $role);
                // Lane reader-language: the notice is made in the language of the person who gets it.
                ReaderLanguage::as($user, function () use ($def, $rule, $detail, $uid, $role) {
                    $reason = $this->reasonText($def, $rule['reason'], $detail['place']);
                    $title = $this->words->t($def, $def['title'] ?? null);
                    app(Notifier::class)->toPerson($uid, 'learn', 2, __('A guide for your new role'),
                        trim($reason.' '.__('Try the guide: :title.', ['title' => $title])),
                        'flow-offer:'.$role.':'.now()->format('YmdHis'));
                });
                $this->ensure($uid, $id);
                DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', $id)->update(['notified_at' => now(), 'updated_at' => now()]);
                $sent[] = $role;
                break; // One notice for one role gain.
            }
        }

        return $sent;
    }

    /** The plain line of an offer's reason, in the box's language, the place filled in. */
    public function reasonText(array $def, string $key, ?string $place): string
    {
        $words = $place ?? $this->words->t(['catalogue' => 'c_flow_launch'], 'offer_place_any');

        return $this->words->t($def, $key, ['place' => $words]);
    }

    /** True for a flow the box may offer: a flow of the flow page, held by a person, with offer rules. */
    public static function offerable(array $def): bool
    {
        return ($def['listed'] ?? true) !== false
            && ($def['runs'] ?? FlowRuns::TABLE) === FlowRuns::TABLE
            && in_array('person', (array) ($def['holders'] ?? []), true)
            && OfferRules::of($def) !== [];
    }

    // ------------------------------------------------------------------

    /** @return array{subject: string, place: ?string, since: ?string}|null */
    private function fact(User $user, string $uid, array $rule): ?array
    {
        return match ($rule['kind']) {
            'role' => in_array($rule['value'], $this->facts->roles($user), true)
                ? ['subject' => ''] + $this->facts->roleDetail($uid, $rule['value']) : null,
            'work' => $this->facts->work($uid, $rule['value']),
            'empty' => $this->facts->isEmpty($uid, $rule['value']) ? ['subject' => '', 'place' => null, 'since' => null] : null,
            default => null,
        };
    }

    private function offer(array $def, array $rule, array $fact, bool $new): array
    {
        $id = (string) $def['id'];
        $modes = (array) ($def['modes'] ?? ['real']);
        $subject = (string) ($fact['subject'] ?? '');
        // Start the real flow from the offer when the fact names the thing to act on (an open vote),
        // or when the act needs no thing (a routine, the ballot of an open election). A role alone
        // offers the practice: the act itself needs its subject on its own page.
        $start = $rule['kind'] !== 'role' && in_array('real', $modes, true)
            ? '/flows/'.$id.($subject !== '' ? '?subject='.rawurlencode($subject) : '') : null;

        return [
            'flow' => $id,
            // Work row W-0868: the Community home shows the guides of its own space.
            'space' => is_string($def['space'] ?? null) ? $def['space'] : null,
            'catalogue' => (string) $def['catalogue'],
            'title' => (string) $def['title'],
            'learn' => is_string($def['learn'] ?? null) ? $def['learn'] : null,
            'minutes' => is_int($def['minutes'] ?? null) ? $def['minutes'] : null,
            'kind' => $rule['kind'],
            'fact' => $rule['value'],
            'reason' => $rule['reason'],
            'reason_text' => $this->reasonText($def, $rule['reason'], $fact['place'] ?? null),
            'place' => $fact['place'] ?? null,
            'since' => $fact['since'] ?? null,
            'subject' => $subject,
            'new' => $new,
            'start_href' => $start,
            'practice_href' => in_array('practice', $modes, true) ? '/flows/'.$id.'?mode=practice' : null,
        ];
    }

    private static function hidden(?object $mark): bool
    {
        if ($mark === null) {
            return false;
        }
        if ((bool) $mark->never) {
            return true;
        }

        return $mark->snoozed_until !== null && now()->lt(\Illuminate\Support\Carbon::parse($mark->snoozed_until));
    }

    /** @return array<string, object> the person's marks, by flow id */
    private function marks(string $uid): array
    {
        if (! self::available()) {
            return [];
        }

        return DB::table(self::TABLE)->where('user_id', $uid)->where('flow_id', '!=', self::ROLES_ROW)->limit(500)->get()
            ->keyBy(fn ($r) => (string) $r->flow_id)->all();
    }

    /** @return array<string, true> the flows the person finished, in practice or for real */
    private function finished(string $uid): array
    {
        $ids = [];
        if (PracticeCompletions::available()) {
            foreach (DB::table(PracticeCompletions::TABLE)->where('user_id', $uid)->pluck('flow_id') as $id) {
                $ids[(string) $id] = true;
            }
        }
        if (FlowRuns::available()) {
            foreach (DB::table(FlowRuns::TABLE)->where('user_id', $uid)->where('mode', 'real')->whereNotNull('finished_at')->distinct()->pluck('flow_id') as $id) {
                $ids[(string) $id] = true;
            }
        }

        return $ids;
    }

    private function ensure(string $uid, string $flowId): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => $uid, 'flow_id' => $flowId,
            'never' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
}
