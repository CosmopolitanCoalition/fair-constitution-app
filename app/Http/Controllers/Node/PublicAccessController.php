<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Jobs\Node\TellPeersNewAddressJob;
use App\Services\Flows\Box\ReachGuide;
use App\Services\Node\DirectPath;
use App\Services\Node\PublicAccess;
use App\Services\Node\SelfAddress;
use App\Services\Node\TunnelMaker;
use App\Services\Reach\NetworkCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0539 - the "Reach this node from outside" page. Any signed-in person reads how the node is
 * reached and what the last check saw. Only the node operator saves the address and the tunnel
 * token, removes them, and starts a check. The token goes to the vault and is never sent back.
 */
class PublicAccessController extends Controller
{
    public function __construct(private readonly PublicAccess $access) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/Reach', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    public function save(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->access->ready(), 422, __('This box cannot store the address yet. Run the database update first.'));
        $d = $r->validate([
            'method' => 'required|string|in:'.implode(',', PublicAccess::METHODS),
            'host' => 'required|string|max:300',
            'token' => 'nullable|string|max:6000',
        ]);
        $before = SelfAddress::url();
        $this->access->save((string) $r->user()->id, $d);
        TellPeersNewAddressJob::ifMoved($before);

        return response()->json($this->state($r));
    }

    /** W-0539: makes the tunnel at the provider and starts it. A pasted key is used one time and not stored. */
    public function make(Request $r, TunnelMaker $maker): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['host' => 'required|string|max:300', 'key' => 'nullable|string|max:600']);
        $before = SelfAddress::url();
        $made = $maker->make((string) $r->user()->id, $d['host'], (string) ($d['key'] ?? ''));
        abort_unless($made['ok'], 422, $made['words']);
        TellPeersNewAddressJob::ifMoved($before);

        return response()->json($this->state($r) + ['said' => $made['words']]);
    }

    public function forget(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->access->ready(), 422, __('This box has no saved address.'));
        $before = SelfAddress::url();
        $this->access->clear((string) $r->user()->id);
        TellPeersNewAddressJob::ifMoved($before);

        return response()->json($this->state($r));
    }

    /** W-0616: the node operator asks the box to start the tunnel again, or to stop it. The host step of the box carries it out. */
    public function tunnel(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['action' => 'required|string|in:start,stop']);
        abort_unless($this->access->ready() && $this->access->state(true)['token_stored'], 422, __('Save the tunnel token first.'));
        $said = $this->access->askTunnel($d['action'], (string) $r->user()->id);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    /** Asks the public address for the check path one time. The answer is in `checked` and in `last_check`. */
    public function check(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->access->ready(), 422, __('This box has no saved address.'));
        $result = $this->access->check();

        return response()->json($this->state($r) + ['checked' => $result]);
    }

    /** W-0673: the node operator asks the box to start or stop the secure address at home (port 443). The host step of the box carries it out. */
    public function direct(Request $r, DirectPath $direct): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['action' => 'required|string|in:start,stop']);
        $said = $direct->ask($d['action'], (string) $r->user()->id);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    /** W-0673: one check of the direct path from inside the box. The answer is in `direct.last_check`. */
    public function directCheck(Request $r, DirectPath $direct): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $direct->check();

        return response()->json($this->state($r));
    }

    /** The check path. Open to everyone. It answers with the hash of the one-time value of a running check. */
    public function answer(): JsonResponse
    {
        return response()->json(['reach' => $this->access->answer()])->header('Cache-Control', 'no-store');
    }

    private function state(Request $r): array
    {
        // first-run-links (W-0613): the address this node gives other nodes, the saved one first.
        // Lane S2 (wn-reach-check): the newest network check, readable by anyone signed in.
        return $this->access->state((bool) $r->user()->is_operator) + [
            'stated_address' => SelfAddress::url(),
            'network_check' => app(NetworkCheck::class)->latest(),
            // W-0673: the direct path at home: the router line, the certificate of the name and the TLS service.
            'direct' => app(DirectPath::class)->state((bool) $r->user()->is_operator),
            // W-0539: the domains this box keeps a DNS key for. The key itself is never sent.
            'key_domains' => $r->user()->is_operator ? app(TunnelMaker::class)->domains() : [],
            // The three ways from outside and where each one stands, as the reach-box guide says them.
            'ways' => app(ReachGuide::class)->ways(),
        ];
    }
}
