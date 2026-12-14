<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Models\FederationPeer;
use App\Services\Feed\Copies\PostMediaCopies;
use App\Services\Feed\Copies\PostMediaSource;
use App\Services\Feed\Copies\PostMediaWire;
use App\Services\Mesh\PeerRefusals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane media-copies (W-0754). The node-to-node routes of post media copies. Reached only under
 * federation.signed (pinned): the request is signed by a linked node, inside the time window, and
 * a nonce of the second signed form is taken once only.
 *
 *   GET  permit  the owner's node checks one reader of one file now, and answers with a sealed yes.
 *   GET  range   the same check, then the bytes from one offset to another.
 *   GET  check   which kept files are not offered any more. A slow schedule asks this.
 *   POST notice  the owner's node tells this node to remove its copies of some files.
 *
 * Every route checks that the link is approved and not ended. The answers are bounded in size.
 * A refusal for an ended link is recorded where the mesh health page reads it; the peer channel
 * records the other refusals itself.
 */
class PostMediaController extends Controller
{
    public function permit(Request $request, PostMediaSource $source): JsonResponse
    {
        $peer = $request->attributes->get('peer');
        $ids = $this->ids($request);
        $reader = $request->query('reader');
        $nonce = $request->query('nonce');
        if (! $peer instanceof FederationPeer || $ids === null || ! PostMediaWire::wellFormedRef($reader) || ! PostMediaWire::wellFormedNonce($nonce)) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $body] = $source->permit($peer, $ids['link'], $ids['post'], $ids['file'], $reader, $nonce);
        $this->noteRefusal($peer, $request, $status, $body);

        return response()->json($body, $status);
    }

    /** The bytes of one range of one file. The asking node checks the whole file against the SHA-256 in the signed list. */
    public function range(Request $request, PostMediaSource $source): Response
    {
        $peer = $request->attributes->get('peer');
        $ids = $this->ids($request);
        $reader = $request->query('reader');
        $from = $request->query('from');
        $to = $request->query('to');
        if (! $peer instanceof FederationPeer || $ids === null || ! PostMediaWire::wellFormedRef($reader)
            || ! is_string($from) || ! ctype_digit($from) || ! is_string($to) || ! ctype_digit($to) || strlen($from) > 15 || strlen($to) > 15) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $body] = $source->range($peer, $ids['link'], $ids['post'], $ids['file'], $reader, (int) $from, (int) $to);
        if ($status !== 206) {
            $this->noteRefusal($peer, $request, $status, $body);

            return response()->json($body, $status);
        }

        return response($body['bytes'], 206, [
            'Content-Type' => 'application/octet-stream',
            'Content-Range' => 'bytes '.$body['from'].'-'.$body['to'].'/'.$body['total'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Post-File-Sha256' => $body['sha256'],
        ]);
    }

    public function check(Request $request, PostMediaSource $source): JsonResponse
    {
        $peer = $request->attributes->get('peer');
        $link = $request->query('link');
        $nonce = $request->query('nonce');
        $text = $request->query('items');
        if (! $peer instanceof FederationPeer || ! is_string($link) || ! Str::isUuid($link) || ! PostMediaWire::wellFormedNonce($nonce)
            || ! is_string($text) || strlen($text) > PostMediaWire::MAX_ITEMS * 80) {
            return response()->json(['state' => 'invalid'], 422);
        }
        $items = [];
        foreach (array_filter(explode(',', strtolower($text))) as $item) {
            $parts = explode(':', $item);
            if (count($parts) !== 2 || ! Str::isUuid($parts[0]) || ! Str::isUuid($parts[1])) {
                return response()->json(['state' => 'invalid'], 422);
            }
            $items[] = $item;
        }
        if (count($items) > PostMediaWire::MAX_ITEMS) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $body] = $source->check($peer, $link, $items, $nonce);
        $this->noteRefusal($peer, $request, $status, $body);

        return response()->json($body, $status);
    }

    public function notice(Request $request, PostMediaCopies $copies): JsonResponse
    {
        $peer = $request->attributes->get('peer');
        if (! $peer instanceof FederationPeer) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $body] = $copies->receiveNotice($peer, $request->input('link'), $request->input('items'));
        $this->noteRefusal($peer, $request, $status, $body);

        return response()->json($body, $status);
    }

    /**
     * The link, post and file ids of the query, or null when one is missing or not an id.
     *
     * @return array{link: string, post: string, file: string}|null
     */
    private function ids(Request $request): ?array
    {
        $out = [];
        foreach (['link', 'post', 'file'] as $key) {
            $value = $request->query($key);
            if (! is_string($value) || ! Str::isUuid($value)) {
                return null;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /** A request under a link that is not active here is recorded for the mesh health page. */
    private function noteRefusal(FederationPeer $peer, Request $request, int $status, array $body): void
    {
        if ($status === 404 && ($body['state'] ?? null) === 'no_link') {
            PeerRefusals::record((string) $peer->server_id, 'refused_entry', $request->path(), 'no_link');
        }
    }
}
