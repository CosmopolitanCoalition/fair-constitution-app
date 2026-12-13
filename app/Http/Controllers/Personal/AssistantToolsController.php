<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\ToolCatalog;
use App\Services\Household\Households;
use App\Services\Node\NodeKits;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * W-0525 - the assistant tools page in Settings. Everyone reads the whole list.
 * A person switches a tool or a toolkit for their own assistant. The head of a household
 * switches it for the household's shared display. The node operator forbids it for everyone.
 * The page also shows what the permission check says for each tool right now, and the requests
 * the node refused. The former page at /node/assistant/tools showed those two parts. It now leads here.
 */
class AssistantToolsController extends Controller
{
    public function __construct(private readonly ToolCatalog $catalog, private readonly Households $households, private readonly NodeKits $kits) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/AssistantTools', $this->view($r));
    }

    public function index(Request $r)
    {
        return $this->view($r);
    }

    public function set(Request $r)
    {
        // A guest on a shared display changes nothing.
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'scope' => 'required|string|in:me,household,node',
            'household_id' => 'required_if:scope,household|nullable|uuid',
            'kind' => 'required|string|in:tool,toolkit',
            'id' => 'required|string|max:40',
            'on' => 'required|boolean',
        ]);
        $uid = (string) $r->user()->id;
        $on = (bool) $d['on'];

        if ($d['scope'] === 'node') {
            // Only an operator who signed in fully sets the node's limits.
            abort_unless(DisplaySession::operator($r), 403);
            $problem = $this->catalog->setNode($d['kind'], $d['id'], $on, $uid);
        } elseif ($d['scope'] === 'household') {
            abort_unless($this->kits->on('household'), 404);
            abort_unless($this->households->membership($uid, (string) $d['household_id'])?->role === 'head', 403);
            $problem = $this->catalog->setHousehold((string) $d['household_id'], $d['kind'], $d['id'], $on, $uid);
        } else {
            $problem = $this->catalog->setPerson($uid, $d['kind'], $d['id'], $on);
        }
        abort_if($problem !== null, 422, (string) $problem);

        return $this->view($r);
    }

    /** What the page shows: every tool and toolkit, the state of each switch, and what this person may switch. */
    private function view(Request $r): array
    {
        $uid = (string) $r->user()->id;

        return $this->catalog->listing($uid, $this->headed($uid)) + ['can_node' => DisplaySession::operator($r)] + $this->rightNow($uid);
    }

    /**
     * What the permission check says for this person right now, tool by tool, the tool sets the
     * person holds now, and the newest requests the node refused. A node that lacks a table the
     * check reads shows these parts empty. The switches on the page still work there.
     *
     * @return array{access: array<string, array{allowed: bool, reason: ?string}>, held_toolkits: list<string>, refusals: list<array<string, mixed>>, store_policies: list<array<string, mixed>>}
     */
    private function rightNow(string $userId): array
    {
        $access = app(AssistantAccess::class);
        $decisions = rescue(function () use ($access, $userId) {
            $out = [];
            foreach (ToolCatalog::all() as $tool) {
                $d = $access->decide($userId, (string) $tool['id']);
                $out[(string) $tool['id']] = ['allowed' => (bool) $d['allowed'], 'reason' => $d['allowed'] ? null : (string) $d['reason']];
            }

            return $out;
        }, [], false);

        return [
            'access' => $decisions,
            'held_toolkits' => rescue(fn () => $access->toolkits($userId), [], false),
            'refusals' => $access->refusals($userId),
            // W-0522 - the shared stores this person sets the policy of: as a household head or an organization officer.
            'store_policies' => rescue(fn () => app(\App\Services\Assistant\StorePolicy::class)->view($userId,
                array_values(array_filter(\App\Services\Assistant\StorePolicy::OWNER_KINDS, fn ($kind) => $this->kits->on($kind)))), [], false),
        ];
    }

    /**
     * The households this person heads. Empty when the household kit is off on this node.
     *
     * @return list<array{id: string, name: string}>
     */
    private function headed(string $userId): array
    {
        if (! $this->kits->on('household')) {
            return [];
        }

        // A node before its household update has no household tables. The page then shows no household part.
        return rescue(fn () => DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->whereNull('h.deleted_at')->where('m.user_id', $userId)->where('m.status', 'active')->where('m.role', 'head')
            ->orderBy('h.created_at')->get(['h.id', 'h.name'])
            ->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->all(), [], false);
    }
}
