<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * W-0551 - after the assistant asks for approval in a room, the next spoken yes or no is taken
 * without the wake word.
 *
 * The window belongs to one approval request, one voice key and one listening session of the
 * room loop. It opens when the spoken answer that asks for approval is sent. It lasts as long as
 * that answer takes to say, plus a few seconds from the settings. Only a plain yes or no inside
 * the window counts. Words from another session, another key, or after the window end are not
 * an answer. One answer closes the window. A high risk request is approved by voice only after its
 * read-back, by a clear yes (SpokenConfirmation).
 * The window is held in the cache only. Nothing about it is stored.
 */
class ApprovalWindow
{
    /** The plain words that approve, and the plain words that reject, in the language of the person (CommandWords). */
    private const YES = 'approve_window_yes';

    private const NO = 'approve_window_no';

    /** Work row W-0917: true for a plain spoken yes, false for a plain no, null for any other words. */
    public static function yesNo(string $text): ?bool
    {
        $t = self::heard($text);
        $lex = CommandWords::current();

        return $lex->is(self::YES, $t) ? true : ($lex->is(self::NO, $t) ? false : null);
    }

    /** The words in lower case, letters of any language and single spaces only. */
    private static function heard(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M} ]+/u', '', mb_strtolower(str_replace(["'", '’', 'ʼ'], '', $text)))));
    }

    /** The seconds a person has to answer after the question ends. From the settings, kept between 3 and 30. */
    public function seconds(): int
    {
        return max(3, min(30, (int) config('assistant.voice.approval_window_s', 8)));
    }

    /**
     * Opens the window for one approval request. Returns the seconds the loop listens after it
     * has said the question, or 0 when no window opens (the loop sent no session).
     */
    public function open(string $userId, string $session, string $keyId, string $approvalId, string $speech): int
    {
        if ($session === '' || $approvalId === '') {
            return 0;
        }
        $answer = $this->seconds();
        // Two words a second, plus four seconds to make the speech and for the room to fall quiet after it.
        $saying = (int) ceil(OwnSpeech::count($speech) / 2) + 4;
        Cache::put(self::key($userId), [
            'session' => $session, 'key' => $keyId, 'approval' => $approvalId,
            'until' => now()->getTimestamp() + $saying + $answer,
        ], $saying + $answer + 5);

        return $answer;
    }

    /** True while a window is open for this person, session and key. */
    public function isOpen(string $userId, string $session, string $keyId): bool
    {
        return $this->current($userId, $session, $keyId) !== null;
    }

    /**
     * Takes a spoken yes or no inside the window. Returns what to say back and the tool that ran,
     * or null when the words are not an answer inside an open window of this session and key.
     *
     * @return array{said: string, tool: ?string}|null
     */
    public function answer(string $userId, string $session, string $keyId, string $text): ?array
    {
        $w = $this->current($userId, $session, $keyId);
        if ($w === null) {
            return null;
        }
        $t = self::heard($text);
        $yes = self::yesNo($text);
        if ($yes === null) {
            return null;
        }
        // Lane sec-injection (W-0657): a yes that repeats words the assistant is still saying is its own voice. It is not an answer.
        // The window stays open, so the person's own yes after the answer still counts.
        if ($yes && OwnSpeech::echoes($userId, $t)) {
            return null;
        }
        Cache::forget(self::key($userId));
        $a = DB::table('assistant_approvals')->where('id', $w['approval'])->where('user_id', $userId)->first();
        if (! $a || $a->status !== 'pending' || now()->greaterThan($a->expires_at)) {
            return ['said' => __('That request is no longer waiting.'), 'tool' => null];
        }
        // Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a high risk request is confirmed by voice
        // only after its read-back through this key, and only by a clear yes of the closed list (SpokenConfirmation).
        $confirm = app(SpokenConfirmation::class);
        if ($yes && $a->risk === 'high') {
            if (! $confirm->covers($a) || ! $confirm->wasRead($userId, (string) $a->id, $keyId)) {
                return ['said' => __(SpokenConfirmation::NOT_READ), 'tool' => null];
            }
            if (! SpokenConfirmation::clearYes($t)) {
                return ['said' => __(SpokenConfirmation::UNCLEAR), 'tool' => null];
            }
        }
        if ($a->risk === 'high') {
            $confirm->forget($userId);
        }
        if (! app(Approvals::class)->decide($userId, (string) $a->id, $yes, 'voice')) {
            return ['said' => __('That request is no longer waiting.'), 'tool' => null];
        }
        if (! $yes) {
            return ['said' => __('Rejected.'), 'tool' => null];
        }
        // The request just approved may stand for an assistant tool. It runs now, after its access check.
        $ran = $a->tool ? app(AssistantService::class)->runApproved($userId, (string) $a->id) : null;

        return ['said' => $ran !== null ? __('Approved.').' '.$ran : __('Approved.'), 'tool' => $ran !== null ? (string) $a->tool : null];
    }

    /** @return array{session: string, key: string, approval: string, until: int}|null */
    private function current(string $userId, string $session, string $keyId): ?array
    {
        $w = Cache::get(self::key($userId));
        if (! is_array($w) || $session === '' || ! hash_equals((string) $w['session'], $session) || (string) $w['key'] !== $keyId) {
            return null;
        }

        return now()->getTimestamp() <= (int) $w['until'] ? $w : null;
    }

    private static function key(string $userId): string
    {
        return 'vlp:window:'.$userId;
    }
}
