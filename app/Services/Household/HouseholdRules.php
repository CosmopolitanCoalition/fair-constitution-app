<?php

namespace App\Services\Household;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * household-rules lane (W-0719): who decides each household setting.
 *
 * A household has no preset rule. For each setting it chooses one of two rules:
 *
 *   one   One adult acts alone.
 *   two   One adult asks. The act waits as a request until a second adult confirms it. The person
 *         who asked cannot confirm their own request. A child or a guest never counts as one of
 *         the two. A request ends after the number of days the household chose.
 *
 * Until the household chose a rule for a setting, an act on that setting asks it to choose first.
 * A household with one adult can only choose "one". Changing a setting from "two" to "one" itself
 * needs two people, unless only one adult is left in the household.
 *
 * Households made before this change keep the rule they had. The migration wrote it into the rows:
 * "head" (only a head acts), "all" (every adult agrees, the household proposals) and "member" (any
 * member but a guest). The row "rules" of such a household says who changes the rules. These kept
 * rules are not offered again. They go away when the household chooses one or two for the setting.
 *
 * decide() is the one answer to "may this person do this act now, must it wait for a second person,
 * or must the household choose first". HouseholdKit::gate() calls it for every household act, and the
 * pages that check a yes or no (credentials, the site, spending handles, joining) call mayActNow().
 */
class HouseholdRules
{
    public const SETTINGS = ['membership', 'shared_spaces', 'succession', 'joining', 'registration', 'credentials', 'site', 'spending', 'profile'];

    /** The rules a household chooses. */
    public const CHOICES = ['one', 'two'];

    /** Rules kept from before the per-setting choices. They are never offered as a new choice. */
    public const KEPT = ['head', 'all', 'member'];

    /** The row that says who changes the rules. Only households from before have it. */
    public const RULES_ROW = 'rules';

    /** The setting each household act belongs to. */
    public const ACT_SETTING = [
        'invite' => 'membership', 'link' => 'membership', 'cancel_link' => 'membership', 'remove_member' => 'membership', 'set_role' => 'membership',
        'rename' => 'profile', 'toolkit' => 'profile',
        'add_space' => 'shared_spaces',
        'set_successor' => 'succession', 'succession_name' => 'succession', 'succession_drop' => 'succession',
        'register' => 'registration', 'withdraw' => 'registration',
    ];

    /** Acts that change the rules themselves. */
    public const RULE_ACTS = ['set_rules', 'set_preset', 'request_days'];

    /**
     * Settings that other pages check with a yes or no. Under "two people" the adult asks on the
     * household page first. When a second adult confirms, the adult may act on that setting until
     * the request time runs out.
     */
    public const GO_AHEAD_SETTINGS = ['credentials', 'site', 'spending'];

    /** How many days a request for a second person stays open, unless the household chose another number. */
    public const REQUEST_DAYS = 7;

    public const MAX_REQUEST_DAYS = 30;

    public const ADULTS_ONLY = 'Only an adult of the household does this.';

    public const ONE_ADULT = 'This household has one adult. Two people need two adults, so the only choice is one person. Add a second adult first.';

    public const TWO_LEFT_ONE = 'This setting needs two people, and the household has one adult now. Change the setting to one person first.';

    public const SAVED = 'This needs two people. Your request is saved. A second adult confirms it on the household page.';

    private const HEAD_RULES = 'Only the head of the household changes how it decides.';

    /** The setting a household act asked the household to choose in this request, for the page. */
    private static ?array $asked = null;

    private ?bool $on = null;

    /** True when this node keeps per-setting rules. Without the table the household preset decides as before. */
    public function on(): bool
    {
        return $this->on ??= Schema::hasTable('household_setting_rules');
    }

    /**
     * The per-setting rows for a household that had a preset. The mapping keeps every behaviour:
     * the acts the preset covered follow it, and the acts that stayed with a head stay with a head.
     *
     * @return array<string, string>
     */
    public static function fromPreset(string $preset): array
    {
        $acts = match ($preset) {
            'any_adult' => 'one',
            'adults_together' => 'all',
            default => 'head',
        };

        return [
            'membership' => $acts, 'profile' => $acts, 'joining' => $acts,
            'shared_spaces' => 'member', 'succession' => 'head', 'registration' => 'head',
            'credentials' => 'head', 'site' => 'head', 'spending' => 'head',
            self::RULES_ROW => $preset === 'adults_together' ? 'all' : 'head',
        ];
    }

    /** @return array<string, string> the rule of each setting the household chose, by setting */
    public function rulesOf(string $householdId): array
    {
        if (! $this->on()) {
            return [];
        }

        return DB::table('household_setting_rules')->where('household_id', $householdId)->limit(40)->pluck('rule', 'setting')
            ->map(fn ($v) => (string) $v)->all();
    }

    public function ruleOf(string $householdId, string $setting): ?string
    {
        if (! $this->on()) {
            return null;
        }
        $rule = DB::table('household_setting_rules')->where('household_id', $householdId)->where('setting', $setting)->value('rule');

        return $rule !== null ? (string) $rule : null;
    }

    /**
     * The preset the organizations rail and older readers use, read from the membership rule. Null
     * when this node has no per-setting rules.
     */
    public function presetFor(string $householdId): ?string
    {
        if (! $this->on()) {
            return null;
        }

        return match ($this->ruleOf($householdId, 'membership')) {
            'head' => 'head_decides',
            'all' => 'adults_together',
            default => 'any_adult',
        };
    }

    /**
     * The one answer for a household act. Pure: no write.
     *
     * outcome is "now" (the act runs), "wait" (it waits for a second adult), "all" (it waits for
     * every adult, the rule kept from before), "choose" (the household has not chosen a rule for
     * the setting yet) or "no" (this person may not do it; message says why, or is empty when the
     * caller's own sentence applies).
     *
     * @return array{outcome: string, setting: string, rule: ?string, message: ?string}
     */
    public function decide(string $byId, string $householdId, string $act, array $payload = []): array
    {
        if (in_array($act, self::RULE_ACTS, true)) {
            $changes = $act === 'set_preset' && isset($payload['preset']) ? self::fromPreset((string) $payload['preset']) : (array) ($payload['rules'] ?? []);

            return $this->decideChange($byId, $householdId, $changes, $act === 'request_days');
        }
        $setting = self::ACT_SETTING[$act] ?? (in_array($act, self::SETTINGS, true) ? $act : 'membership');

        return $this->decideSetting($byId, $householdId, $setting, $this->ruleOf($householdId, $setting));
    }

    /**
     * A yes or no for the pages that do not wait: may this person act on this setting now? Under
     * "two people" the answer is yes while a second adult's confirmation lasts.
     */
    public function mayActNow(string $byId, string $householdId, string $setting): bool
    {
        return $this->decideSetting($byId, $householdId, $setting, $this->ruleOf($householdId, $setting))['outcome'] === 'now';
    }

    /**
     * For a page outside the household kit that checks a household act with a yes or no (the
     * invite links of the Invites page). Null, or why the act cannot be done there now: the
     * household has not chosen a rule for the setting, or the act needs a second adult.
     */
    public function directBlocker(string $byId, string $householdId, string $act): ?string
    {
        if (! $this->on()) {
            return null;
        }
        $d = $this->decide($byId, $householdId, $act);

        return match ($d['outcome']) {
            'choose' => (string) $d['message'],
            'wait' => __('This needs two people. Make it on the household page, where a second adult confirms it.'),
            default => null,
        };
    }

    /** True when the person is an adult who decides join requests for the household under its joining rule. */
    public function decidesJoins(string $byId, string $householdId): bool
    {
        $rule = $this->ruleOf($householdId, 'joining');
        $member = app(Households::class)->membership($byId, $householdId);
        if (! $member) {
            return false;
        }
        if ($rule === 'head') {
            return $member->role === 'head';
        }

        return in_array($byId, $this->kit()->adults($householdId), true);
    }

    /**
     * Null, or the sentence that stops a yes to a join request right now: the household has not
     * chosen who decides, or it needs two people and has one adult.
     */
    public function joinBlocker(string $householdId): ?string
    {
        $rule = $this->ruleOf($householdId, 'joining');
        // household-of-one lane (W-0491): the one adult of a household decides a join request with no rule chosen.
        if (($rule === null || $rule === 'two') && app(HomeHousehold::class)->oneAdult($householdId)) {
            return null;
        }
        if ($rule === null) {
            return $this->chooseSentence('joining');
        }
        if ($rule === 'two' && count($this->kit()->adults($householdId)) < 2) {
            return __(self::TWO_LEFT_ONE);
        }

        return null;
    }

    /** How many different adults must say yes to a join request under the joining rule. Zero means every adult. */
    public function joinYesNeeded(string $householdId): int
    {
        // household-of-one lane (W-0491): with one adult one yes is enough.
        if (app(HomeHousehold::class)->oneAdult($householdId)) {
            return 1;
        }

        return match ($this->ruleOf($householdId, 'joining')) {
            'two' => 2,
            'all' => 0,
            default => 1,
        };
    }

    /**
     * The part of HouseholdKit::gate for per-setting rules. Returns null when the act runs now, the
     * sentence when it waits or is refused. $all is set to true when the act waits for every adult,
     * so the kit saves it as a proposal the way it did before.
     */
    public function gate(string $byId, string $householdId, string $act, array $payload, string $refusal, bool &$all): ?string
    {
        self::$asked = null;
        // household-of-one lane (W-0491): a household with one adult cannot choose two people, even for an act that asks nothing.
        if ($this->choiceFromRequest() === 'two' && ! in_array($act, self::RULE_ACTS, true) && count($this->kit()->adults($householdId)) < 2) {
            return __(self::ONE_ADULT);
        }
        $d = $this->decide($byId, $householdId, $act, $payload);
        // The person may answer the question as part of the act: the page sends the choice with the act again.
        if ($d['outcome'] === 'choose' && ($choice = $this->choiceFromRequest()) !== null) {
            if ($choice === 'two' && count($this->kit()->adults($householdId)) < 2) {
                return __(self::ONE_ADULT);
            }
            $this->write($householdId, [$d['setting'] => $choice], $byId);
            $d = $this->decide($byId, $householdId, $act, $payload);
        }

        if ($d['outcome'] === 'all') {
            $all = true;

            return null;
        }

        return match ($d['outcome']) {
            'now' => null,
            'wait' => $this->openRequest($byId, $householdId, $act, $payload, $d['setting']),
            'choose' => $this->askToChoose($householdId, $d['setting']),
            default => $d['message'] ?? $refusal,
        };
    }

    /**
     * Sets the rule of one or more settings. The simple path sends every setting with the same
     * rule. The detailed path sends one setting. Returns a sentence when it cannot be done or waits.
     *
     * @param  array<string, string>  $changes  setting => one | two
     */
    public function setRules(string $byId, string $householdId, array $changes): ?string
    {
        if (! $this->on()) {
            return __('This box is not set up for household rules yet.');
        }
        $clean = [];
        foreach ($changes as $setting => $rule) {
            if (! in_array($setting, self::SETTINGS, true) || ! in_array($rule, self::CHOICES, true)) {
                return __('Choose one person or two people for each listed setting.');
            }
            $clean[$setting] = $rule;
        }
        if ($clean === []) {
            return __('Choose one person or two people for each listed setting.');
        }
        if ($problem = $this->kit()->gate($byId, $householdId, 'set_rules', ['rules' => $clean], __(self::HEAD_RULES))) {
            return $problem;
        }
        $this->write($householdId, $clean, $byId);

        return null;
    }

    /** Writes the rules of a household preset. Used by the old preset control, under the kit gate it already passed. */
    public function writePreset(string $byId, string $householdId, string $preset): void
    {
        $this->write($householdId, self::fromPreset($preset), $byId, true);
    }

    /** Sets how many days a request for a second person stays open. */
    public function setRequestDays(string $byId, string $householdId, int $days): ?string
    {
        if (! $this->on() || ! Schema::hasColumn('households', 'request_days')) {
            return __('This box is not set up for household rules yet.');
        }
        if ($days < 1 || $days > self::MAX_REQUEST_DAYS) {
            return __('Choose a number of days from 1 to :max_request_days.', ['max_request_days' => self::MAX_REQUEST_DAYS]);
        }
        if ($problem = $this->kit()->gate($byId, $householdId, 'request_days', ['days' => $days], __(self::HEAD_RULES))) {
            return $problem;
        }
        DB::table('households')->where('id', $householdId)->update(['request_days' => $days, 'updated_at' => now()]);

        return null;
    }

    /**
     * An adult asks a second adult to let them act on a setting that other pages check with a yes or
     * no (credentials, the site, spending handles). The request waits for a second adult.
     */
    public function askGoAhead(string $byId, string $householdId, string $setting): ?string
    {
        if (! in_array($setting, self::GO_AHEAD_SETTINGS, true)) {
            return __('Choose one of the listed settings.');
        }
        $d = $this->decideSetting($byId, $householdId, $setting, $this->ruleOf($householdId, $setting));
        if ($d['outcome'] === 'now') {
            return __('You may already do this. No second person is needed.');
        }
        if ($d['outcome'] === 'choose') {
            return $this->askToChoose($householdId, $setting);
        }
        if ($d['outcome'] !== 'wait') {
            return $d['message'] ?? __(self::ADULTS_ONLY);
        }

        return $this->openRequest($byId, $householdId, 'go_ahead', ['setting' => $setting], $setting);
    }

    /**
     * Runs an act after the second adult confirmed it, or after every adult agreed to it. Called by
     * HouseholdKit for the acts it does not run itself. The kit marks the act as agreed first.
     */
    public function run(string $act, string $by, string $householdId, array $d, string $proposalId): ?string
    {
        $households = app(Households::class);

        return match ($act) {
            'set_rules' => $this->setRules($by, $householdId, (array) ($d['rules'] ?? [])),
            'request_days' => $this->setRequestDays($by, $householdId, (int) ($d['days'] ?? self::REQUEST_DAYS)),
            'add_space' => $households->addSpace($by, $householdId, (string) ($d['kind'] ?? 'calendar'), (string) ($d['name'] ?? '')),
            'set_successor' => $households->setSuccessor($by, $householdId, isset($d['user_id']) ? (string) $d['user_id'] : null),
            'succession_name' => app(HouseholdSuccession::class)->name($by, $householdId, (string) ($d['event'] ?? ''), (string) ($d['user_id'] ?? '')),
            'succession_drop' => app(HouseholdSuccession::class)->drop($by, $householdId, (string) ($d['trigger_id'] ?? '')),
            'register' => $households->register($by, $householdId, (string) ($d['jurisdiction_id'] ?? '')),
            'withdraw' => $households->withdraw($by, $householdId),
            'go_ahead' => $this->startGoAhead($householdId, $proposalId),
            default => __('This act is not known.'),
        };
    }

    /** The setting the last household act asked the household to choose, when it was this household. Read once. */
    public static function takeAsked(string $householdId): ?array
    {
        $asked = self::$asked;
        self::$asked = null;

        return $asked !== null && $asked['household_id'] === $householdId ? $asked : null;
    }

    /** What the household page shows of the rules, for one household and one person. */
    public function view(string $householdId, string $userId): array
    {
        if (! $this->on()) {
            return ['on' => false];
        }
        $rules = $this->rulesOf($householdId);
        $adults = $this->kit()->adults($householdId);
        $settings = [];
        foreach (self::SETTINGS as $setting) {
            $rule = $rules[$setting] ?? null;
            $settings[] = ['key' => $setting, 'rule' => $rule, 'kept' => in_array($rule, self::KEPT, true)];
        }
        $out = [
            'on' => true,
            'settings' => $settings,
            'keeper' => $rules[self::RULES_ROW] ?? null,
            'unset' => array_values(array_map(fn ($s) => $s['key'], array_filter($settings, fn ($s) => $s['rule'] === null))),
            'adults' => count($adults),
            'i_am_adult' => in_array($userId, $adults, true),
            'request_days' => $this->requestDays($householdId),
            'requests' => [],
            'go_aheads' => [],
        ];
        if (! $this->hasRequestColumns()) {
            return $out;
        }
        // A request whose time ran out is closed, so it no longer shows as open.
        DB::table('household_proposals')->where('household_id', $householdId)->where('status', 'open')
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
        $rows = DB::table('household_proposals')->where('household_id', $householdId)->where('status', 'open')
            ->where(fn ($q) => $q->where('needs', 'two')->orWhereNotIn('act', HouseholdKit::ACTS))
            ->orderBy('created_at')->limit(50)->get();
        $ids = $rows->pluck('proposed_by')->all();
        foreach ($rows as $row) {
            $ids = array_merge($ids, (array) json_decode((string) $row->agreed, true));
        }
        $names = $this->names(array_merge($ids, $adults));
        foreach ($rows as $row) {
            $agreed = array_map('strval', (array) json_decode((string) $row->agreed, true));
            $two = (string) ($row->needs ?? '') === 'two';
            $mine = (string) $row->proposed_by === $userId;
            $out['requests'][] = [
                'id' => (string) $row->id, 'act' => (string) $row->act, 'setting' => (string) ($row->setting ?? (self::ACT_SETTING[(string) $row->act] ?? 'rules')),
                'needs' => $two ? 'two' : 'all', 'details' => $this->details((array) json_decode((string) $row->payload, true)),
                'by' => $names[(string) $row->proposed_by] ?? '', 'by_me' => $mine,
                'agreed' => array_values(array_map(fn ($id) => $names[$id] ?? '', array_intersect($agreed, $adults))),
                'expires_at' => $row->expires_at !== null ? \Illuminate\Support\Carbon::parse($row->expires_at)->toIso8601String() : null,
                'i_agreed' => in_array($userId, $agreed, true),
                'may_confirm' => in_array($userId, $adults, true) && ! in_array($userId, $agreed, true) && ! ($two && $mine),
                'may_refuse' => in_array($userId, $adults, true) || $mine,
            ];
        }
        $out['go_aheads'] = DB::table('household_proposals')->where('household_id', $householdId)->where('act', 'go_ahead')->where('status', 'done')
            ->where('proposed_by', $userId)->where('expires_at', '>', now())->orderBy('expires_at')->limit(10)->get(['setting', 'decided_by', 'expires_at'])
            ->map(fn ($r) => ['setting' => (string) $r->setting, 'by' => $this->names([(string) $r->decided_by])[(string) $r->decided_by] ?? '',
                'until' => \Illuminate\Support\Carbon::parse($r->expires_at)->toIso8601String()])->values()->all();

        return $out;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** @return array{outcome: string, setting: string, rule: ?string, message: ?string} */
    private function decideSetting(string $byId, string $householdId, string $setting, ?string $rule): array
    {
        $answer = fn (string $outcome, ?string $message = null) => ['outcome' => $outcome, 'setting' => $setting, 'rule' => $rule, 'message' => $message];
        $member = app(Households::class)->membership($byId, $householdId);
        if (! $member) {
            return $answer('no');
        }
        if ($rule === 'head') {
            return $member->role === 'head' ? $answer('now') : $answer('no');
        }
        if ($rule === 'member') {
            return $member->role !== 'guest' ? $answer('now') : $answer('no');
        }
        $adults = $this->kit()->adults($householdId);
        if (! in_array($byId, $adults, true)) {
            return $answer('no', __(self::ADULTS_ONLY));
        }
        // household-of-one lane (W-0491): with one adult the household acts as one adult. No rule is asked and nobody confirms.
        if (($rule === null || $rule === 'two') && app(HomeHousehold::class)->alone($adults, $householdId)) {
            return $answer('now');
        }

        return match ($rule) {
            'one' => $answer('now'),
            'all' => $answer('all'),
            'two' => count($adults) < 2 ? $answer('no', __(self::TWO_LEFT_ONE))
                : (in_array($setting, self::GO_AHEAD_SETTINGS, true) && $this->goAhead($byId, $householdId, $setting) ? $answer('now') : $answer('wait')),
            default => $answer('choose', $this->chooseSentence($setting)),
        };
    }

    /**
     * Who must agree to change rules. A change away from "two people" needs two people. A change of a
     * rule kept from before follows that rule. The row "rules" of a household from before adds its own rule.
     *
     * @param  array<string, string>  $changes
     * @return array{outcome: string, setting: string, rule: ?string, message: ?string}
     */
    private function decideChange(string $byId, string $householdId, array $changes, bool $other): array
    {
        $answer = fn (string $outcome, ?string $message = null) => ['outcome' => $outcome, 'setting' => self::RULES_ROW, 'rule' => null, 'message' => $message];
        $member = app(Households::class)->membership($byId, $householdId);
        if (! $member) {
            return $answer('no');
        }
        $adults = $this->kit()->adults($householdId);
        if (! in_array($byId, $adults, true)) {
            return $answer('no', __(self::ADULTS_ONLY));
        }
        $current = $this->rulesOf($householdId);
        $changed = $other;
        $needHead = false;
        $needAll = false;
        $needTwo = false;
        foreach ($changes as $setting => $rule) {
            $was = $current[$setting] ?? null;
            if ($was === $rule) {
                continue;
            }
            if ($rule === 'two' && count($adults) < 2) {
                return $answer('no', __(self::ONE_ADULT));
            }
            $changed = true;
            if ($was === 'head') {
                $needHead = true;
            } elseif ($was === 'all') {
                $needAll = true;
            } elseif ($was === 'two' && count($adults) >= 2) {
                // Only one adult left: the one person may step the setting down, because two people can no longer act.
                $needTwo = true;
            }
        }
        if (! $changed) {
            return $answer('now');
        }
        $keeper = $current[self::RULES_ROW] ?? null;
        if ($keeper === 'head') {
            $needHead = true;
        } elseif ($keeper === 'all') {
            $needAll = true;
        }
        if ($needHead && $member->role !== 'head') {
            return $answer('no', __(self::HEAD_RULES));
        }

        return $answer($needAll ? 'all' : ($needTwo ? 'wait' : 'now'));
    }

    /**
     * Writes rules. A kept rule is written only from a preset. When no kept rule is left on the
     * settings, the row "rules" goes too: the household then follows its own per-setting choices.
     *
     * @param  array<string, string>  $changes
     */
    private function write(string $householdId, array $changes, string $byId, bool $preset = false): void
    {
        DB::transaction(function () use ($householdId, $changes, $byId, $preset) {
            foreach ($changes as $setting => $rule) {
                if (! $preset && (! in_array($setting, self::SETTINGS, true) || ! in_array($rule, self::CHOICES, true))) {
                    continue;
                }
                $set = ['rule' => $rule, 'chosen_by' => $byId, 'updated_at' => now()];
                $done = DB::table('household_setting_rules')->where('household_id', $householdId)->where('setting', $setting)->update($set);
                if ($done === 0) {
                    DB::table('household_setting_rules')->insert($set + ['id' => (string) Str::uuid(), 'household_id' => $householdId, 'setting' => $setting, 'created_at' => now()]);
                }
            }
            if (! $preset) {
                $kept = DB::table('household_setting_rules')->where('household_id', $householdId)->whereIn('setting', self::SETTINGS)->whereIn('rule', self::KEPT)->exists();
                if (! $kept) {
                    DB::table('household_setting_rules')->where('household_id', $householdId)->where('setting', self::RULES_ROW)->delete();
                }
            }
        });
    }

    /** Saves the act as a request that a second adult confirms. Returns the sentence the person reads. */
    private function openRequest(string $byId, string $householdId, string $act, array $payload, string $setting): string
    {
        if (! $this->hasRequestColumns()) {
            return __('This needs two people, and this box cannot save requests yet.');
        }
        // The same adult asking for the same act again keeps the one open request. It is not saved twice.
        $same = DB::table('household_proposals')->where('household_id', $householdId)->where('proposed_by', $byId)->where('status', 'open')
            ->where('needs', 'two')->where('act', mb_substr($act, 0, 24))->where('payload', json_encode($payload))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
        if ($same) {
            return __(self::SAVED);
        }
        DB::table('household_proposals')->insert([
            'id' => (string) Str::uuid(), 'household_id' => $householdId, 'act' => mb_substr($act, 0, 24), 'payload' => json_encode($payload),
            'proposed_by' => $byId, 'agreed' => json_encode([$byId]), 'status' => 'open', 'needs' => 'two', 'setting' => $setting,
            'expires_at' => now()->addDays($this->requestDays($householdId)), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return __(self::SAVED);
    }

    /** A confirmed go-ahead lasts as long as a request would, counted from the confirmation. */
    private function startGoAhead(string $householdId, string $proposalId): ?string
    {
        DB::table('household_proposals')->where('id', $proposalId)->update(['expires_at' => now()->addDays($this->requestDays($householdId)), 'updated_at' => now()]);

        return null;
    }

    /** True while a second adult's confirmation lets this person act on the setting. */
    private function goAhead(string $byId, string $householdId, string $setting): bool
    {
        return $this->hasRequestColumns() && DB::table('household_proposals')->where('household_id', $householdId)->where('act', 'go_ahead')
            ->where('status', 'done')->where('proposed_by', $byId)->where('setting', $setting)->where('expires_at', '>', now())->exists();
    }

    private function askToChoose(string $householdId, string $setting): string
    {
        self::$asked = ['household_id' => $householdId, 'setting' => $setting];

        return $this->chooseSentence($setting);
    }

    private function chooseSentence(string $setting): string
    {
        $what = \App\Support\Words::of([
            'membership' => 'who joins and leaves the household', 'shared_spaces' => 'shared calendars and task lists',
            'succession' => 'who takes over as head', 'joining' => 'requests to join the household',
            'registration' => 'registration with a community', 'credentials' => 'the household\'s domains and keys',
            'site' => 'the household site', 'spending' => 'the household\'s payment handles', 'profile' => 'the household name and tools',
        ])[$setting] ?? __('this');

        return __('Your household has not chosen who decides about :what yet. Choose one person or two people first. Then the act goes ahead.', ['what' => $what]);
    }

    /** The rule a person sent with the act, when the act asked the household to choose. */
    private function choiceFromRequest(): ?string
    {
        $choice = app()->bound('request') ? request()->input('hrl_choice') : null;

        return is_string($choice) && in_array($choice, self::CHOICES, true) ? $choice : null;
    }

    private function requestDays(string $householdId): int
    {
        $days = Schema::hasColumn('households', 'request_days') ? DB::table('households')->where('id', $householdId)->value('request_days') : null;

        return max(1, min(self::MAX_REQUEST_DAYS, (int) ($days ?: self::REQUEST_DAYS)));
    }

    private function hasRequestColumns(): bool
    {
        return Schema::hasTable('household_proposals') && Schema::hasColumn('household_proposals', 'needs') && Schema::hasColumn('household_proposals', 'expires_at');
    }

    /** The words a request shows. Only plain fields are shown, as text. */
    private function details(array $d): array
    {
        $out = [];
        foreach (['name', 'email', 'role', 'kind', 'setting', 'event', 'days'] as $field) {
            if (isset($d[$field]) && is_scalar($d[$field])) {
                $out[$field] = mb_substr((string) $d[$field], 0, 120);
            }
        }
        if (isset($d['rules']) && is_array($d['rules'])) {
            $out['rules'] = array_filter($d['rules'], fn ($v, $k) => in_array($k, self::SETTINGS, true) && in_array($v, self::CHOICES, true), ARRAY_FILTER_USE_BOTH);
        }
        if (isset($d['user_id']) && is_string($d['user_id'])) {
            $out['person'] = $this->names([$d['user_id']])[$d['user_id']] ?? '';
        }

        return $out;
    }

    /** @return array<string, string> display names by user id, for a short list of ids */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', array_slice($ids, 0, 200))->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: $u->name)])->all();
    }

    private function kit(): HouseholdKit
    {
        return app(HouseholdKit::class);
    }
}
