<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Approval requests and the live voice state shown on the owner's screen.
 * A key can ask. Only the owner's signed-in screen or the room voice decides.
 */
class Approvals
{
    /**
     * Work row W-1080: the request was approved with a passkey whose device checked the person
     * (user verification). The act it runs is recorded at the level biometric (ConfirmedBy).
     */
    public const VIA_BIOMETRIC = 'bio';

    /** Work row W-0916: the words of the phone signal for a card that names no tool, by the kind of the card. */
    public const KIND_NAMES = ['page' => 'a control of a page', 'admin' => 'a maintenance action', 'routine' => 'a routine',
        'ballot' => 'a ballot', 'flow' => 'a guided step', 'tool' => 'an assistant tool', 'tool_draft' => 'a new assistant tool', 'action' => 'an action'];

    /**
     * Files a card. $d: kind, title, detail, risk, minutes, and tool (the catalog tool the card runs, when the
     * caller knows it). Work row W-0916: a new card raises one P2 signal to the person. The signal names the tool
     * and never the words of the card, so a ballot choice never reaches it. The phone notice opens the assistant
     * drawer on the card.
     */
    public function create(string $uid, array $d, ?string $keyId = null): object
    {
        $id = (string) Str::uuid();
        $tool = is_string($d['tool'] ?? null) && $d['tool'] !== '' ? mb_substr($d['tool'], 0, 60) : null;
        DB::table('assistant_approvals')->insert([
            'id' => $id, 'user_id' => $uid, 'api_key_id' => $keyId, 'kind' => $d['kind'] ?? 'action',
            'title' => $d['title'], 'detail' => $d['detail'] ?? null, 'risk' => $d['risk'] ?? 'normal',
            'expires_at' => now()->addMinutes((int) ($d['minutes'] ?? 30)), 'created_at' => now(), 'updated_at' => now(),
        ] + ($tool !== null && self::toolColumn() ? ['tool' => $tool] : []));
        rescue(fn () => $this->tell($uid, $id, (string) ($d['kind'] ?? 'action'), $tool), null, false);

        return DB::table('assistant_approvals')->find($id);
    }

    /** Work row W-0916: the one signal of a new card. P2: a banner, one spoken line and the phone. */
    private function tell(string $uid, string $id, string $kind, ?string $tool): void
    {
        $name = fn () => $tool !== null ? (string) (ToolCatalog::find($tool)['name'] ?? $tool) : __(self::KIND_NAMES[$kind] ?? self::KIND_NAMES['action']);
        app(\App\Services\Notifier\Notifier::class)->toPerson($uid, 'assistant', 2, fn () => __('A request waits for your approval'),
            fn () => __('Tool: :tool. Open the assistant to approve or reject it.', ['tool' => $name()]), 'approval:'.$id,
            // The card waits on the phone too: the person's own P2 channels, and the phone. Quiet hours still apply.
            ['open' => self::cardPath($id), 'channels' => array_values(array_unique([...app(\App\Services\Notifier\NotifierSettings::class)->channels($uid, 2), 'push']))]);
    }

    /** Work row W-0916: the address that opens the assistant drawer on one card, on any page of the shell. */
    public static function cardPath(string $id): string
    {
        return '/workspace?assistant_card='.$id;
    }

    /** @var array<string, bool> */
    private static array $toolColumn = [];

    /** True when the cards carry their tool. Only a yes is kept for the process; a no is read again. */
    private static function toolColumn(): bool
    {
        $c = DB::getDefaultConnection();

        return (self::$toolColumn[$c] ?? false) ?: (self::$toolColumn[$c] = \Illuminate\Support\Facades\Schema::hasColumn('assistant_approvals', 'tool'));
    }

    public function find(string $uid, string $id): ?object
    {
        $a = DB::table('assistant_approvals')->where('id', $id)->where('user_id', $uid)->first();
        if ($a && $a->status === 'pending' && now()->greaterThan($a->expires_at)) {
            $a->status = 'expired';
        }

        return $a;
    }

    /** The waiting requests, oldest first. The request the assistant asked about a moment ago comes before them. */
    public function pending(string $uid): \Illuminate\Support\Collection
    {
        $asked = Cache::get('approvals:asked:'.$uid);

        return DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'pending')->where('expires_at', '>', now())
            ->when(is_string($asked), fn ($q) => $q->orderByRaw('case when id = ? then 0 else 1 end', [$asked]))
            ->orderBy('created_at')->limit(20)->get(['id', 'kind', 'title', 'detail', 'risk', 'expires_at']);
    }

    /**
     * The assistant has just said "say approve or reject" about this request. For two minutes a spoken yes or no
     * and the card on the screen mean this one, and not an older request that also waits (seen on Voyager, 2026-12-23).
     */
    public function asked(string $uid, string $id): void
    {
        Cache::put('approvals:asked:'.$uid, $id, 120);
    }

    /** True when this call decided it. A request that is expired or already decided stays as it is. */
    public function decide(string $uid, string $id, bool $approve, string $via): bool
    {
        $decided = DB::table('assistant_approvals')->where('id', $id)->where('user_id', $uid)->where('status', 'pending')->where('expires_at', '>', now())
            ->update(['status' => $approve ? 'approved' : 'rejected', 'decided_via' => $via, 'decided_at' => now(), 'updated_at' => now()]) === 1;
        // W-0602: a ballot card that is decided here, or is past its time, loses its sealed choices at once.
        // A yes given here casts nothing: a ballot is approved only on its own card, which shows every choice.
        BallotSeal::destroyDecided($uid, $id);
        if ($decided) {
            $this->routineGoesOn($uid, $id);
        }

        return $decided;
    }

    /**
     * Work row W-0601: a card of a routine step was decided, on a screen or by voice. The run that
     * waits for it goes on when this request ends, not at the next minute of the clock. By then the
     * caller has run the approved tool, so the run reads its answer and the tool runs once.
     * The clock still looks each minute, so a run this call misses is not lost.
     */
    private function routineGoesOn(string $uid, string $id): void
    {
        try {
            if (DB::table('assistant_approvals')->where('id', $id)->where('user_id', $uid)->value('kind') !== 'routine') {
                return;
            }
            \Illuminate\Support\defer(function () use ($uid) {
                rescue(fn () => app(\App\Services\Routines\Routines::class)->resumeWaiting($uid), null, false);
            })->always();
        } catch (\Throwable) {
            // The clock goes on with the run within a minute.
        }
    }

    /**
     * What the room voice loop is doing. Held for two minutes in the cache, never stored.
     * Lane wi-voice-state-card: $screen is what the screen reads (Voice\VoiceBox::ofScreen). A screen
     * bound to a box shows the loop of its own box. Null shows the newest loop of the person.
     */
    public function presence(string $uid, ?string $screen = null): array
    {
        $p = null;
        foreach (Voice\VoiceBox::readKeys('jarvis:presence', $uid, $screen) as $key) {
            if (is_array($p = Cache::get($key))) {
                break;
            }
        }
        $p = is_array($p) ? $p : ['state' => 'idle', 'heard' => '', 'reply' => '', 'at' => 0];
        $p['age'] = max(0, time() - (int) $p['at']);

        return $p;
    }

    /** @param  array{box: ?string, bound: bool}|null  $box  the box of the loop (Voice\VoiceBox::ofKey); null writes the person's entry only */
    public function setPresence(string $uid, string $state, ?string $heard, ?string $reply, ?array $box = null): void
    {
        $keys = Voice\VoiceBox::writeKeys('jarvis:presence', $uid, $box ?? ['box' => null, 'bound' => true]);
        $old = Cache::get($keys[0]) ?? [];
        // W-0602: words that state a ballot choice are not held, even for the two minutes of this state.
        if ($heard !== null && TurnRedactor::isBallot($heard)) {
            $heard = __(TurnRedactor::BALLOT);
        }
        $fresh = $state === 'listening' && ($old['state'] ?? '') !== 'listening';
        $entry = [
            'state' => $state,
            'heard' => $heard ?? ($fresh ? '' : ($old['heard'] ?? '')),
            'reply' => $reply ?? ($fresh ? '' : ($old['reply'] ?? '')),
            'at' => time(),
        ];
        foreach ($keys as $key) {
            Cache::put($key, $entry, 120);
        }
    }

    /**
     * A spoken yes, no or option number. Returns the words to say back, or null when
     * what was said is not an answer to anything waiting.
     */
    public function spoken(string $uid, string $text, string $keyId = ''): ?string
    {
        $t = trim((string) preg_replace('/[^a-z0-9 ]+/', '', strtolower($text)));
        $a = $this->pending($uid)->first();
        if ($a) {
            // Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a high risk request is confirmed by voice
            // after its read-back (Voice\SpokenConfirmation). A clear yes after the read-back is an answer to it too.
            $confirm = app(Voice\SpokenConfirmation::class);
            $read = $a->risk === 'high' && $confirm->wasRead($uid, (string) $a->id, $keyId);
            if (preg_match('/^(yes )?(i )?(approve|approved|approve it|approve that|allow it|authorize)$/', $t) || ($read && Voice\SpokenConfirmation::clearYes($t))) {
                // Lane sec-injection (W-0657): words the assistant is still saying are its own voice. They decide nothing.
                if (Voice\OwnSpeech::echoes($uid, $t)) {
                    return __('I heard my own voice, so nothing was decided. Answer again when I have finished speaking.');
                }
                if ($a->risk === 'high') {
                    $full = DB::table('assistant_approvals')->where('id', $a->id)->where('user_id', $uid)->first();
                    if ($full === null || ! $confirm->covers($full)) {
                        return __(Voice\SpokenConfirmation::NOT_READ);
                    }
                    if (! $read) {
                        // Nothing was read back through this box yet: the request is read back now, and the yes is asked for.
                        return $confirm->readBack($uid, $full, $keyId);
                    }
                    if (! Voice\SpokenConfirmation::clearYes($t)) {
                        return __(Voice\SpokenConfirmation::UNCLEAR);
                    }
                    $confirm->forget($uid);
                }
                $this->decide($uid, $a->id, true, 'voice');

                return __('Approved.');
            }
            if (preg_match('/^(no )?(reject|rejected|reject it|reject that|deny|deny it|decline)$/', $t) || ($read && $t === 'no')) {
                $confirm->forget($uid);
                $this->decide($uid, $a->id, false, 'voice');

                return __('Rejected.');
            }
        }
        if (preg_match('/^(?:option|answer|number) (one|two|to|three|four|five|six|[1-6])$/', $t, $m)) {
            $q = DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')
                ->where('created_at', '>', now()->subMinutes(Cache::has('jarvis:ask:'.$uid) ? 525600 : 30))->orderByDesc('created_at')->first();
            $n = ['one' => 1, 'two' => 2, 'to' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6][$m[1]] ?? (int) $m[1];
            $options = $q ? (json_decode($q->options ?? 'null', true) ?: []) : [];
            if (! isset($options[$n - 1])) {
                return null;
            }
            $this->answer($uid, $q, $options[$n - 1]);

            return __('Answered: :answer.', ['answer' => $options[$n - 1]]);
        }

        return null;
    }

    /** Records an answer and files it as a Decisions note. */
    public function answer(string $uid, object $q, string $answer): void
    {
        DB::transaction(function () use ($uid, $q, $answer) {
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'answered', 'answer' => $answer, 'answered_at' => now(), 'updated_at' => now()]);
            DB::table('personal_notes')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $uid, 'section' => 'decision', 'title' => Str::limit($q->question, 200, ''),
                'body' => $answer, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        // A Decisions note was filed. The person's open note screens load their list again (W-0590).
        app(\App\Services\Personal\ChangeFeed::class)->record($uid, 'note', null, 'synced');
    }
}
