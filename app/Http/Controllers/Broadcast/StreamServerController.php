<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\Broadcasts;
use App\Services\Rooms\StreamsIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The calls the node's stream server makes to the app. They carry the shared secret, or they are the
 * stream server asking whether a reader or sender may proceed.
 */
class StreamServerController extends Controller
{
    private function secret(): string
    {
        $s = (string) config('room_broadcast.secret');
        abort_if($s === '', 404);

        return $s;
    }

    /** The broadcasts to carry now. The caller reports the ones it is carrying. */
    public function jobs(Request $r, Broadcasts $broadcasts)
    {
        abort_unless(hash_equals($this->secret(), (string) $r->header('X-Broadcast-Secret')), 403);
        $broadcasts->sweep();
        $ids = fn (string $key) => array_values(array_filter(explode(',', (string) $r->query($key, '')), fn ($id) => (bool) preg_match('/^[0-9a-f-]{36}$/', $id)));
        $running = $ids('running');
        if ($running) {
            DB::table('room_broadcasts')->whereIn('id', $running)->where('status', '!=', 'ended')->update(['relay_seen_at' => now()]);
        }
        // Work row W-0543: the places that took the stream, and the ones that did not, by their number only.
        $failed = [];
        foreach (explode(',', (string) $r->query('failed', '')) as $one) {
            if (preg_match('/^([0-9a-f-]{36}):(a|\d{1,2}(?:\.\d{1,2})*)$/', $one, $m)) {
                $failed[$m[1]] = $m[2] === 'a' ? null : array_map(intval(...), explode('.', $m[2]));
            }
        }
        $broadcasts->reported($ids('sending'), $failed);

        return response($broadcasts->jobs(), 200, ['Content-Type' => 'text/plain']);
    }

    /** MediaMTX asks before each publish and read. Any 2xx allows it. */
    public function auth(Request $r)
    {
        $secret = $this->secret();
        if ($r->input('user') === 'relay' && hash_equals($secret, (string) $r->input('password'))) {
            return response()->noContent();
        }
        $path = (string) $r->input('path');
        $action = (string) $r->input('action');
        if (preg_match('#^(live|out)/([0-9a-f-]{36})$#', $path, $m)) {
            $b = DB::table('room_broadcasts')->where('id', $m[2])->where('status', '!=', 'ended')->first();
            if ($b && $m[1] === 'out' && in_array($action, ['read', 'playback'], true) && $b->on_node) {
                return response()->noContent();
            }
            parse_str((string) $r->input('query'), $q);
            $token = (string) ($q['token'] ?? $r->input('password') ?? '');
            if ($b && $m[1] === 'live' && $action === 'publish' && in_array($b->source, ['push', 'repeat'], true) && $b->push_token_hash && hash_equals($b->push_token_hash, hash('sha256', $token))) {
                DB::table('room_broadcasts')->where('id', $b->id)->update(['status' => 'live', 'last_chunk_at' => now()]);

                return response()->noContent();
            }
        }

        // Work row W-1119: a stream for a call. A tool sends it with its stream key, and the program of the call reads it with its own password.
        if (preg_match('#^in/([0-9a-f-]{36})$#', $path, $m)) {
            parse_str((string) $r->input('query'), $q);
            $streams = app(StreamsIn::class);
            $ok = match ($action) {
                'publish' => $streams->mayPublish($m[1], is_string($q['token'] ?? null) ? $q['token'] : ''),
                'read' => $streams->mayPull($m[1], (string) $r->input('password')),
                default => false,
            };
            if ($ok) {
                return response()->noContent();
            }
        }

        return response()->json(['message' => 'refused'], 401);
    }

    /** Work row W-1119: a stream for a call arrives at the stream server now (docker/mediamtx/arrive.sh, every few seconds). */
    public function arrival(Request $r, StreamsIn $streams)
    {
        abort_unless(hash_equals($this->secret(), (string) $r->header('X-Broadcast-Secret')), 403);

        return response($streams->beat((string) $r->input('id')) ? 'go' : 'stop', 200, ['Content-Type' => 'text/plain']);
    }
}
