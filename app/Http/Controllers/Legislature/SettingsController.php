<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Legislature\Concerns\ResolvesChamber;
use App\Models\ConstitutionalSettings;
use App\Models\Legislature;
use App\Models\SettingChange;
use App\Services\ConstitutionalValidator;
use App\Services\Settings\SettingReach;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-C5 — Settings register (PHASE_C_DESIGN_frontend.md §B.11; surface
 * legislature/settings). The 17-key amendable register: resolved value
 * (parent-chain inheritance surfaced honestly), hardened bounds from the
 * PROTECTED validator's SETTING_BOUNDS, enacting-act provenance from
 * setting_changes, per-row propose-change deep-link into the Bills intro
 * (pre-targeted F-LEG-031 path), and the changes-history table — the
 * Phase C exit-criterion receipt ("60 → 48 · Act … · dependent clocks
 * re-derived").
 *
 * Public read; zero writes on this surface — proposals are BILLS.
 */
class SettingsController extends Controller
{
    use ResolvesChamber;

    public function __construct(private readonly ConstitutionalEngine $engine)
    {
    }

    /**
     * The 17 amendable keys, in the register's display order (mockup
     * legislature/settings.html SETTINGS[]). Values resolve through the
     * jurisdiction chain; bounds come from ConstitutionalValidator.
     */
    public const REGISTER_KEYS = [
        'election_interval_months',
        'voting_method',
        'legislature_min_seats',
        'legislature_max_seats',
        'special_election_min_days',
        'special_election_max_days',
        'supermajority_numerator',
        'supermajority_denominator',
        'max_days_between_meetings',
        // Ruling floor-vote-closing (2026-12-19): the hours a floor vote stays open.
        'floor_vote_hours',
        'emergency_powers_max_days',
        'civil_appointment_years',
        'judicial_appointment_years',
        'residency_confirmation_days',
        // Work row W-1069: the vouchers that verify a resident.
        'residency_vouchers_required',
        // Ruling mesh-handback-unreachable (2026-12-19, night): the wait for a node that does not answer, for this place.
        'mesh_unreachable_wait_days',
        'initiative_petition_threshold_pct',
        'judiciary_is_elected',
        'worker_rep_min_employees',
        'worker_rep_parity_employees',
        // Wave 6 (item 7) — the structural keys the engine reads but no act
        // could set: the Type B seats per constituent, the activation curve
        // and the critical-population threshold (CLK-06).
        'type_b_seats_per_child',
        // Ruling 2026-12-19 (bill-readings): the number of readings of a bill.
        'bill_readings',
        // Ruling 2026-12-19 (appeal-time-limit): the days to appeal a closed case.
        'appeal_period_days',
        // Rulings 2026-12-19, night: votes of committees and boards close; the Speaker's power over
        // an open floor vote; the days a waiting question stays and the minority that forces it.
        'body_vote_hours',
        'speaker_open_vote_power',
        'waiting_question_days',
        'waiting_question_minority_pct',
        // Work row W-1059: the days a jury has to vote when the judge sets no time.
        'jury_vote_default_days',
        'critical_population_threshold',
        'activation_tier_enabled',
        'activation_tier_k',
        'activation_tier_exponent',
        'activation_tier_floor',
        'activation_tier_cap',
        // Ruling 2026-12-19, night (box-settings-constitutional): the residents at which each
        // institution opens by itself, and the smallest election board.
        'breakpoint_committees',
        'breakpoint_executive',
        'breakpoint_court',
        'breakpoint_departments',
        'breakpoint_election_board',
        'election_board_min_members',
        // Phase L (slice L-1) — the monetary levers. Until now the register
        // showed 17 keys and NONE of the economy dials, so a founder set a
        // currency and a stipend at setup and no screen ever showed them
        // again. They are amendable settings like any other and belong here;
        // BillController also builds the F-LEG-031 key dropdown from this
        // list, so omitting them made them undraftable as well as invisible.
        'stipend_enabled',
        'stipend_funding_source',
        'civic_stipend_floor',
        'stipend_bump_cap',
        'pay_node_operator',
        'pay_social_moderator',
        'pay_office_holder',
        'stipend_interval',
        'stipend_period_days',
        'issuance_rate_bps',
        'inflation_target_bps',
        // powers-age lane (W-0716): the age of consent and majority (Art. V §5). Its bound and
        // its act (F-LEG-047, encompassing jurisdictions only) come from AgeOfMajority.
        \App\Services\Powers\AgeOfMajority::KEY,
    ];

    /** Display meta per key (clock annotations — mockup grammar). */
    private function meta(): array
    {
        return [
        'election_interval_months'          => __('5-year default'),
        'voting_method'                     => __('PR-STV with Droop quota'),
        'legislature_min_seats'             => __('floor 5'),
        'legislature_max_seats'             => __('ceiling 9, mandatory subdivision above'),
        'special_election_min_days'         => __('the special-election window'),
        'special_election_max_days'         => __('the special-election window'),
        'supermajority_numerator'           => __('with denominator: the supermajority fraction'),
        'supermajority_denominator'         => __('ceil(serving × n/d) of all serving'),
        'max_days_between_meetings'         => __('longest gap between meetings'),
        'floor_vote_hours'                  => __('hours from the opening of a floor vote to its closing time'),
        'emergency_powers_max_days'         => __('hardened ceiling of 90 days'),
        'civil_appointment_years'           => __('appointment term length'),
        'judicial_appointment_years'        => __('in lockstep with civil appointments'),
        'residency_confirmation_days'       => __('days of presence that confirm residency'),
        'residency_vouchers_required'       => __('verified residents who vouch before a person is verified, default 2'),
        'mesh_unreachable_wait_days'        => __('days this place waits for a node that does not answer; empty means the value of the mesh'),
        'initiative_petition_threshold_pct' => __('% of jurisdiction population'),
        'judiciary_is_elected'              => __('appointed is the default'),
        'worker_rep_min_employees'          => __('first worker board seat'),
        'worker_rep_parity_employees'       => __('worker/shareholder parity'),
        'bill_readings'                     => __('readings of a bill before the final vote, default 3'),
        'appeal_period_days'                => __('days to appeal a closed case; 0 or empty means no limit, the default'),
        'body_vote_hours'                   => __('hours from the opening of a committee or board vote to its closing time, default 72'),
        'speaker_open_vote_power'           => __('2: the Speaker ends or moves an open floor vote, the default · 1: moves its closing time only · 0: no power'),
        'waiting_question_days'             => __('days a waiting question stays before it expires, default 30'),
        'waiting_question_minority_pct'     => __('percent of the serving members that requires a waiting question to be put, default 20'),
        'jury_vote_default_days'            => __('days a jury has to vote when the judge sets no time, default 7'),
        'type_b_seats_per_child'            => __('equal seats per constituent · the Type B ladder starts here'),
        'critical_population_threshold'     => __('residents that boot a place'),
        'activation_tier_enabled'           => __('activation curve on (1) or off (0)'),
        'activation_tier_k'                 => __('activation curve k · threshold = clamp(ceil(k · P^(1/exponent)), floor, cap)'),
        'activation_tier_exponent'          => __('activation curve exponent'),
        'activation_tier_floor'             => __('activation curve resident floor'),
        'activation_tier_cap'               => __('activation curve resident cap'),
        'breakpoint_committees'             => __('confirmed residents at which the standing committees open, default 3,500'),
        'breakpoint_executive'              => __('confirmed residents at which the executive opens, default 5,000'),
        'breakpoint_court'                  => __('confirmed residents at which the court opens, default 5,000'),
        'breakpoint_departments'            => __('confirmed residents at which the departments open, default 8,000'),
        'breakpoint_election_board'         => __('confirmed residents at which the place forms an election board of its own, default 20,000'),
        'election_board_min_members'        => __('smallest number of members with which an election board takes over from the first board, default 3'),
        // Phase L — monetary levers. All dual-door: a chamber cannot vote
        // itself a raise without its constituents' consent.
        'stipend_enabled'                   => __('the civic stipend runs · needs two approvals'),
        'stipend_funding_source'            => __('minted, or drawn from the treasury · needs two approvals'),
        'civic_stipend_floor'               => __('everyone with active residency receives this · needs two approvals'),
        'stipend_bump_cap'                  => __('ceiling on the SUM of role differentials · needs two approvals'),
        'pay_node_operator'                 => __('role differential · needs two approvals'),
        'pay_social_moderator'              => __('role differential · needs two approvals'),
        'pay_office_holder'                 => __('role differential · needs two approvals'),
        'stipend_interval'                  => __('payout cadence · needs two approvals'),
        'stipend_period_days'               => __('sweep period · needs two approvals'),
        'issuance_rate_bps'                 => __('basis points · Art. V §5 · needs two approvals'),
        'inflation_target_bps'              => __('basis points · Art. V §5 · needs two approvals'),
        // powers-age lane (W-0716)
        'age_of_majority'                   => __('years · default 18 · set only by an encompassing jurisdiction · never limits voting or standing for office'),
            ];
    }

    /** The civil/judicial lockstep pair renders as one joined row. */
    public const LOCKSTEP_KEYS = ['civil_appointment_years', 'judicial_appointment_years'];

    public function show(Request $request, Legislature $legislature): Response
    {
        $legislature->loadMissing('jurisdiction');

        $viewer = $this->viewerMember($legislature, $request->user());
        $jid    = (string) $legislature->jurisdiction_id;
        $history = null;
        $historyPage = function () use (&$history, $request, $jid, $legislature) {
            return $history ??= (new \App\Support\CivicHistoryDirectory)->page($request, 'changes', $jid, '/legislatures/'.$legislature->id.'/settings');
        };

        return Inertia::render('Legislature/Settings', [
            'surface'       => SurfaceMeta::for('legislature/settings'),
            'legislature'   => fn () => $this->legislatureProps($legislature),
            'settings'      => fn () => $this->register($jid),
            'lockstepKeys'  => self::LOCKSTEP_KEYS,
            'hardenedFloor' => [
                'supermajority_floor'     => __('majority + 1'),
                'proportionality_ratchet' => true,
                'note'                    => __('No UI, admin panel, or legislative act can carry an out-of-range value. The engine rejects pre-vote with citation, and the rejection itself is chained.'),
            ],
            'changes'       => fn () => $historyPage()['records'],
            'change_pages'  => fn () => $historyPage()['pagination'],
            'can'           => ['propose' => $viewer !== null],
        ]);
    }

    /**
     * F-LEG-031 — propose a constitutional-setting amendment directly from the
     * register (R-C, the walkable amendment door): the register is where you SEE
     * a setting, so it is where you propose changing it. This files the dedicated
     * Amendable Setting Change form through the engine, which INTRODUCES a
     * pre-targeted setting bill (act_type setting_change). The value takes effect
     * only at ENACTMENT — a peg-quorum floor vote, after which EnactmentService
     * writes the setting_changes ledger row, mutates constitutional_settings, and
     * re-derives dependent clocks; the change then appears on /system/amendments.
     * Bounds are enforced pre-vote by the PROTECTED validator, so an out-of-range
     * value refuses here with citation and a rejected=true chain entry — never a
     * silent write. (The per-row "draft the full bill" deep-link into the Bills
     * intro, F-LEG-003 with custom law text, stays as the long-form path.)
     */
    public function amend(Request $request, Legislature $legislature): RedirectResponse
    {
        $validated = $request->validate([
            'setting_key' => ['required', 'string'],
            'value'       => ['required'],
            'title'       => ['nullable', 'string'],
        ]);

        $value = $validated['value'];

        // powers-age lane (W-0716): the age of majority is amended by its own act, F-LEG-047,
        // which only an encompassing jurisdiction may file.
        if ($validated['setting_key'] === \App\Services\Powers\AgeOfMajority::KEY) {
            try {
                $this->engine->file('F-LEG-047', $request->user(), [
                    'legislature_id' => (string) $legislature->id,
                    // Passed as given: the act refuses anything that is not a whole number in the bound.
                    'value'          => $value,
                ]);
            } catch (ConstitutionalViolation $violation) {
                return back()->withErrors(['constitution' => $violation->getMessage().' ('.$violation->citation.')']);
            }

            return back()->with('status', __('The age of majority act is filed. It takes effect only when the chamber adopts it.'));
        }

        // Work row W-0712: zero Type B seats is a two-door amendment. The register files it
        // with the mark that the constituent places must also consent.
        $twoDoorZero = $validated['setting_key'] === \App\Services\Legislature\TypeBResize::SETTING
            && \App\Services\Legislature\TypeBResize::needsConstituentDoor($validated['setting_key'], $value);

        try {
            $this->engine->file('F-LEG-031', $request->user(), [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'setting_key'     => $validated['setting_key'],
                // Same coercion the Bills path uses: a numeric string becomes a
                // number so the bounds check compares like with like.
                'value'           => is_numeric($value) ? $value + 0 : $value,
                'title'           => $validated['title'] ?? __('Amend :setting_key', ['setting_key' => $validated['setting_key']]),
            ] + ($twoDoorZero ? ['requires_constituent_consent' => true] : []));
        } catch (ConstitutionalViolation $violation) {
            return back()->withErrors([
                'constitution' => $violation->getMessage().' ('.$violation->citation.')',
            ]);
        }

        if ($twoDoorZero) {
            return back()->with('status', __('The amendment for zero Type B seats is filed. It needs a supermajority of the chamber and then the consent of a supermajority of the member places.'));
        }

        return back()->with(
            'status',
            __('Amendment bill introduced for :key. It takes effect only when the chamber enacts it at a peg-quorum floor vote. Track it on the amendments ledger.', ['key' => $validated['setting_key']]),
        );
    }

    // -------------------------------------------------------------------------

    /**
     * One register row per key: resolved value + the chain row that
     * provided it (inherited_from when an ancestor's), hardened bounds,
     * and enacting-act provenance from setting_changes.
     *
     * @return list<array<string, mixed>>
     */
    public function register(string $jurisdictionId): array
    {
        // The jurisdiction chain, self-first, with each level's settings row.
        $chain = DB::select(
            'WITH RECURSIVE chain AS (
                SELECT j.id, j.name, j.parent_id, 0 AS depth
                FROM jurisdictions j
                WHERE j.id = ? AND j.deleted_at IS NULL

                UNION ALL

                SELECT p.id, p.name, p.parent_id, c.depth + 1
                FROM chain c
                JOIN jurisdictions p ON p.id = c.parent_id AND p.deleted_at IS NULL
                WHERE c.depth < 32
            )
            SELECT c.id, c.name, c.depth
            FROM chain c
            ORDER BY c.depth',
            [$jurisdictionId]
        );

        $rowsByJurisdiction = ConstitutionalSettings::query()
            ->whereIn('jurisdiction_id', array_column($chain, 'id'))
            ->get()
            ->keyBy('jurisdiction_id');

        // Latest enacting change per key, anywhere in the chain (nearest
        // level wins, same as resolution).
        $changes = SettingChange::query()
            ->whereIn('jurisdiction_id', array_column($chain, 'id'))
            ->with('law:id,act_number,enacting_bill_id,effective_at')
            ->orderByDesc('applied_at')
            ->get()
            ->groupBy(fn (SettingChange $change) => $change->jurisdiction_id . ':' . $change->setting_key);

        $bounds = ConstitutionalValidator::SETTING_BOUNDS;

        // Lane settings-reach (W-0709): when the own-settings table exists, each
        // amendable key resolves through SettingReach, so a child shows the value
        // of its nearest amending ancestor and names that ancestor.
        $levelsById = [];
        foreach ($chain as $level) {
            $levelsById[(string) $level->id] = $level;
        }
        $reachKeys = SettingReach::active()
            ? array_values(array_filter(self::REGISTER_KEYS, fn (string $k) => SettingReach::reaches($k)))
            : [];
        $reached = $reachKeys === [] ? [] : app(SettingReach::class)->sources($jurisdictionId, $reachKeys);

        $register = [];

        foreach (self::REGISTER_KEYS as $key) {
            $value     = null;
            $provider  = null;

            if (array_key_exists($key, $reached)) {
                $value    = $reached[$key]['value'];
                $source   = $reached[$key]['source'];
                $provider = $source !== null
                    ? ($levelsById[$source] ?? (object) ['id' => $source, 'name' => null, 'depth' => $reached[$key]['depth']])
                    : null;
            } else {
                foreach ($chain as $level) {
                    $row = $rowsByJurisdiction->get((string) $level->id);

                    if ($row !== null && $row->{$key} !== null) {
                        $value    = $row->{$key};
                        $provider = $level;
                        break;
                    }
                }
            }

            $change = $provider !== null
                ? $changes->get(((string) $provider->id) . ':' . $key)?->first()
                : null;

            $keyBounds = $bounds[$key] ?? null;

            // powers-age lane (W-0716): the age of majority carries its own bound, and with no
            // value anywhere in the chain it shows its default of 18.
            if ($key === \App\Services\Powers\AgeOfMajority::KEY) {
                // age-and-article lane (ruling 2026-12-14): no fixed bound, so the register shows no range.
                $keyBounds = ['citation' => \App\Services\Powers\AgeOfMajority::CITATION];
                $value ??= \App\Services\Powers\AgeOfMajority::DEFAULT;
            }

            $register[] = [
                'key'            => $key,
                'value'          => $value,
                'meta'           => $this->meta()[$key] ?? null,
                'bounds'         => $keyBounds !== null && array_intersect_key($keyBounds, array_flip(['min', 'max', 'allowed'])) !== []
                    ? array_intersect_key($keyBounds, array_flip(['min', 'max', 'allowed']))
                    : null,
                'basis'          => $keyBounds['citation'] ?? 'Art. VII',
                'enacted_by'     => $change !== null && $change->law !== null ? [
                    'act_number'   => $change->law->act_number,
                    'href'         => $change->law->enacting_bill_id !== null
                        ? "/bills/{$change->law->enacting_bill_id}"
                        : '/system/public-records',
                    'effective_at' => $change->applied_at?->toIso8601String(),
                ] : null,
                'inherited_from' => $provider !== null && (int) $provider->depth > 0
                    ? ['jurisdiction_name' => $provider->name]
                    : null,
                // Lane settings-reach: 'own' (this place), 'inherited' (from the named
                // ancestor) or 'default' (no place in the chain holds a value).
                'source'         => $provider === null
                    ? ['kind' => 'default', 'jurisdiction_name' => null]
                    : ((int) $provider->depth > 0
                        ? ['kind' => 'inherited', 'jurisdiction_name' => $provider->name]
                        : ['kind' => 'own', 'jurisdiction_name' => $provider->name]),
            ];
        }

        return $register;
    }

}
