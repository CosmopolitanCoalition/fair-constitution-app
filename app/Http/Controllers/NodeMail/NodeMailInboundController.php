<?php

namespace App\Http\Controllers\NodeMail;

use App\Http\Controllers\Controller;
use App\Services\NodeMail\NodeMailConfig;
use App\Services\NodeMail\NodeMailInbox;
use Illuminate\Http\Request;

/**
 * Lane node-mail (W-0501): the two calls the node's mail container makes to the app.
 *
 *   check    asked for each recipient while the sending server is still connected. The answer is
 *            one line for the Postfix policy protocol: DUNNO lets the mail in, REJECT refuses it,
 *            DEFER asks the sender to try later.
 *   inbound  hands one received message for one recipient. The body is the raw message.
 *
 * Both carry the shared secret of the container (NodeMailConfig::secret). A call without the right
 * secret gets 403, and a node with no secret answers 404. The routes are outside the web group: no
 * session, no cookie.
 */
class NodeMailInboundController extends Controller
{
    private function guard(Request $request, NodeMailConfig $config): void
    {
        $secret = $config->secret();
        abort_if($secret === '', 404);
        abort_unless(hash_equals($secret, (string) $request->header('X-Node-Mail-Secret')), 403);
    }

    public function check(Request $request, NodeMailConfig $config, NodeMailInbox $inbox)
    {
        $this->guard($request, $config);
        $state = $inbox->check((string) $request->header('X-Mail-From', ''), (string) $request->header('X-Mail-To', ''));
        $action = match ($state) {
            'ok' => 'DUNNO',
            'unknown' => 'REJECT 5.1.1 No such person here',
            'relay' => 'REJECT 5.7.1 This server does not relay mail',
            'slow_down' => 'DEFER_IF_PERMIT 4.7.1 Too much mail from this sender. Try later',
            default => 'DEFER_IF_PERMIT 4.3.2 Mail is not taken now. Try later',
        };

        return response('action='.$action, 200, ['Content-Type' => 'text/plain']);
    }

    public function inbound(Request $request, NodeMailConfig $config, NodeMailInbox $inbox)
    {
        $this->guard($request, $config);
        // A message over the limit is refused before its body is read.
        $length = (int) $request->header('Content-Length', '0');
        if ($length > $inbox->maxBytes()) {
            return response()->json(['state' => 'too_big'], 413);
        }
        $result = $inbox->receive((string) $request->getContent(), (string) $request->header('X-Mail-From', ''), (string) $request->header('X-Mail-To', ''));
        $status = match ($result['state']) {
            'kept' => 200,
            'unknown' => 422,
            'relay' => 409,
            'too_big' => 413,
            'slow_down' => 429,
            default => 503,
        };

        return response()->json(['state' => $result['state'], 'kept' => count($result['ids'])], $status);
    }
}
