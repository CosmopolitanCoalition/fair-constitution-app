<?php

namespace App\Services\Flows\Offers;

/**
 * Lane GF8: the offer rules of the guided flows. The rules are data in each flow file, key `offer`:
 *
 *   "offer": [
 *     { "role": "R-10", "reason": "sp_offer_role" },          the person holds the role now
 *     { "work": "open-vote", "reason": "leg_offer_work" },     the person has this work open now
 *     { "empty": "routine", "reason": "rt_offer_empty" }       the person has not used this tool yet
 *   ]
 *
 * One rule names exactly one of role, work or empty. `reason` is a key of the flow's own catalogue:
 * one plain line on why the guide is offered now. It may hold {place} (the chamber, the court, the
 * committee or the town the fact is about). A new flow with this key needs no code change. A flow
 * with no `offer` key is never offered (it stays on the Learn by doing page).
 *
 * The kinds of work and the tools are fixed here, because each one is a read of the person's own
 * rows (OfferFacts). The linter (FlowValidator, resources/js/flows/offers.js) refuses any other.
 */
final class OfferRules
{
    /** The open work a rule may name, and what it is. */
    public const WORK = [
        'open-vote' => 'an open floor vote in a chamber where the person holds a seat and has not voted',
        'committee-meeting' => 'a called or open meeting of a committee the person chairs or is the alternate chair of',
        'petition' => 'a petition that takes names in a place where the person lives, not signed by the person',
        'open-election' => 'an election open for votes in a place where the person lives',
        'candidacy-open' => 'an election open for candidates in a place where the person lives',
        'appealable-case' => 'a case where the person is an active party, with a verdict and an appeal open now',
        // Work row W-0971: names the case, so a juror who starts the guide by voice votes on it.
        'jury-vote' => 'a seat as a juror on a jury whose case is in deliberation now',
    ];

    /** The tools a rule may name as not used yet. */
    public const EMPTY = [
        'task' => 'no task yet',
        'task_list' => 'no task list yet',
        'assistant' => 'no assistant with a name yet',
        'calendar' => 'no calendar event yet',
        'routine' => 'no routine yet',
        'screen' => 'no paired screen',
        'household' => 'nobody else in the person\'s household',
        'residency' => 'no place of residence declared',
        'box-people' => 'the owner is the only person on the box',
        'backup' => 'the owner, and no backup of the people yet',
        'map-data' => 'the owner, and the box does not hold the map of Earth yet',
        'box-link' => 'the owner, and no link to another box',
        'mesh-down' => 'the owner, and a linked box did not answer the last question of this box',
        'account' => 'no outside account connected',
        'voice' => 'no choice of how the assistant answers',
    ];

    /**
     * Work row W-0868: the offices that no guide is offered for, each with its reason. Every other
     * office a person may gain has a flow with a rule on its role. OfferRolePlaceTest fails for an
     * office that is in neither, or in both.
     * R-28 (board chair) left this list on 2026-12-22: the guide board-meeting-chair (W-0892) is offered on it.
     */
    public const NO_GUIDE = [
        'R-17' => 'Executive advisor. The office files no form: an advisor advises the executive and takes its seat on a vacancy. There is no act for a guide to teach.',
        'R-30' => 'Civil officer. The office files no form of its own: its work is the work of its department, and the guide of the department report belongs to the board (R-18).',
    ];

    public const ROLE = '/^R-\d{2}$/';

    private const KEY = '/^[a-z0-9_]+$/';

    /** How much each kind of fact weighs when the offers are ordered: open work first. */
    public const WEIGHT = ['work' => 300, 'role' => 200, 'empty' => 100];

    /**
     * The rules of a flow, in file order. A malformed rule is left out, so a flow from another lane
     * with no key, or a key this box does not know, gives no offer.
     *
     * @return list<array{kind: string, value: string, reason: string}>
     */
    public static function of(array $def): array
    {
        $out = [];
        foreach (is_array($def['offer'] ?? null) && array_is_list($def['offer']) ? $def['offer'] : [] as $rule) {
            if (self::faults($rule) === []) {
                $kind = self::kindOf($rule);
                $out[] = ['kind' => $kind, 'value' => (string) $rule[$kind], 'reason' => (string) $rule['reason']];
            }
        }

        return $out;
    }

    /**
     * The faults of one rule, as sentences. Empty: the rule is sound. The catalogue check of the
     * reason key is the linter's (FlowValidator).
     *
     * @return list<string>
     */
    public static function faults(mixed $rule): array
    {
        if (! is_array($rule) || array_is_list($rule)) {
            return ['an offer rule is an object.'];
        }
        $out = [];
        $kinds = array_values(array_intersect(['role', 'work', 'empty'], array_keys($rule)));
        if (count($kinds) !== 1) {
            $out[] = 'an offer rule names one of role, work or empty.';
        } else {
            $v = $rule[$kinds[0]];
            if ($kinds[0] === 'role' && ! (is_string($v) && preg_match(self::ROLE, $v))) {
                $out[] = 'role is a role id (R-10).';
            }
            if ($kinds[0] === 'work' && ! (is_string($v) && isset(self::WORK[$v]))) {
                $out[] = 'work is one of '.implode(', ', array_keys(self::WORK)).'.';
            }
            if ($kinds[0] === 'empty' && ! (is_string($v) && isset(self::EMPTY[$v]))) {
                $out[] = 'empty is one of '.implode(', ', array_keys(self::EMPTY)).'.';
            }
        }
        if (! is_string($rule['reason'] ?? null) || ! preg_match(self::KEY, $rule['reason'])) {
            $out[] = 'an offer rule needs its reason key.';
        }
        $extra = array_diff(array_keys($rule), ['role', 'work', 'empty', 'reason']);
        if ($extra !== []) {
            $out[] = 'an offer rule has no key '.implode(', ', $extra).'.';
        }

        return $out;
    }

    private static function kindOf(array $rule): string
    {
        foreach (['role', 'work', 'empty'] as $k) {
            if (array_key_exists($k, $rule)) {
                return $k;
            }
        }

        return 'role';
    }
}
