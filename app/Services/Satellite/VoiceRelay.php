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
 *   auto   the box decides from the host: the memory and the cores read from the host now, and
 *          whether the speech engine of this box is installed and answers (W-0550)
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
 *
 * Lane typed-relay: the same signed message, link and grant carry a typed question (op "typed") when
 * the satellite has no model for the person. See typed() for the fields that cross.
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
            throw new \InvalidArgumentException(__('Choose automatic, this box or the main box.'));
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

    /**
     * Where this box turns speech into text now: here or main. A full node uses its own speech engine, and with none
     * it asks the person's other box (order of 2026-12-30: every box of the home can speak and listen).
     */
    public static function effective(): string
    {
        if (! NodeKind::isSatellite()) {
            return match (self::choice()) {
                self::HERE => self::HERE,
                self::MAIN => self::otherBox() ? self::MAIN : self::HERE,
                default => ! self::engineHere() && self::otherBox() ? self::MAIN : self::HERE,
            };
        }
        $choice = self::choice();
        if ($choice !== self::AUTO) {
            return $choice;
        }
        $h = self::host();
        if (self::decide($h['memory_mb'], $h['cores']) !== self::HERE) {
            return self::MAIN;
        }

        // W-0550: the host could run the speech engines, but they must also be installed and answer
        // here. A helper box with the memory and no speech engine sends its speech to the main node.
        return self::engineHere() ? self::HERE : self::MAIN;
    }

    /** True when this box is linked to another box of the same person that may answer for it. */
    private static function otherBox(): bool
    {
        return OwnBox::ready() && rescue(fn () => DB::table('peer_links')->where('kind', 'person')->where('direction', 'outgoing')
            ->where('own_box', true)->where('status', 'active')->exists(), false, false);
    }

    /** Test seam: replaces the probe of the local speech engine. Returns true when it answers. */
    public static ?\Closure $engineProbe = null;

    /** Seconds one probe result of the local speech engine is kept. */
    private const ENGINE_PROBE_TTL = 300;

    /**
     * Does the speech to text engine of this box answer? A short connection to its port, kept for
     * a few minutes so a spoken turn does not wait on it each time. Both answers expire.
     */
    public static function engineHere(): bool
    {
        if (self::$engineProbe !== null) {
            return (bool) (self::$engineProbe)();
        }

        return self::answers('satellite.voice.engine_here', (string) config('assistant.voice.whisper_host'), (int) config('assistant.voice.whisper_port'));
    }

    /** The same look at the text to speech engine of this box. */
    public static function speechHere(): bool
    {
        return self::answers('satellite.voice.speech_here', (string) config('assistant.voice.piper_host'), (int) config('assistant.voice.piper_port'));
    }

    private static function answers(string $key, string $host, int $port): bool
    {
        if ($host === '' || $port < 1) {
            return false;
        }
        try {
            return (bool) \Illuminate\Support\Facades\Cache::remember($key, self::ENGINE_PROBE_TTL, function () use ($host, $port) {
                $s = @stream_socket_client('tcp://'.$host.':'.$port, $errno, $error, 1);
                if ($s === false) {
                    return 0;
                }
                fclose($s);

                return 1;
            });
        } catch (\Throwable) {
            return false;
        }
    }

    public static function sendsToMain(): bool
    {
        return self::effective() === self::MAIN;
    }

    /**
     * Lane typed-relay: may a typed question go to the main node? Yes, except when
     * the owner chose "this box" for the assistant. The automatic choice decides only where speech
     * is made into text, from the host's memory and cores. A typed question needs no speech engine,
     * so "auto" and "main" both let it go. AssistantService asks this only when no model of this box
     * answers the person.
     */
    public static function typedGoesToMain(): bool
    {
        return self::choice() !== self::HERE;
    }

    /** @return array<string, mixed> what the satellite page shows */
    public static function view(): array
    {
        $h = self::host();

        $auto = self::decide($h['memory_mb'], $h['cores']) === self::HERE && self::engineHere() ? self::HERE : self::MAIN;

        return ['choice' => self::choice(), 'effective' => self::effective(), 'auto_would' => $auto,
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
        $this->follow($by, $answer['screen'] ?? null);
        if (! isset($answer['screen'])) {
            CatchUp::soon($by);
        }
        unset($answer['state'], $answer['screen']);

        return $answer;
    }

    /** Asks the main node for the speech of a text, in the voice it names. Null when it did not give one. */
    public function speak(User $by, string $text, ?string $voice): ?string
    {
        $answer = $this->post($by, ['op' => 'speak', 'text' => $text] + ($voice !== null ? ['voice' => $voice] : []));
        $wav = is_array($answer) && is_string($answer['wav'] ?? null) ? base64_decode($answer['wav'], true) : false;

        return is_string($wav) && str_starts_with($wav, 'RIFF') ? $wav : null;
    }

    /**
     * Lane typed-relay: sends one typed question to the main node and returns its answer. Null when
     * there is no own-box link, or the main node did not answer in time, or it refused.
     *
     * Exactly these fields cross to the main node, and nothing else:
     *   link     the wire id of the own-box link (as for every relayed request)
     *   op       "typed"
     *   message  the words the person typed, at most 4000 characters
     *   history  the last lines of the conversation, each only {role: user|assistant, text}, at most
     *            config satellite.typed.history lines of 2000 characters each
     * No screen content, no picture, no file, no device id and no setting of this box goes with it.
     *
     * @param  list<array{role?: mixed, text?: mixed}>  $history
     * @return array{text: string, mode: string, tool: ?string, denied: ?string, answered_by: ?string, answered_model: ?string, result?: array<string, mixed>}|null
     */
    public function typed(User $by, string $message, array $history): ?array
    {
        $message = mb_substr(trim($message), 0, 4000);
        if ($message === '') {
            return null;
        }
        $keep = max(0, (int) config('satellite.typed.history', 12));
        $lines = [];
        foreach ($keep > 0 ? array_slice(array_values($history), -$keep) : [] as $h) {
            $role = is_array($h) ? ($h['role'] ?? null) : null;
            $text = is_array($h) && is_string($h['text'] ?? null) ? trim($h['text']) : '';
            if (in_array($role, ['user', 'assistant'], true) && $text !== '') {
                $lines[] = ['role' => $role, 'text' => mb_substr($text, 0, 2000)];
            }
        }
        $timeout = max(1, (int) config('satellite.typed.timeout_s', 30));
        $answer = $this->post($by, ['op' => 'typed', 'message' => $message, 'history' => $lines], $timeout);
        if (! is_array($answer) || ($answer['state'] ?? null) !== 'ok' || ! is_string($answer['text'] ?? null) || trim($answer['text']) === '') {
            return null;
        }
        $this->follow($by, $answer['screen'] ?? null);
        if (! isset($answer['screen'])) {
            CatchUp::soon($by);
        }
        $str = fn (string $k, int $max): ?string => is_string($answer[$k] ?? null) && $answer[$k] !== '' ? mb_substr($answer[$k], 0, $max) : null;

        return [
            'text' => mb_substr($answer['text'], 0, 8000),
            'mode' => preg_match('/^[a-z_]{1,16}$/', (string) ($answer['mode'] ?? '')) === 1 ? (string) $answer['mode'] : 'model',
            'tool' => $str('tool', 64),
            // A request that waits for a yes is decided on the main node. This box shows no card for it.
            'denied' => ($answer['denied'] ?? null) === 'approval-pending' ? 'approval-on-main' : $str('denied', 64),
            'answered_by' => in_array($answer['answered_by'] ?? null, \App\Services\Assistant\AssistantService::ANSWERED_BY, true) ? (string) $answer['answered_by'] : null,
            'answered_model' => $str('answered_model', 120),
        ] + (($made = \App\Services\Assistant\TurnResult::clean($answer['result'] ?? null, true)) !== null ? ['result' => $made] : []);
    }

    /** One signed message to the main node under the person's own-box link. Null when it was not answered. */
    private function post(User $by, array $body, ?int $timeout = null): ?array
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
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, ['link' => (string) $link->wire_id] + $body, $timeout);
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
        if (! is_string($wire) || ! Str::isUuid($wire) || ! in_array($op, ['turn', 'speak', 'typed'], true)) {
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

        return match ($op) {
            'speak' => $this->answerSpeak($body),
            'typed' => $this->withScreen($user, fn () => $this->answerTyped($user, $peer, $body)),
            default => $this->withScreen($user, fn () => $this->answerTurn($user, $body)),
        };
    }

    /** The answer with the screen command of the turn, which the box of the person follows. */
    private function withScreen(User $user, \Closure $turn): array
    {
        [$out, $act] = \App\Services\Assistant\VoiceCommands::forOtherBox($turn);
        if ($act !== null && $out[0] === 200) {
            $out[1]['screen'] = app(MainMedia::class)->screenAct((string) $user->id, $act);
        }

        return $out;
    }

    /** The screen command that came with an answer goes to the display of this box. It is checked: a known shape and a page of this box. */
    private function follow(User $by, mixed $act): void
    {
        if (! is_array($act) || ! is_string($act['act'] ?? null) || preg_match('/^[a-z_]{1,24}$/', $act['act']) !== 1
            || ! is_string($act['arg'] ?? null) || strlen($act['arg']) > 60000
            || ($act['act'] === 'nav' && preg_match('#^/(?![/\\\\])[^\s]*$#', $act['arg']) !== 1)) {
            return;
        }
        // The volume is the one of this box, where the person speaks. No screen has to be open for it.
        if ($act['act'] === \App\Services\Node\BoxVolume::ACT) {
            app(\App\Services\Node\BoxVolume::class)->change((string) $by->id, $act['arg']);

            return;
        }
        \App\Services\Assistant\VoiceCommands::sendToScreen((string) $by->id, $act['act'], $act['arg']);
    }

    /**
     * Lane typed-relay: a typed question from a satellite of the same person. It runs as that person
     * through AssistantService::reply, the same path a spoken relayed request ends in, so the same
     * tool rules and approval cards apply. It joins the person's one conversation here, as a spoken
     * relayed request does. Lane wj-typed-acts: the fixed commands run first, as for a typed turn on this
     * node (CommandTurn), and the record a command made goes back as "result". The spoken-only steps (a
     * spoken yes or no, the dictation modes) and the maintenance actions of the owner do not run for typed
     * words from another box.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function answerTyped(User $user, FederationPeer $peer, array $body): array
    {
        $message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
        if ($message === '' || mb_strlen($message) > 4000 || (isset($body['history']) && ! is_array($body['history']))) {
            return [422, ['state' => 'invalid']];
        }
        $history = [];
        $keep = max(0, (int) config('satellite.typed.history', 12));
        foreach ($keep > 0 ? array_slice(array_values((array) ($body['history'] ?? [])), -$keep) : [] as $h) {
            if (is_array($h) && in_array($h['role'] ?? null, ['user', 'assistant'], true) && is_string($h['text'] ?? null)) {
                $history[] = ['role' => $h['role'], 'text' => mb_substr($h['text'], 0, 2000)];
            }
        }
        $uid = (string) $user->id;
        $assistant = app(AssistantService::class);
        $one = app(\App\Services\Assistant\OneConversation::class);
        try {
            if ($one->ready()) {
                // The thread on this node is the history, as for a spoken relayed request.
                $device = $one->device(null, null, 'box:'.mb_substr((string) $peer->server_id, 0, 59));
                $reply = $one->turn($assistant, $uid, $message, 'typed', $device, ['commands' => true]);
            } else {
                $reply = $assistant->reply($uid, $message, $history, ['channel' => 'typed', 'commands' => true]);
            }
        } catch (\Throwable $e) {
            report($e);

            return [503, ['state' => 'server_error']];
        }
        // An approval card stays on this node: the person decides it here. Its id is not sent back.
        // Lane wi-voice-state-card: the record the turn made goes back, so the asking box shows its card.
        $out = array_intersect_key($reply, array_flip(['text', 'mode', 'tool', 'denied', 'answered_by', 'answered_model', 'result']));

        return [200, ['state' => 'ok'] + $out];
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
