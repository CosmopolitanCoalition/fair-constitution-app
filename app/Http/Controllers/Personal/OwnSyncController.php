<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Consent\ConsentLedger;
use App\Services\OwnSync\OwnSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Lane home-shares (W-0723): the page where a person keeps their calendar and tasks in step with
 * another node of their own, for example the box in the car. It lists the person links to other
 * nodes, lets the person allow the sync on this node, starts a sync, and shows a card for each
 * field that changed on both nodes, with both values, until the person chooses one.
 */
class OwnSyncController extends Controller
{
    /** The stores a person may allow, and the link scope each needs. */
    private const STORES = ['calendar' => 'calendar', 'tasks' => 'datastore', 'contacts' => 'datastore', 'assistant_memory' => 'datastore'];

    public function __construct(private readonly OwnSync $sync) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/OwnSync', ['state' => $this->view($r)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->view($r));
    }

    /** The person allows the other node to sync one store of theirs, under the link. */
    public function allow(Request $r, string $link): JsonResponse
    {
        $d = $r->validate(['store' => 'required|string|in:calendar,tasks,contacts,assistant_memory']);
        $ledger = app(ConsentLedger::class);
        // W-0517: an own box approved before the memories took part holds a grant for the voice relay
        // only. That grant gets the verb "sync" beside the verbs it has.
        $kept = \Illuminate\Support\Str::isUuid($link) && \Illuminate\Support\Facades\Schema::hasTable('consent_grants')
            ? DB::table('consent_grants')->where('link_id', $link)->where('status', 'active')->where('what_type', 'store')->where('what_id', $d['store'])
                ->where('grantor_id', (string) $r->user()->id)->first(['id', 'verbs', 'expires_at'])
            : null;
        if ($kept !== null && $kept->expires_at === null) {
            $verbs = array_values(array_unique(array_merge((array) json_decode((string) $kept->verbs, true), ['sync'])));
            $problem = $ledger->change($r->user(), (string) $kept->id, $verbs, null);
        } else {
            $problem = $ledger->grant($r->user(), $link, 'store', $d['store'], ['sync'], null);
        }
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['state' => $this->view($r)]);
    }

    public function run(Request $r, string $link): JsonResponse
    {
        $result = $this->sync->run($r->user(), $link);
        abort_if(is_string($result), 422, is_string($result) ? $result : '');

        return response()->json(['result' => $result, 'state' => $this->view($r)]);
    }

    public function choose(Request $r, string $card): JsonResponse
    {
        $d = $r->validate(['side' => 'required|string|in:here,there']);
        $problem = $this->sync->choose($r->user(), $card, $d['side']);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['state' => $this->view($r)]);
    }

    /** @return array<string, mixed> */
    private function view(Request $r): array
    {
        $user = $r->user();
        $links = $this->sync->links($user);
        // Which stores this person already allows under each link, read from the consent ledger rows.
        $allowed = [];
        if ($links !== [] && \Illuminate\Support\Facades\Schema::hasTable('consent_grants')) {
            foreach (DB::table('consent_grants')->whereIn('link_id', array_column($links, 'id'))->where('status', 'active')
                ->where('what_type', 'store')->whereIn('what_id', array_keys(self::STORES))->limit(200)->get(['link_id', 'what_id', 'verbs', 'grantor_id']) as $g) {
                if ((string) $g->grantor_id === (string) $user->id && in_array('sync', (array) json_decode((string) $g->verbs, true), true)) {
                    $allowed[(string) $g->link_id][] = (string) $g->what_id;
                }
            }
        }
        foreach ($links as &$l) {
            $l['allowed'] = array_values(array_unique($allowed[$l['id']] ?? []));
            $l['can_allow'] = array_values(array_filter(array_keys(self::STORES), fn ($s) => in_array(self::STORES[$s], $l['scopes'], true)));
        }
        unset($l);

        return ['ready' => $this->sync->ready(), 'links' => $links, 'cards' => $this->sync->cards((string) $user->id)];
    }
}
