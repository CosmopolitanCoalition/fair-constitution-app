<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Household\Households;
use App\Services\Links\JoinLinks;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Services\Setup\Steps\Concerns\LinksABox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S2.3 (W-0780): join a household on this box.
 *
 * The person sees the invitations that wait for them, with Accept and Refuse, and can ask to join
 * a household on this box by the email address of one of its heads. A head approves the request
 * on the Links page; the approval makes the person a member at once (JoinLinks). A person who
 * already joined a household here is not asked again.
 */
class S2_3 extends BaseStepPage
{
    use LinksABox;

    /** What a household request asks for. */
    public const SCOPES = ['members', 'calendar'];

    public function part(): string
    {
        return 'household_here';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();

        return [
            'part' => $this->part(),
            'invitations' => $user === null ? [] : $this->invitations((string) $user->id),
            'request' => self::shapeRequest($this->latestRequest($user, 'household', 'local')),
            'joined' => $user === null ? [] : $this->joined((string) $user->id),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'part' => $this->part(),
            'invitations' => [['household_id' => '00000000-0000-4000-8000-000000000011', 'name' => __('Rivera home'), 'by' => SampleAnswers::household()[1]['name']]],
            'request' => null,
            'joined' => [],
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'action' => ['required', 'string', 'in:accept,refuse,ask'],
            'household' => ['nullable', 'required_if:action,accept,refuse', 'uuid'],
            'email' => ['nullable', 'required_if:action,ask', 'email', 'max:190'],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $user = $request->user();
        $action = (string) $data['action'];
        if ($action === 'ask') {
            $why = app(JoinLinks::class)->send($user, 'household', null, (string) $data['email'], self::SCOPES, null);
            if ($why !== null) {
                $this->refuse($why);
            }

            return $this->stay(__('Asked to join a household'));
        }
        $accept = $action === 'accept';
        if (! app(Households::class)->respond((string) $user->id, (string) $data['household'], $accept)) {
            $this->refuse(__('This invitation is not open any more.'));
        }

        return $accept ? $this->onward(__('Joined a household')) : $this->stay(null);
    }

    public function probe(?User $user): ?string
    {
        if ($user === null || ! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return 'not_started';
        }
        $me = (string) $user->id;
        if ($this->joined($me) !== []) {
            return 'done';
        }
        $invited = DB::table('household_members')->where('user_id', $me)->where('status', 'invited')->exists();
        $asked = Schema::hasTable('join_requests') && DB::table('join_requests')->where('kind', 'household')->where('direction', 'local')
            ->where('requester_user_id', $me)->where('status', 'pending')->exists();

        return $invited || $asked ? 'running' : 'not_started';
    }

    /** @return list<array{household_id: string, name: string, by: ?string}> the invitations that wait for this person */
    private function invitations(string $me): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }

        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.invited_by')
            ->whereNull('h.deleted_at')->where('m.user_id', $me)->where('m.status', 'invited')
            ->orderBy('m.created_at')->limit(20)->get(['h.id', 'h.name', 'u.name as by'])
            ->map(fn ($r) => ['household_id' => (string) $r->id, 'name' => (string) $r->name, 'by' => $r->by !== null ? (string) $r->by : null])
            ->values()->all();
    }

    /** @return list<array{household_id: string, name: string}> the households of others this person is an active member of */
    private function joined(string $me): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }

        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->whereNull('h.deleted_at')->where('m.user_id', $me)->where('m.status', 'active')
            ->where(fn ($q) => $q->whereNull('h.created_by')->orWhere('h.created_by', '!=', $me))
            ->orderBy('m.created_at')->limit(20)->get(['h.id', 'h.name'])
            ->map(fn ($r) => ['household_id' => (string) $r->id, 'name' => (string) $r->name])->values()->all();
    }
}
