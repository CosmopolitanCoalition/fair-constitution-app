<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\ChamberVoteProposal;
use App\Models\ElectionBoard;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\Institutions\InstitutionBreakpoints;
use App\Services\Legislature\ChamberActService;
use App\Services\SettingsResolver;
use App\Support\RealPeople;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Work row W-1072: the guided step that names the members of the election board of a place.
 *
 * When the residents of a place reach breakpoint_election_board, the system announces the board
 * and makes it, forming, with no member (InstitutionOpenings). The open seats card of the place
 * leads here. A member of the legislature names the people, and the act is F-LEG-012: the
 * legislature votes on the act, then on each person named. When the seated members reach
 * election_board_min_members the board takes over from the first board
 * (ElectionBoardTransitionService). Any person reads this page; only a member files.
 */
class ElectionBoardStepController extends Controller
{
    public function __construct(private readonly ConstitutionalEngine $engine) {}

    public function show(Request $request, Legislature $legislature): Response
    {
        $place = (string) $legislature->jurisdiction_id;
        $board = ElectionBoard::query()->where('jurisdiction_id', $place)->where('is_bootstrap', false)
            ->whereIn('status', [ElectionBoard::STATUS_FORMING, ElectionBoard::STATUS_ACTIVE])->orderBy('created_at')->first();
        $minimum = InstitutionBreakpoints::boardMinimum($place, app(SettingsResolver::class));

        $seated = $board === null ? [] : $this->names(DB::table('election_board_members')
            ->where('election_board_id', (string) $board->id)->where('status', 'seated')->limit(200)->pluck('user_id')->all());
        $named = $board === null ? [] : $this->names(Appointment::query()->where('appointable_type', 'election_boards')
            ->where('appointable_id', (string) $board->id)
            ->whereIn('status', [Appointment::STATUS_NOMINATED, Appointment::STATUS_CONSENTED])->limit(200)->pluck('nominee_user_id')->all());
        $openAct = ChamberVoteProposal::query()->where('legislature_id', $legislature->id)
            ->where('proposal_kind', ChamberVoteProposal::KIND_ELECTION_BOARD_CREATION)
            ->where('status', ChamberVoteProposal::STATUS_OPEN)->first();
        $actNames = $openAct === null ? [] : $this->names((array) (((array) $openAct->payload)['nominees'] ?? []));

        $member = $request->user() !== null && LegislatureMember::query()->where('legislature_id', $legislature->id)
            ->where('user_id', (string) $request->user()->id)->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
        $state = match (true) {
            $board !== null && $board->status === ElectionBoard::STATUS_ACTIVE => 'active',
            $openAct !== null => 'act_open',
            $named !== [] => 'consent',
            default => 'name',
        };
        $placeName = (string) DB::table('jurisdictions')->where('id', $place)->value('name');

        return Inertia::render('Legislature/ElectionBoardStep', [
            'surface' => SurfaceMeta::for('legislature/legislature-home'),
            'legislature' => ['id' => (string) $legislature->id, 'place' => $placeName, 'href' => '/legislatures/'.$legislature->id],
            'state' => $state,
            'can' => $member && in_array($state, ['name', 'consent'], true),
            'member' => $member,
            'board' => ['exists' => $board !== null, 'status' => $board?->status, 'minimum' => $minimum,
                'seated' => $seated, 'named' => $named, 'in_act' => $actNames,
                'open' => max(0, $minimum - count($seated))],
            'urls' => ['people' => '/legislatures/'.$legislature->id.'/election-board/people', 'file' => '/legislatures/'.$legislature->id.'/election-board'],
            'words' => [
                'title' => __('Name the members of the election board'),
                'intro' => trans_choice('{1} The election board of :place runs its elections. It needs :n member or more. Until it has them, the first board of the system runs the elections.|[2,*] The election board of :place runs its elections. It needs :n members or more. Until it has them, the first board of the system runs the elections.', (int) $minimum, ['place' => $placeName, 'n' => $minimum]),
                'steps' => [
                    __('A member of the legislature names the people here. Every resident of the place may serve.'),
                    __('The legislature votes on the act. It needs two thirds of all serving members.'),
                    __('The legislature then votes on each person named. A person with a majority is seated.'),
                    __('When the seated members reach the number, the board takes over the elections.'),
                ],
                'state' => [
                    'active' => __('The election board has its members and runs the elections of this place.'),
                    'act_open' => __('An act that names members is open for a vote in the legislature.'),
                    'consent' => __('The legislature votes on each person named. You can name more people.'),
                    'name' => __('No person is named yet for the open seats.'),
                ][$state],
                'seated' => __('Seated members'),
                'named' => __('Named, the vote of the legislature is open'),
                'in_act' => __('Named in the act that is open for a vote'),
                'none' => __('Nobody yet'),
                'open_seats' => __('Seats still open'),
                'find' => __('Find a resident of this place by name'),
                'search' => __('Search'),
                'add' => __('Name this person'),
                'remove' => __('Remove'),
                'chosen' => __('People you name'),
                'file' => __('File the act that names these people'),
                'not_member' => __('Only a member of this legislature files this act. A resident who will serve tells a member.'),
                'to_chamber' => __('Open the legislature to vote'),
                'no_match' => __('No resident of this place has that name.'),
            ],
        ]);
    }

    /**
     * Residents of the place by the start of a name. Bounded: real people by name first (the
     * index of real accounts), then the ones with a confirmed home in this place. 20 rows.
     */
    public function people(Request $request, Legislature $legislature): JsonResponse
    {
        $d = $request->validate(['q' => 'required|string|min:2|max:80']);
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($d['q']))).'%';
        $found = RealPeople::query()->whereRaw("lower(name) like ? escape '!'", [$like])->orderBy('name')->limit(200)->get(['id', 'name']);
        $residents = DB::table('residency_confirmations')->where('jurisdiction_id', (string) $legislature->jurisdiction_id)
            ->where('is_active', true)->whereIn('user_id', $found->pluck('id')->all())->pluck('user_id')->map(fn ($id) => (string) $id)->flip();

        return response()->json(['people' => $found->filter(fn ($u) => $residents->has((string) $u->id))->take(20)
            ->map(fn ($u) => ['id' => (string) $u->id, 'name' => (string) $u->name])->values()]);
    }

    /** F-LEG-012: the act that names the members. The engine checks the seat of the filer and the rule. */
    public function file(Request $request, Legislature $legislature): RedirectResponse
    {
        $validated = $request->validate(['nominees' => ['required', 'array', 'min:1', 'max:50'], 'nominees.*' => ['uuid']]);

        $this->engine->file('F-LEG-012', $request->user(), [
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'nominees' => array_values(array_unique($validated['nominees'])),
        ]);

        return back()->with('status', __('The act is filed. The legislature votes on it, then on each person named.'));
    }

    /** @return list<array{id: string, name: string}> */
    private function names(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('strval', $userIds)));
        if ($userIds === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $userIds)->orderBy('name')->get(['id', 'name', 'display_name'])
            ->map(fn ($u) => ['id' => (string) $u->id, 'name' => (string) ($u->display_name ?: $u->name)])->all();
    }
}
