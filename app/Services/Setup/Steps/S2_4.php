<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Links\JoinLinks;
use App\Services\Links\NodeConnect;
use App\Services\Satellite\OwnBox;
use App\Services\Setup\Rehearsal\SampleAnswers;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S2.4 (W-0780): join a household that lives on another box. One page, two halves.
 *
 *   1. Link the box. The box owner types the other box's address; both owners compare six groups
 *      of digits and confirm (NodeConnect). A later person who is not the owner skips this half
 *      when the box already knows the other box, and sees a note otherwise.
 *   2. Ask to join, with the email address of a head of that household (JoinLinks, kind household).
 *      Then 'Waiting for an adult there to approve.'
 *
 * Each half resumes where it stopped: the page reads the link and the request every time.
 * A box away from the home network needs reach first (S5.1): the page says so.
 */
class S2_4 extends BaseStepPage
{
    use LinksABox;

    public function part(): string
    {
        return 'household_away';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();
        $chain = app(NodeConnect::class)->chain(DisplaySession::operator($request));
        $peers = app(OwnBox::class)->mainChoices();
        // A person who is not the owner can still ask over a link the owner made.
        if ($chain['half'] !== 'join' && ! $chain['operator'] && $peers !== []) {
            $chain['half'] = 'join';
        }
        $sent = self::shapeRequest($this->latestRequest($user, 'household'));

        return [
            'part' => $this->part(),
            'chain' => $chain,
            'peers' => $peers,
            'request' => $sent,
            'half' => self::afterJoin($chain, $sent),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'part' => $this->part(),
            'chain' => self::sampleChain(SampleAnswers::communities()[0]['address']),
            'peers' => [],
            'request' => null,
            'half' => 'confirm',
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'action' => ['required', 'string', 'in:'.implode(',', array_merge(self::connectActions(), ['join']))],
            'peer' => ['nullable', 'required_if:action,join', 'uuid'],
            'email' => ['nullable', 'required_if:action,join', 'email', 'max:190'],
        ] + $this->connectRules();
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($this->runConnect($request, $data)) {
            return $this->stay(__('Box link step saved'));
        }
        $why = app(JoinLinks::class)->send($request->user(), 'household', (string) $data['peer'], (string) $data['email'], S2_3::SCOPES, null);
        if ($why !== null) {
            $this->refuse($why);
        }

        return $this->stay(__('Asked to join a household on another box'));
    }

    public function probe(?User $user): ?string
    {
        if ($user === null || ! Schema::hasTable('join_requests') || ! Schema::hasTable('peer_links')) {
            return 'not_started';
        }
        $me = (string) $user->id;
        if (DB::table('peer_links')->where('kind', 'household')->where('direction', 'outgoing')->where('requester_user_id', $me)->where('status', 'active')->exists()) {
            return 'done';
        }

        return DB::table('join_requests')->where('kind', 'household')->where('direction', 'outgoing')->where('requester_user_id', $me)->where('status', 'pending')->exists()
            ? 'running' : 'not_started';
    }
}
