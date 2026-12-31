<?php

namespace App\Services\Satellite;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\FirstStart\OwnerAccount;
use App\Services\Flows\FlowSpeech;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One box of the home speaks for another (order of 2026-12-30: every box of the home can speak). A box with no speech
 * service, or one whose service does not answer, sends the line of the screen to another box of the same person and
 * plays the sound that comes back.
 *
 *   asking     the boxes of the person here (an active own-box link). In the first start, while this box has no account,
 *              the trusted boxes it joined. The line is a text of the interface or an answer on the screen.
 *   answering  only a box that the owner here called their own (OwnPerson) or that holds an active own-box link.
 *              The own speech service makes the sound. Nothing is kept on either box.
 */
class HomeSpeech
{
    public const PATH = '/api/federation/speech';

    private const SECONDS = 25;

    private const LAST = 'home-speech:answered-by';

    public function __construct(private readonly FederationClient $client) {}

    /** True when another box answered the last line, so it is asked before the missing service of this box. */
    public function first(): bool
    {
        return rescue(fn () => Cache::has(self::LAST), false, false) && ! VoiceRelay::speechHere();
    }

    public function ask(string $text, ?string $lang): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $last = rescue(fn () => Cache::get(self::LAST), null, false);
        $peers = $this->boxes()->sortBy(fn ($p) => (string) $p->server_id === $last ? 0 : 1);
        foreach ($peers as $peer) {
            try {
                $answer = $this->client->post((string) $peer->url, self::PATH, ['text' => $text, 'lang' => (string) $lang], self::SECONDS);
                $wav = $answer->successful() ? base64_decode((string) ($answer->json('wav') ?? ''), true) : false;
            } catch (\Throwable) {
                continue;
            }
            if (is_string($wav) && str_starts_with($wav, 'RIFF')) {
                rescue(fn () => Cache::put(self::LAST, (string) $peer->server_id, 600), null, false);

                return $wav;
            }
        }
        rescue(fn () => Cache::forget(self::LAST), null, false);

        return null;
    }

    /** The sound for another box of the home, or null when that box may not ask or this one cannot speak. */
    public function serve(string $serverId, string $text, ?string $lang): ?string
    {
        if (! $this->ownBox($serverId)) {
            return null;
        }

        return rescue(fn () => app(FlowSpeech::class)->here($text, false, null, $lang !== '' ? $lang : null), null, false);
    }

    private function ownBox(string $serverId): bool
    {
        $id = strtolower($serverId);

        return rescue(fn () => (OwnBox::ready() && DB::table('peer_links')->where('peer_server_id', $id)->where('own_box', true)->where('status', 'active')->exists())
            || (OwnPerson::ready() && DB::table('node_connections')->where('peer_server_id', $id)->where('status', 'approved')->whereNotNull('own_user_id')->exists()), false, false);
    }

    /** @return \Illuminate\Support\Collection<int, FederationPeer> */
    private function boxes(): \Illuminate\Support\Collection
    {
        return rescue(function () {
            if (! Schema::hasTable('federation_peers')) {
                return collect();
            }
            $q = FederationPeer::query()->whereNotNull('url')->whereNotNull('public_key');
            if (! OwnerAccount::open()) {
                $q->whereIn('server_id', OwnBox::ready() ? DB::table('peer_links')->where('own_box', true)->where('status', 'active')->pluck('peer_server_id') : []);
            }

            return $q->orderBy('created_at')->limit(20)->get()->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '')->take(4)->values();
        }, collect(), false);
    }
}
