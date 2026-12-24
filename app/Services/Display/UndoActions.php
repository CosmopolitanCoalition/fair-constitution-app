<?php

namespace App\Services\Display;

use App\Services\Assistant\VoiceCommands;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane layouts-undo (W-0735) - "undo that".
 *
 * Every device, media and mode action records, at the moment it runs, the state it replaced and
 * the words that set that state back. Undo says those words through the same spoken command path,
 * so the same permission checks run again. An action with no recorded prior state, or one that
 * cannot be taken back (a message sent, a post, a purchase), is kept too, and undo says plainly
 * that it cannot be undone. Undo works only within a time window, which is a setting.
 *
 * Undo reads the last action of the person who asks, on the display they ask from. One person
 * never undoes another person's action.
 */
class UndoActions
{
    public const KINDS = ['device', 'media', 'mode', 'message'];

    /** True while undo says the words that set a state back. Nothing said then is recorded again. */
    private static bool $replaying = false;

    /** @var bool|null whether the table exists, read once for each instance */
    private ?bool $ready = null;

    public function ready(): bool
    {
        return $this->ready ??= (bool) rescue(fn () => Schema::hasTable('display_undo_actions'), false, false);
    }

    public static function replaying(): bool
    {
        return self::$replaying;
    }

    /** Seconds after an action that undo still works. */
    public static function window(): int
    {
        return max(5, (int) config('display.undo_seconds', 120));
    }

    /** The window in plain words: "2 minutes" or "45 seconds". */
    public static function windowWords(): string
    {
        $s = self::window();
        if ($s >= 60 && $s % 60 === 0) {
            $m = intdiv($s, 60);

            return trans_choice('{1} :count minute|[2,*] :count minutes', $m, ['count' => $m]);
        }

        return trans_choice('{1} :count second|[2,*] :count seconds', $s, ['count' => $s]);
    }

    /**
     * Keeps one action. $prior is the state it replaced, or null when it was not read. $inverse is
     * the words that set the prior state back, or null when the action cannot be undone.
     *
     * @param  array<string, mixed>|null  $prior
     */
    public function record(string $userId, string $displayKey, string $kind, string $words, ?array $prior, ?string $inverse): void
    {
        if (self::$replaying || ! $this->ready() || $userId === '') {
            return;
        }
        $kind = in_array($kind, self::KINDS, true) ? $kind : 'device';
        $reversible = $kind !== 'message' && $prior !== null && $inverse !== null && $inverse !== '';
        DB::table('display_undo_actions')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'display_key' => mb_substr($displayKey, 0, 64), 'kind' => $kind,
            'words' => mb_substr($words, 0, 200), 'prior' => $prior === null ? null : json_encode($prior),
            'inverse' => $reversible ? mb_substr((string) $inverse, 0, 200) : null, 'reversible' => $reversible,
            'done_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Rows older than many windows are of no use. The delete reads the person's own rows on this display by its index.
        DB::table('display_undo_actions')->where('user_id', $userId)->where('display_key', $displayKey)
            ->where('done_at', '<', now()->subSeconds(max(86400, self::window() * 10)))->delete();
    }

    /**
     * Undoes the last action of this person on this display. Returns the sentence to say.
     */
    public function undo(string $userId, string $displayKey): string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before it can undo actions.');
        }
        $mine = DB::table('display_undo_actions')->where('user_id', $userId)->where('display_key', $displayKey)
            ->whereNull('undone_at')->orderByDesc('done_at')->limit(1)->first();
        if ($mine === null) {
            // A shared display: the last action there may be someone else's. It is not undone for them.
            $other = $displayKey === 'own' ? null : DB::table('display_undo_actions')->where('display_key', $displayKey)
                ->whereNull('undone_at')->where('done_at', '>=', now()->subSeconds(self::window()))->orderByDesc('done_at')->limit(1)->first();

            return $other !== null && (string) $other->user_id !== $userId
                ? __('That was done by another person. Only they can undo it.')
                : __('There is nothing to undo.');
        }
        if (Carbon::parse((string) $mine->done_at)->lt(now()->subSeconds(self::window()))) {
            return __('It is too late to undo that. Undo works for :value after an action.', ['value' => self::windowWords()]);
        }
        if ((string) $mine->kind === 'message') {
            return __('I cannot undo that. A message, a post or a purchase cannot be taken back.');
        }
        if (! $mine->reversible || ! $mine->inverse) {
            return __('I cannot undo that. I did not read what it changed, so I do not know how to set it back.');
        }
        // The row is marked first, so the words said below are not recorded as a new action.
        DB::table('display_undo_actions')->where('id', $mine->id)->update(['undone_at' => now(), 'updated_at' => now()]);
        $said = $this->replay($userId, (string) $mine->inverse);
        if ($said === null || ! SpokenUndo::succeeded((string) $mine->inverse, $said)) {
            DB::table('display_undo_actions')->where('id', $mine->id)->update(['undone_at' => null, 'updated_at' => now()]);

            return __('I could not undo that.:value', ['value' => $said !== null && $said !== '' ? ' '.$said : '']);
        }

        return __('Undone.');
    }

    /** Says the words through the spoken command path, with the same checks. Nothing said here is recorded. */
    private function replay(string $userId, string $words): ?string
    {
        $was = self::$replaying;
        self::$replaying = true;
        try {
            return app(VoiceCommands::class)->handle($userId, $words);
        } finally {
            self::$replaying = $was;
        }
    }
}
