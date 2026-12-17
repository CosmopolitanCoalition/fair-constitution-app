<?php

namespace App\Services\Setup\Steps;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Models\User;
use App\Services\Links\JoinLinks;
use App\Services\Links\NodeConnect;
use App\Services\Satellite\OwnBox;
use App\Services\Setup\Steps\Concerns\LinksABox;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S2.7 (W-0780): start or join an organization. Three cards and Skip.
 *
 *   start  a name and a type, then 'What will this organization do with money?' with the tiles of
 *          OrganizationController::MONEY_TILES. The registration is F-IND-012 in the person's home
 *          place; with no home place yet the plan is kept for the Finish card.
 *   here   'I was invited to one on this box': the code of the organization; its agent approves
 *          (JoinLinks, kind organization, on this box).
 *   away   'It lives on another box': link the box, compare digits, ask to join. Today only the
 *          box owner sends this request to another box (JoinLinks NODE_KINDS); the card says so.
 */
class S2_7 extends BaseStepPage
{
    use LinksABox;

    public function part(): string
    {
        return 'organization';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();
        $operator = DisplaySession::operator($request);
        $chain = app(NodeConnect::class)->chain($operator);
        $here = self::shapeRequest($this->latestRequest($user, 'organization', 'local'));
        $away = $operator ? self::shapeRequest($this->latestRequest($user, 'organization')) : null;

        return [
            'part' => $this->part(),
            'card' => OrganizationController::startCard($user),
            'request_here' => $here,
            'request_away' => $away,
            'chain' => $chain,
            'peers' => app(OwnBox::class)->mainChoices(),
            'half' => self::afterJoin($chain, $away),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'part' => $this->part(),
            'card' => ['types' => OrganizationController::START_TYPES, 'money_tiles' => OrganizationController::MONEY_TILES, 'plans' => [], 'mine' => []],
            'request_here' => null,
            'request_away' => null,
            'chain' => self::sampleChain('https://riverside.example.org'),
            'peers' => [],
            'half' => 'confirm',
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'action' => ['required', 'string', 'in:'.implode(',', array_merge(self::connectActions(), ['start', 'here', 'away']))],
            'name' => ['nullable', 'required_if:action,start', 'string', 'min:2', 'max:160'],
            'type' => ['nullable', 'required_if:action,start', 'string', 'in:'.implode(',', OrganizationController::START_TYPES)],
            'tiles' => ['nullable', 'array', 'max:6'],
            'tiles.*' => ['string', 'in:'.implode(',', OrganizationController::MONEY_TILES)],
            'code' => ['nullable', 'required_if:action,here,away', 'string', 'max:190'],
            'peer' => ['nullable', 'required_if:action,away', 'uuid'],
        ] + $this->connectRules();
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if ($this->runConnect($request, $data)) {
            return $this->stay(__('Box link step saved'));
        }
        $user = $request->user();
        $action = (string) $data['action'];
        if ($action === 'start') {
            try {
                $out = app(OrganizationController::class)->startFromCard($user, trim((string) $data['name']), (string) $data['type'], (array) ($data['tiles'] ?? []));
            } catch (ConstitutionalViolation $e) {
                $this->refuse($e->getMessage());
            }
            if (! empty($out['refused'])) {
                $this->refuse((string) $out['message']);
            }
            if ($out['parked']) {
                // The plan is kept. The page lists it with the line that it waits for a home place.
                return $this->stay(__('Organization plan saved'));
            }

            return $this->onward(__('Organization started'));
        }
        $links = app(JoinLinks::class);
        $why = $action === 'here'
            ? $links->send($user, 'organization', null, trim((string) $data['code']), ['members'], null)
            : $links->send($user, 'organization', (string) $data['peer'], trim((string) $data['code']), ['members'], null);
        if ($why !== null) {
            $this->refuse($why);
        }

        return $this->stay(__('Asked to join an organization'));
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return 'not_started';
        }
        $me = (string) $user->id;
        $agent = Schema::hasTable('organizations') && DB::table('organizations')->where('agent_user_id', $me)->where('status', '!=', 'dissolved')->exists();
        $linked = Schema::hasTable('peer_links') && DB::table('peer_links')->where('kind', 'organization')->where('requester_user_id', $me)->where('status', 'active')->exists();
        if ($agent || $linked) {
            return 'done';
        }
        $waiting = Schema::hasTable('join_requests') && DB::table('join_requests')->where('kind', 'organization')->where('requester_user_id', $me)->where('status', 'pending')->exists();
        $planned = Schema::hasTable('organization_money_plans') && DB::table('organization_money_plans')->where('user_id', $me)->where('status', 'planned')->exists();

        return $waiting || $planned ? 'running' : 'not_started';
    }
}
