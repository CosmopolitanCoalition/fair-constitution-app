<?php

namespace App\Services\Household;

use App\Domain\Engine\ConstitutionalViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Succession triggers of a household (W-0493). A head names who takes over as head, and on which
 * event. Nothing moves on a guess. Three steps, each an act by a person:
 *
 *   1. A head names the trigger: the event and the adult who takes over.
 *   2. A person records that the event happened. "The head steps down" is recorded by a head.
 *      "The head cannot act" and "The head is away for a long time" are recorded by any adult.
 *      The head can cancel the record while nobody has taken over.
 *   3. The hand-over. The named person takes over, or every other adult confirms it. When the named
 *      person recorded the event themselves, the other adults confirm it. The named person cannot
 *      both record the event and take over alone while other adults are in the household.
 *
 * Leaving the household and closing an account keep their own rule in Households: the "next head"
 * named there takes over. This class does not change that rule.
 */
class HouseholdSuccession
{
    public const EVENTS = ['steps_down', 'cannot_act', 'away'];

    /** A head names who takes over on this event. A newer trigger for the same event replaces the older one. */
    public function name(string $byId, string $householdId, string $event, string $successorId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not set up for succession triggers yet.');
        }
        // household-rules lane (W-0719): with per-setting rules the succession rule decides, after the choice is checked.
        $rules = app(HouseholdRules::class);
        if (! $rules->on() && app(Households::class)->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household names who takes over.');
        }
        if (! in_array($event, self::EVENTS, true)) {
            return __('Choose one of the listed events.');
        }
        if ($successorId === $byId || ! $this->isAdultMember($successorId, $householdId)) {
            return __('Choose an adult who has joined the household.');
        }
        if ($rules->on() && ($problem = app(HouseholdKit::class)->gate($byId, $householdId, 'succession_name', ['event' => $event, 'user_id' => $successorId], __('Only the head of the household names who takes over.')))) {
            return $problem;
        }
        DB::transaction(function () use ($byId, $householdId, $event, $successorId) {
            DB::table('household_succession_triggers')->where('household_id', $householdId)->where('event', $event)->whereIn('status', ['armed', 'recorded'])
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('household_succession_triggers')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'event' => $event,
                'successor_user_id' => $successorId, 'status' => 'armed', 'named_by' => $byId, 'created_at' => now(), 'updated_at' => now()]);
        });

        return null;
    }

    /** A head removes a trigger that has not been used. */
    public function drop(string $byId, string $householdId, string $triggerId): ?string
    {
        // household-rules lane (W-0719): with per-setting rules the succession rule decides, after the trigger is checked.
        $rules = app(HouseholdRules::class);
        if (! $rules->on() && app(Households::class)->membership($byId, $householdId)?->role !== 'head') {
            return __('Only the head of the household removes a trigger.');
        }
        $row = $this->trigger($householdId, $triggerId, ['armed', 'recorded']);
        if (! $row) {
            return __('That trigger is not open.');
        }
        if ($rules->on() && ($problem = app(HouseholdKit::class)->gate($byId, $householdId, 'succession_drop', ['trigger_id' => $triggerId], __('Only the head of the household removes a trigger.')))) {
            return $problem;
        }
        DB::table('household_succession_triggers')->where('id', $row->id)->update(['status' => 'cancelled', 'updated_at' => now()]);

        return null;
    }

    /** A person records that the event happened. Nothing changes hands yet. */
    public function record(string $byId, string $householdId, string $triggerId, ?string $note): ?string
    {
        $row = $this->trigger($householdId, $triggerId, ['armed']);
        if (! $row) {
            return __('That trigger is not open.');
        }
        $member = app(Households::class)->membership($byId, $householdId);
        if ($row->event === 'steps_down') {
            if ($member?->role !== 'head') {
                return __('Only the head records that they step down.');
            }
        } elseif (! in_array($byId, app(HouseholdKit::class)->adults($householdId), true)) {
            return __('Only an adult of the household records this.');
        }
        $from = $this->headNow($householdId, (string) $row->named_by, $row->event === 'steps_down' ? $byId : null);
        DB::table('household_succession_triggers')->where('id', $row->id)->update(['status' => 'recorded', 'from_user_id' => $from, 'recorded_by' => $byId,
            'recorded_at' => now(), 'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 200) : null, 'confirmed_by' => json_encode([]), 'updated_at' => now()]);

        return null;
    }

    /** The head, or the person who recorded it, says the event did not happen. The trigger is armed again. */
    public function cancel(string $byId, string $householdId, string $triggerId): ?string
    {
        $row = $this->trigger($householdId, $triggerId, ['recorded']);
        if (! $row) {
            return __('Nothing is recorded for that trigger.');
        }
        $isHead = app(Households::class)->membership($byId, $householdId)?->role === 'head';
        if (! $isHead && $byId !== (string) $row->recorded_by) {
            return __('Only a head or the person who recorded it cancels the record.');
        }
        DB::table('household_succession_triggers')->where('id', $row->id)->update(['status' => 'armed', 'from_user_id' => null, 'recorded_by' => null,
            'recorded_at' => null, 'note' => null, 'confirmed_by' => null, 'updated_at' => now()]);

        return null;
    }

    /**
     * The hand-over. The named person takes over, or an adult who is neither the head nor the named
     * person confirms it. When every one of those adults has confirmed, the named person becomes head.
     */
    public function handOver(string $byId, string $householdId, string $triggerId): ?string
    {
        $row = $this->trigger($householdId, $triggerId, ['recorded']);
        if (! $row) {
            return __('The event has not been recorded. Record it first.');
        }
        $successor = (string) $row->successor_user_id;
        if (! $this->isAdultMember($successor, $householdId)) {
            return __('The named person is no longer an adult member. A head names someone else.');
        }
        $others = $this->others($householdId, $row);
        if ($byId === $successor) {
            if ((string) $row->recorded_by === $successor && $others !== []) {
                return __('You recorded this event yourself. The other adults confirm the hand-over.');
            }

            return $this->execute($row, $byId);
        }
        if (! in_array($byId, $others, true)) {
            return __('Only the named person or the other adults of the household hand over the head role.');
        }
        $confirmed = array_values(array_unique(array_merge((array) json_decode((string) ($row->confirmed_by ?? '[]'), true), [$byId])));
        DB::table('household_succession_triggers')->where('id', $row->id)->update(['confirmed_by' => json_encode($confirmed), 'updated_at' => now()]);
        if (array_diff($others, $confirmed) !== []) {
            return null;
        }

        return $this->execute($row, $byId);
    }

    /** What the page shows: the open triggers and the last hand-overs. */
    public function view(string $householdId, string $userId): array
    {
        if (! $this->ready()) {
            return ['events' => self::EVENTS, 'triggers' => [], 'history' => []];
        }
        $rows = DB::table('household_succession_triggers')->where('household_id', $householdId)->whereIn('status', ['armed', 'recorded'])->orderBy('created_at')->get();
        $done = DB::table('household_succession_triggers')->where('household_id', $householdId)->where('status', 'done')->orderByDesc('handed_at')->limit(5)->get();
        $ids = [];
        foreach ($rows->concat($done) as $r) {
            $ids = array_merge($ids, [$r->successor_user_id, $r->recorded_by, $r->from_user_id, $r->handed_by], (array) json_decode((string) ($r->confirmed_by ?? '[]'), true));
        }
        $names = $this->names($ids);
        $isHead = app(Households::class)->membership($userId, $householdId)?->role === 'head';
        $adults = app(HouseholdKit::class)->adults($householdId);
        $name = fn ($id) => $id !== null ? ($names[(string) $id] ?? '') : null;
        $triggers = [];
        foreach ($rows as $r) {
            $confirmed = (array) json_decode((string) ($r->confirmed_by ?? '[]'), true);
            $others = $r->status === 'recorded' ? $this->others($householdId, $r) : [];
            $isSuccessor = (string) $r->successor_user_id === $userId;
            $triggers[] = ['id' => (string) $r->id, 'event' => (string) $r->event, 'status' => (string) $r->status, 'successor' => $name($r->successor_user_id),
                'from' => $name($r->from_user_id), 'recorded_by' => $name($r->recorded_by), 'recorded_at' => $r->recorded_at, 'note' => $r->note,
                'confirmed' => array_values(array_map($name, $confirmed)),
                'may_record' => $r->status === 'armed' && ($r->event === 'steps_down' ? $isHead : in_array($userId, $adults, true)),
                'may_cancel' => $r->status === 'recorded' && ($isHead || (string) $r->recorded_by === $userId),
                'may_take_over' => $r->status === 'recorded' && $isSuccessor && ! ((string) $r->recorded_by === $userId && $others !== []),
                'may_confirm' => $r->status === 'recorded' && in_array($userId, $others, true) && ! in_array($userId, $confirmed, true),
                'may_drop' => $isHead];
        }
        $history = $done->map(fn ($r) => ['event' => (string) $r->event, 'successor' => $name($r->successor_user_id), 'from' => $name($r->from_user_id),
            'handed_by' => $name($r->handed_by), 'handed_at' => $r->handed_at, 'problem' => $r->problem])->values()->all();

        return ['events' => self::EVENTS, 'triggers' => $triggers, 'history' => $history];
    }

    /** Makes the named person head. The head who hands over stays as an adult. */
    private function execute(object $row, string $byId): ?string
    {
        $householdId = (string) $row->household_id;
        $successor = (string) $row->successor_user_id;
        $from = $row->from_user_id !== null ? (string) $row->from_user_id : null;
        DB::transaction(function () use ($row, $householdId, $successor, $from, $byId) {
            DB::table('household_members')->where('household_id', $householdId)->where('user_id', $successor)->where('status', 'active')
                ->update(['role' => 'head', 'updated_at' => now()]);
            if ($from !== null && $from !== $successor) {
                DB::table('household_members')->where('household_id', $householdId)->where('user_id', $from)->where('status', 'active')->where('role', 'head')
                    ->update(['role' => 'adult', 'updated_at' => now()]);
            }
            DB::table('household_succession_triggers')->where('id', $row->id)->update(['status' => 'done', 'handed_by' => $byId, 'handed_at' => now(), 'updated_at' => now()]);
            // The new head names new triggers. The old ones were made for the old head.
            DB::table('household_succession_triggers')->where('household_id', $householdId)->where('id', '!=', $row->id)->whereIn('status', ['armed', 'recorded'])
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            if (Schema::hasColumn('households', 'successor_user_id')) {
                DB::table('households')->where('id', $householdId)->whereIn('successor_user_id', array_values(array_filter([$successor, $from])))
                    ->update(['successor_user_id' => null, 'updated_at' => now()]);
            }
        });
        // A registered household names its head as the agent of its organization. The record says why it changed.
        $org = app(HouseholdKit::class)->organization($householdId);
        if ($org !== null && $from !== null && (string) $org->agent_user_id === $from) {
            try {
                app(HouseholdRegistrar::class)->handOverBySystem($successor, (string) $org->id, __('The household recorded a succession event. The named person took over as head.'));
            } catch (ConstitutionalViolation $e) {
                DB::table('household_succession_triggers')->where('id', $row->id)->update(['problem' => mb_substr($e->getMessage(), 0, 255), 'updated_at' => now()]);
            }
        }
        app(HouseholdKit::class)->syncGrants($householdId, true);

        return null;
    }

    /** The head who hands over: the person who stepped down, else the head who named the trigger, else the first head. */
    private function headNow(string $householdId, string $namedBy, ?string $steppingDown): ?string
    {
        if ($steppingDown !== null) {
            return $steppingDown;
        }
        $households = app(Households::class);
        if ($households->membership($namedBy, $householdId)?->role === 'head') {
            return $namedBy;
        }
        $id = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->where('role', 'head')->orderBy('joined_at')->value('user_id');

        return $id !== null ? (string) $id : null;
    }

    /** @return list<string> the adults who are neither the head handing over nor the named person */
    private function others(string $householdId, object $row): array
    {
        return array_values(array_diff(app(HouseholdKit::class)->adults($householdId), array_filter([(string) $row->successor_user_id, $row->from_user_id !== null ? (string) $row->from_user_id : null])));
    }

    private function isAdultMember(string $userId, string $householdId): bool
    {
        return app(Households::class)->membership($userId, $householdId)?->role === 'adult' && in_array($userId, app(HouseholdKit::class)->adults($householdId), true);
    }

    private function trigger(string $householdId, string $triggerId, array $statuses): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('household_succession_triggers')->where('id', $triggerId)->where('household_id', $householdId)->whereIn('status', $statuses)->first();
    }

    private function ready(): bool
    {
        return Schema::hasTable('household_succession_triggers');
    }

    /** @return array<string, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => $v === null ? '' : (string) $v, $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) ($u->display_name ?: $u->name)])->all();
    }
}
