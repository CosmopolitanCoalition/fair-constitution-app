<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyPeerSignature;
use App\Models\FederationPeer;
use App\Services\Feed\PostMedia;
use App\Services\Feed\PostReach;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane posts-reach (W-0541): a linked node reads the posts this node offers to it under one link,
 * or one file of such a post. Reached only under federation.signed (pinned), and only with GET.
 * Nothing is written. PostReach checks the one rule for each post at each read.
 */
class PostReachController extends Controller
{
    public function list(Request $request, PostReach $reach): JsonResponse
    {
        $peer = $request->attributes->get('peer');
        $link = $request->query('link');
        $nonce = $request->query('nonce');
        if (! $peer instanceof FederationPeer || ! is_string($link) || ! Str::isUuid($link)
            || ! is_string($nonce) || preg_match('/^[A-Za-z0-9]{16,64}$/', $nonce) !== 1) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $body] = $reach->serve($peer, $link, $nonce);
        // Every linked box asks this again and again, and most links share no posts. So this "no" is no refused
        // message: it must not fill the list of refusals and ask the owner for attention for ever.
        if (($body['state'] ?? null) === 'no_grant') {
            $request->attributes->set(VerifyPeerSignature::ORDINARY, true);
        }

        return response()->json($body, $status);
    }

    /** The bytes of one file. The asking node checks them against the SHA-256 in the signed list. */
    public function file(Request $request, PostReach $reach, PostMedia $media): Response
    {
        $peer = $request->attributes->get('peer');
        $ids = [];
        foreach (['link', 'post', 'file'] as $key) {
            $value = $request->query($key);
            if (! is_string($value) || ! Str::isUuid($value)) {
                return response()->json(['state' => 'invalid'], 422);
            }
            $ids[$key] = $value;
        }
        if (! $peer instanceof FederationPeer) {
            return response()->json(['state' => 'invalid'], 422);
        }
        [$status, $row] = $reach->serveFile($peer, $ids['link'], $ids['post'], $ids['file']);
        if ($status !== 200 || ! is_object($row)) {
            return response()->json(is_array($row) ? $row : ['state' => 'not_found'], $status);
        }
        $disk = Storage::disk($media->disk());
        if (! $disk->exists((string) $row->path)) {
            return response()->json(['state' => 'not_found'], 404);
        }

        return response((string) $disk->get((string) $row->path), 200, [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Post-File-Sha256' => (string) $row->sha256,
        ]);
    }
}
