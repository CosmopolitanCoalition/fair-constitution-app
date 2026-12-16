<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\ConstitutionalDefaults;
use App\Services\ConstitutionalValidator;
use App\Services\Settings\SettingReach;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Setup flow S8.2 (W-0788): the founding rules. Host step, deeper branch.
 *
 * The page shows the rules first. The hard rules of the constitution show locked: STV with the
 * Droop quota, districts of 5 to 9 seats, a 2/3 supermajority of all serving members, a quorum of
 * a majority of all serving members, 90 days at most between meetings and for emergency powers,
 * 5 judges at least per race, 10 years for an appointment. The amendable values come from the
 * settings row of the root place, the defaults stored at S4.1, or the code defaults.
 *
 * 'Keep the defaults' records the step. 'Change before launch' opens the editor on this page: the
 * amendable values become fields, and the save writes them to the settings row of the root place,
 * inside the bounds of ConstitutionalValidator::SETTING_BOUNDS. The old wizard editor
 * (/setup/step/1) is not used: a box on the personal first run is redirected away from it.
 * Both stay open until the community stamp is set; then the rules change only by an act of a
 * legislature, and the step reads done.
 */
class S8_2 extends BaseStepPage
{
    public const CHOICES = ['keep', 'change'];

    /** The hard rules: never amendable. Values for the text only. */
    public const HARD = [
        'voting' => 'STV',
        'district_seats' => '5-9',
        'supermajority' => '2/3',
        'quorum' => '1/2',
        'meeting_days' => 90,
        'emergency_days' => 90,
        'judges' => 5,
        'appointment_years' => 10,
    ];

    /** The amendable values the page shows, with their code defaults. */
    public const AMENDABLE = [
        'election_interval_months' => 60,
        'residency_confirmation_days' => 30,
        'initiative_petition_threshold_pct' => 5,
        'type_b_seats_per_child' => 5,
        'judiciary_is_elected' => false,
    ];

    public function component(): string
    {
        return S8_1::COMPONENT;
    }

    public function part(): string
    {
        return 'rules';
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        return $this->shape($this->stored(), ! $this->communityDone());
    }

    public function sample(array $ctx): array
    {
        return $this->shape(self::AMENDABLE, true);
    }

    public function rules(Request $request, array $ctx): array
    {
        $rules = [
            'choice' => ['required', 'string', Rule::in(self::CHOICES)],
            'values' => ['nullable', 'array', 'required_if:choice,change'],
        ];
        foreach (self::AMENDABLE as $key => $default) {
            if (is_bool($default)) {
                $rules['values.'.$key] = ['sometimes', 'boolean'];

                continue;
            }
            $bounds = ConstitutionalValidator::SETTING_BOUNDS[$key] ?? ['min' => 1];
            $rule = ['sometimes', is_int($default) ? 'integer' : 'numeric', 'min:'.$bounds['min']];
            if (isset($bounds['max'])) {
                $rule[] = 'max:'.$bounds['max'];
            }
            $rules['values.'.$key] = $rule;
        }

        return $rules;
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($data['choice'] === 'keep') {
            return ['next' => null, 'summary' => __('Defaults kept'), 'reload' => false];
        }
        if ($this->communityDone()) {
            throw ValidationException::withMessages(['choice' => __('The community is open. The rules now change only by an act of a legislature.')]);
        }
        $root = $this->rootId();
        if ($root === null) {
            throw ValidationException::withMessages(['values' => __('Load the community data first. The rules are stored on its top place.')]);
        }
        $before = $this->stored();
        $changes = [];
        foreach ((array) ($data['values'] ?? []) as $key => $value) {
            if (! array_key_exists($key, self::AMENDABLE) || ! Schema::hasColumn('constitutional_settings', $key)) {
                continue;
            }
            $value = is_bool(self::AMENDABLE[$key]) ? (bool) $value : $value + 0;
            if ($value != $before[$key]) {
                $changes[$key] = $value;
            }
        }
        if ($changes === []) {
            return ['next' => null, 'summary' => __('Defaults kept'), 'reload' => false];
        }
        $this->write($root, $changes);

        return [
            'next' => null,
            'summary' => trans_choice(':count rule changed before launch|:count rules changed before launch', count($changes), ['count' => count($changes)]),
            'reload' => false,
        ];
    }

    public function probe(?User $user): ?string
    {
        // After the community stamp the rules change only by an act: nothing is left here.
        return $this->communityDone() ? 'done' : null;
    }

    /** The amendable values of the root place, else the code defaults. */
    private function stored(): array
    {
        $out = self::AMENDABLE;
        $row = rescue(function () {
            if (! Schema::hasTable('constitutional_settings') || ! Schema::hasTable('jurisdictions')) {
                return null;
            }
            $columns = array_values(array_filter(array_keys(self::AMENDABLE), fn (string $c) => Schema::hasColumn('constitutional_settings', $c)));
            if ($columns === []) {
                return null;
            }

            return DB::table('constitutional_settings as cs')
                ->join('jurisdictions as j', 'j.id', '=', 'cs.jurisdiction_id')
                ->where('j.adm_level', 0)
                ->whereNull('j.deleted_at')
                ->orderBy('j.created_at')
                ->first(array_map(fn (string $c) => 'cs.'.$c, $columns));
        }, null, false);
        foreach ((array) $row as $key => $value) {
            if ($value !== null && array_key_exists($key, $out)) {
                $out[$key] = is_bool(self::AMENDABLE[$key]) ? (bool) $value : $value + 0;
            }
        }

        return $out;
    }

    /** The root place (level 0), or null before the community data is loaded. */
    private function rootId(): ?string
    {
        $id = rescue(function () {
            if (! Schema::hasTable('jurisdictions') || ! Schema::hasTable('constitutional_settings')) {
                return null;
            }

            return DB::table('jurisdictions')->where('adm_level', 0)->whereNull('deleted_at')->orderBy('created_at')->value('id');
        }, null, false);

        return $id === null ? null : (string) $id;
    }

    /** Writes the changed values to the settings row of the root place, as the founding editor does. */
    private function write(string $root, array $changes): void
    {
        $now = now();
        $existing = DB::table('constitutional_settings')->where('jurisdiction_id', $root)->value('id');
        if ($existing !== null) {
            DB::table('constitutional_settings')->where('id', $existing)->update($changes + ['updated_at' => $now]);
        } else {
            DB::table('constitutional_settings')->insert($changes + [
                'id' => (string) Str::uuid(), 'jurisdiction_id' => $root, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // Every inherited value below the root reads again.
        rescue(fn () => SettingReach::bump($root), null, false);
        rescue(fn () => ConstitutionalDefaults::flush(), null, false);
    }

    private function communityDone(): bool
    {
        return (bool) rescue(function () {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'community_setup_completed_at')) {
                return false;
            }

            return DB::table('instance_settings')->whereNotNull('community_setup_completed_at')->exists();
        }, false, false);
    }

    private function shape(array $values, bool $editable): array
    {
        $hard = [];
        foreach (self::HARD as $id => $value) {
            $hard[] = ['id' => $id, 'value' => $value, 'locked' => true];
        }
        $amendable = [];
        foreach ($values as $id => $value) {
            $amendable[] = ['id' => $id, 'value' => $value, 'locked' => false];
        }

        return [
            'part' => 'rules',
            'hard' => $hard,
            'amendable' => $amendable,
            'editable' => $editable,
        ];
    }
}
