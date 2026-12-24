<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Household\Households;
use App\Services\Setup\Steps\Concerns\LinksABox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S2.6 (W-0780): 'Make a shared calendar for the household?' Yes or Skip.
 *
 * Yes adds one calendar shared with the household (Households::addSpace). The step is done when
 * a household of the person has a shared calendar. Asked of the head of a household.
 */
class S2_6 extends BaseStepPage
{
    use LinksABox;

    public function part(): string
    {
        return 'calendar';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();

        return ['part' => $this->part(), 'households' => $user === null ? [] : $this->households((string) $user->id)];
    }

    public function sample(array $ctx): array
    {
        return ['part' => $this->part(), 'households' => [['id' => '00000000-0000-4000-8000-000000000021', 'name' => __('Rivera home'), 'has_calendar' => false]]];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'household' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $me = (string) $request->user()->id;
        $household = (string) $data['household'];
        $mine = array_column($this->households($me), null, 'id');
        if (! isset($mine[$household])) {
            $this->refuse(__('Only the head of the household makes the shared calendar here.'));
        }
        if ($mine[$household]['has_calendar']) {
            return $this->onward(__('Shared calendar ready'));
        }
        $name = trim((string) ($data['name'] ?? ''));
        $why = app(Households::class)->addSpace($me, $household, 'calendar', $name !== '' ? $name : __('Household calendar'));
        if ($why !== null) {
            $this->refuse($why);
        }

        return $this->onward(__('Shared calendar made'));
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return 'not_started';
        }
        foreach ($this->households((string) $user->id, false) as $h) {
            if ($h['has_calendar']) {
                return 'done';
            }
        }

        return 'not_started';
    }

    /**
     * The households of this person, each with whether a shared calendar exists.
     *
     * @return list<array{id: string, name: string, has_calendar: bool}>
     */
    private function households(string $me, bool $headOnly = true): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }
        $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->whereNull('h.deleted_at')->where('m.user_id', $me)->where('m.status', 'active')
            ->when($headOnly, fn ($q) => $q->where('m.role', 'head'))
            ->orderBy('m.created_at')->limit(20)->get(['h.id', 'h.name']);
        $withCalendar = [];
        if ($rows->isNotEmpty() && Schema::hasTable('personal_calendars') && Schema::hasColumn('personal_calendars', 'household_id')) {
            $withCalendar = DB::table('personal_calendars')->whereIn('household_id', $rows->pluck('id')->all())
                ->when(Schema::hasColumn('personal_calendars', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->pluck('household_id')->map(fn ($v) => (string) $v)->all();
        }

        return $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'has_calendar' => in_array((string) $r->id, $withCalendar, true)])
            ->values()->all();
    }
}
