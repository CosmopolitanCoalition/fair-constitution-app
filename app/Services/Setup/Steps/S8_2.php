<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Setup flow S8.2 (W-0788): the founding rules. Host step, deeper branch.
 *
 * The page shows the rules first. The hard rules of the constitution show locked: STV with the
 * Droop quota, districts of 5 to 9 seats, a 2/3 supermajority of all serving members, a quorum of
 * a majority of all serving members, 90 days at most between meetings and for emergency powers,
 * 5 judges at least per race, 10 years for an appointment. The amendable values come from the
 * settings row of the root place, the defaults stored at S4.1, or the code defaults.
 *
 * 'Keep the defaults' records the step. 'Change before launch' opens the editor of the stored
 * values (/setup/step/1). Both stay open until the community stamp is set; then the rules change
 * only by an act of a legislature, and the step reads done.
 */
class S8_2 extends BaseStepPage
{
    public const CHOICES = ['keep', 'change'];

    public const EDITOR_URL = '/setup/step/1';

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
        return ['choice' => ['required', 'string', Rule::in(self::CHOICES)]];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $change = $data['choice'] === 'change' && ! $this->communityDone();

        return [
            'next' => $change ? self::EDITOR_URL : null,
            'summary' => $change ? __('Rules changed before launch') : __('Defaults kept'),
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
            'editor_url' => self::EDITOR_URL,
        ];
    }
}
