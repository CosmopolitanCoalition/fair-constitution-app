<?php

namespace App\Services\Satellite;

use App\Http\Controllers\Personal\Api\VoiceAssistantApiController;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\SatelliteVoice;
use App\Services\Assistant\Voice\VoiceFailures;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Support\HostCapacity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane satellite-node (W-0726, ruling travel-box-shape 2026-12-14): where a satellite node turns
 * speech into text, and the relay of the speech to the main node.
 *
 * One setting, instance_settings.satellite_voice:
 *   auto   the box decides from the host: the memory and the cores read from the host now
 *   here   the speech engines of this box make the text and the speech
 *   main   the box sends the speech to the person's main node
 * A full node always processes speech itself.
 *
 * The relay goes over the signed peer channel to the main node, under the person's own-box link
 * and the grant "assistant_memory: call" that the approval of the own box wrote. The main node
 * turns the audio into text, answers through the same voice path as a room box of its own, and
 * names the voice of the brain that holds the conversation. When the satellite then asks for the
 * speech of the answer, it sends that voice name, and the main node speaks with it. The audio is
 * held in memory for one request on both nodes and kept nowhere.
 */
class VoiceRelay
{
    public const WIRE_PATH = '/api/federation/voice-relay';

    public const AUTO = 'auto';

    public const HERE = 'here';

    public const MAIN = 'main';

    public const CHOICES = [self::AUTO, self::HERE, self::MAIN];

    /** A voice name the speech engine may take: letters, digits, dot, dash and underscore. */
    public const VOICE_NAME = '/^[A-Za-z0-9_.\-]{1,120}\z/';

    public function __construct(private readonly FederationClient $client) {}

    // ── The setting ──────────────────────────────────────────────────────────────────────────

    public static function available(): bool
    {
        try {
            return Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'satellite_voice');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The saved choice: auto, here or main. Auto when nothing is saved. */
    public static function choice(): string
    {
        if (! self::available()) {
            return self::AUTO;
        }
        $v = DB::table('instance_settings')->whereNull('deleted_at')->value('satellite_voice');

        return in_array($v, self::CHOICES, true) ? (string) $v : self::AUTO;
    }

    public static function save(string $choice): void
    {
        if (! in_array($choice, self::CHOICES, true) || ! self::available()) {
            throw new \InvalidArgumentException('Choose automatic, this box or the main node.');
        }
        \App\Models\InstanceSettings::current();
        DB::table('instance_settings')->whereNull('deleted_at')->update(['satellite_voice' => $choice, 'updated_at' => now()]);
    }

    /**
     * The automatic choice for a host with this memory and these cores: here when the share of the
     * memory given to the speech engines holds their appetite and the cores are enough, else main.
     */
    public static function decide(int $memoryMb, int $cores): string
    {
        $c = (array) config('satellite.voice', []);
        $share = min(1.0, max(0.05, (float) ($c['memory_share'] ?? 0.25)));
        $appetite = max(1, (int) ($c['appetite_mb'] ?? 1000));
        $minCores = max(1, (int) ($c['min_cores'] ?? 4));

        return ($memoryMb * $share) >= $appetite && $cores >= $minCores ? self::HERE : self::MAIN;
    }

    /** @return array{memory_mb: int, cores: int} the numbers of this host */
    public static function host(): array
    {
        return ['memory_mb' => (int) round(HostCapacity::hostMemoryGb() * 1024), 'cores' => HostCapacity::cpuCores()];
    }

    /** Where this box turns speech into text now: here or main. A full node is always here. */
    public static function effective(): string
    {
        if (! NodeKind::isSatellite()) {
            return self::HERE;
        }
        $choice = self::choice();
        if ($choice !== self::AUTO) {
            return $choice;
        }
        $h = self::host();

        return self::decide($h['memory_mb'], $h['cores']);
    }

    public static function sendsToMain(): bool
    {
        return self::effective() === self::MAIN;
    }

    /** @return array<string, mixed> what the satellite page shows */
    public static function view(): array
    {
        $h = self::host();

        return ['choice' => self::choice(), 'effective' => self::effective(), 'auto_would' => self::decide($h['memory_mb'], $h['cores']),
            'host' => $h, 'available' => self::available()];
    }

    // ── The satellite sends ──────────────────────────────────────────────────────────────────

    /**
     * Sends one spoken request to the main node and returns its answer, in the shape the voice
     * satellite reads. When the main node cannot be reached the answer is the "node down" failure.
     *
     * @param  array{pcm: string, rate: int}  $audio
     * @param  array<string, mixed>  $extra  session, tz, history, wakeless
     * @return array<string, mixed>
     */
    public function turn(User $by, array $audio, array $extra): array
    {
        $body = ['op' => 'turn', 'rate' => (int) $audio['rate'], 'audio' => base64_encode((string) $audio['pcm'])]
            + array_intersect_key($extra, array_flip(['session', 'tz', 'history', 'wakeless']));
        $answer = $this->post($by, $body);
        if (! is_array($answer) || ! is_string($answer['mode'] ?? null)) {
            $said = VoiceFailures::sentence('node_down');

            return ['mode' => 'error', 'text' => $said, 'speech' => $said, 'heard' => '', 'follow' => false,
                'fault' => 'node_down', 'fault_text' => $said, 'approval_window' => 0];
        }
        unset($answer['state']);

        return $answer;
    }

    /** Asks the main node for the speech of a text, in the voice it names. Null when it did not give one. */
    public function speak(User $by, string $text, ?string $voice): ?string
    {
        $answer = $this->post($by, ['op' => 'speak', 'text' => $text] + ($voice !== null ? ['voice' => $voice] : []));
        $wav = is_array($answer) && is_string($answer['wav'] ?? null) ? base64_decode($answer['wav'], true) : false;

        return is_string($wav) && str_starts_with($wav, 'RIFF') ? $wav : null;
    }

    /** One signed message to the main node under the person's own-box link. Null when it was not answered. */
    private function post(User $by, array $body): ?array
    {
        $link = app(OwnBox::class)->mainLink($by);
        if ($link === null) {
            return null;
        }
        $peer = FederationPeer::query()->where('server_id', $link->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return null;
        }
        try {
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, ['link' => (string) $link->wire_id] + $body);
        } catch (\Throwable) {
            return null;
        }
        $json = $response->json();

        return $response->successful() && is_array($json) ? $json : null;
    }

    // ── The main node answers ────────────────────────────────────────────────────────────────

    /**
     * One signed message from a box of the same person. The link must be an own-box link to this
     * node, and the person here must have let that box call the assistant. Returns [status, answer].
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! OwnBox::ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = $body['link'] ?? null;
        $op = $body['op'] ?? null;
        if (! is_string($wire) || ! Str::isUuid($wire) || ! in_array($op, ['turn', 'speak'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $link = DB::table('peer_links')->where('wire_id', strtolower($wire))->where('peer_server_id', (string) $peer->server_id)->first();
        if ($link === null || $link->status !== 'active' || $link->direction !== 'incoming' || $link->target_id === null) {
            return [403, ['state' => 'no_link']];
        }
        if (! OwnBox::isOwnBox($link)) {
            return [403, ['state' => 'not_own_box']];
        }
        $owner = (string) $link->target_id;
        $grantee = ConsentLedger::party('person', null, (string) $peer->server_id);
        if (! app(ConsentLedger::class)->allowed($grantee, 'assistant_memory', 'call', ConsentLedger::person($owner))) {
            return [403, ['state' => 'not_covered']];
        }
        $user = User::query()->find($owner);
        if ($user === null) {
            return [403, ['state' => 'no_link']];
        }

        return $op === 'speak' ? $this->answerSpeak($body) : $this->answerTurn($user, $body);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function answerSpeak(array $body): array
    {
        $sat = app(SatelliteVoice::class);
        $b = $sat->bounds();
        $text = is_string($body['text'] ?? null) ? trim($body['text']) : '';
        $voice = $body['voice'] ?? null;
        if ($text === '' || mb_strlen($text) > $b['speak_max_chars'] || ($voice !== null && (! is_string($voice) || preg_match(self::VOICE_NAME, $voice) !== 1))) {
            return [422, ['state' => 'invalid']];
        }
        try {
            $wav = $sat->speak($text, $voice);
        } catch (\Throwable $e) {
            report($e);

            return [503, ['state' => 'tts_down', 'message' => VoiceFailures::sentence('tts_down')]];
        }
        if (strlen($wav) > $b['reply_max_bytes']) {
            return [413, ['state' => 'too_large']];
        }

        return [200, ['state' => 'ok', 'wav' => base64_encode($wav)]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function answerTurn(User $user, array $body): array
    {
        $sat = app(SatelliteVoice::class);
        $b = $sat->bounds();
        $rate = (int) ($body['rate'] ?? 0);
        $pcm = is_string($body['audio'] ?? null) ? base64_decode($body['audio'], true) : false;
        if (! in_array($rate, $b['rates'], true) || ! is_string($pcm) || $pcm === '' || strlen($pcm) % 2 !== 0 || strlen($pcm) > $b['max_seconds'] * $rate * 2) {
            return [422, ['state' => 'invalid']];
        }
        try {
            $heard = mb_substr($sat->transcribe($pcm, $rate), 0, 2000);
        } catch (\Throwable $e) {
            report($e);
            $said = VoiceFailures::sentence('stt_down');

            return [200, ['state' => 'ok', 'mode' => 'error', 'text' => $said, 'speech' => $said, 'heard' => '', 'follow' => false,
                'fault' => 'stt_down', 'fault_text' => $said, 'approval_window' => 0]];
        } finally {
            // The audio is dropped as soon as it is text.
            unset($pcm);
        }
        if ($heard === '') {
            return [200, ['state' => 'ok', 'mode' => 'ignored', 'text' => '', 'speech' => '', 'heard' => '', 'follow' => false, 'approval_window' => 0]];
        }
        // The same voice path as a room box of this node, as the person, with no device key of this node.
        $history = is_array($body['history'] ?? null) ? array_slice(array_values($body['history']), -20) : null;
        $sub = Request::create('/api/v1/assistant/voice', 'POST', array_filter([
            'message' => $heard, 'tz' => is_string($body['tz'] ?? null) ? mb_substr($body['tz'], 0, 64) : null, 'history' => $history,
            'session' => is_string($body['session'] ?? null) && preg_match('/^[A-Za-z0-9\-]{1,64}$/', $body['session']) === 1 ? $body['session'] : null,
            'wakeless' => ! empty($body['wakeless']) ? true : null,
        ], fn ($v) => $v !== null));
        $sub->headers->set('Accept', 'application/json');
        $sub->setUserResolver(fn () => $user);
        $sub->attributes->set('api_key_id', '');
        try {
            $reply = app(VoiceAssistantApiController::class)->turn($sub, app(AssistantService::class), app(Approvals::class));
            $out = $reply->getData(true);
        } catch (\Throwable $e) {
            report($e);
            $said = VoiceFailures::sentence('server_error');

            return [200, ['state' => 'ok', 'mode' => 'error', 'text' => $said, 'speech' => $said, 'heard' => $heard, 'follow' => false,
                'fault' => 'server_error', 'fault_text' => $said, 'approval_window' => 0]];
        }

        return [200, ['state' => 'ok'] + (is_array($out) ? $out : []) + ['heard' => $heard]];
    }
}
