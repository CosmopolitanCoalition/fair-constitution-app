<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\Households;
use App\Services\Powers\AgeOfMajority;
use App\Services\Powers\MinorMarks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * powers-age lane (W-0716): birth dates of household members and the age of majority that
 * applies to each. A member reads the list. A birth date shows only to the head and to the
 * member it belongs to. The head sets any member's birth date; a member sets their own.
 */
class HouseholdAgeController extends Controller
{
    public function __construct(
        private readonly Households $households,
        private readonly MinorMarks $marks,
        private readonly AgeOfMajority $ages,
    ) {}

    public function show(Request $r, string $id)
    {
        $me = (string) $r->user()->id;
        abort_unless($this->households->membership($me, $id) !== null, 404);

        return $this->payload($me, $id);
    }

    public function update(Request $r, string $id, string $user)
    {
        $d = $r->validate(['birth_date' => 'nullable|string|max:10']);
        $me = (string) $r->user()->id;
        abort_unless($this->households->membership($me, $id) !== null, 404);
        $date = isset($d['birth_date']) && $d['birth_date'] !== '' ? (string) $d['birth_date'] : null;

        if ($problem = $this->marks->setBirthDate($me, $id, $user, $date)) {
            return response()->json(['message' => $problem], 422);
        }

        return ['ages' => $this->payload($me, $id), 'state' => $this->households->view($me)];
    }

    /** @return array<string, mixed> */
    private function payload(string $me, string $householdId): array
    {
        $myRole = $this->households->membership($me, $householdId)?->role;
        $ready = $this->marks->ready();
        $rows = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->orderBy('created_at')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return [
            'ready' => $ready,
            'may_edit_all' => $myRole === 'head',
            'members' => $rows->map(fn ($m) => [
                'user_id' => (string) $m->user_id,
                'name' => ($names[$m->user_id]->display_name ?? null) ?: ($names[$m->user_id]->name ?? ''),
                'me' => (string) $m->user_id === $me,
                'role' => (string) $m->role,
                'is_minor' => ! empty($m->is_minor),
                'birth_date' => $ready && ($myRole === 'head' || (string) $m->user_id === $me) && ! empty($m->birth_date) ? substr((string) $m->birth_date, 0, 10) : null,
                'age_of_majority' => $this->ages->forUser((string) $m->user_id),
            ])->values()->all(),
        ];
    }
}
