<?php

namespace App\Services\Watches;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\SpokenTasks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane watches (W-0737): spoken and typed watch commands that need no model.
 *
 * "tell me if WAN latency tops 80 ms", "tell me when the front door opens every time",
 * "list my watches", "cancel that watch", "cancel the WAN latency watch", "cancel all watches".
 *
 * Every command acts on the speaker's own watches. The person's own switch for the watches tool is
 * checked first. Words that cannot be turned into a source and a condition get one plain question.
 * The voice loop reaches this through VoiceCommands. The assistant reaches it through the tool
 * wch_watches, which passes the person's words.
 */
class SpokenWatches
{
    /** The tool id in the tool catalog. */
    public const TOOL = 'wch_watches';

    public function __construct(private readonly Watches $watches, private readonly WatchSources $sources, private readonly AssistantAccess $access) {}

    /**
     * What to say back, or null when the words are not a watch command. $t is lower case with no
     * punctuation. $tz is the speaker's time zone.
     */
    public function handle(string $uid, string $t, string $tz = 'UTC'): ?string
    {
        if (! Watches::ready()) {
            return null;
        }
        $t = trim($t);
        if (preg_match('/^(?:list|read|read me|tell me|what are|show|name) (?:all )?(?:of )?my watches$/', $t)
            || preg_match('/^what (?:watches do i have|am i watching|are you watching(?: for me)?)$/', $t)
            || preg_match('/^(?:do i have|are there) any watches$/', $t)) {
            return $this->refused($uid) ?? $this->list($uid, $tz);
        }
        if (preg_match('/^(?:cancel|delete|remove|clear|stop|end|drop) (?:all|all my|all of my|all the|every) watch(?:es)?$/', $t)) {
            return $this->refused($uid) ?? $this->cancelAll($uid);
        }
        if (preg_match('/^(?:cancel|delete|remove|stop|end|drop) (?:that|this|the last|my last|the) watch$|^stop watching(?: that| it)?$/', $t)) {
            return $this->refused($uid) ?? $this->cancelLast($uid);
        }
        if (preg_match('/^(?:cancel|delete|remove|stop|end|drop) (?:the |my )?(.+?) watch$/', $t, $m) || preg_match('/^stop watching (?:the |my )?(.+)$/', $t, $m)) {
            return $this->refused($uid) ?? $this->cancelNamed($uid, $m[1]);
        }
        $spec = WatchWords::parse($t, $tz);
        // A short answer after the one question is read as the condition of the watch.
        if ($spec === null && Cache::has('wch:ask:'.$uid)) {
            $spec = WatchWords::parse('tell me when '.$t, $tz);
            if ($spec === null || isset($spec['ask']) || ! empty($spec['generic'])) {
                return null;
            }
        }
        if ($spec === null) {
            return null;
        }
        // Lane voice-join: "tell me when the next election is" is not a watch. Words that make no watch go on to the
        // model with no watch made. The one question is asked only when the words clearly ask for a watch.
        if (isset($spec['ask']) && ! \App\Services\Assistant\Voice\PhraseOrder::clearlyAsksForWatch($t)) {
            return null;
        }
        if (($no = $this->refused($uid)) !== null) {
            return $no;
        }
        if (isset($spec['ask'])) {
            Cache::put('wch:ask:'.$uid, 1, max(10, (int) config('watches.question_seconds', 120)));

            return (string) $spec['ask'];
        }
        Cache::forget('wch:ask:'.$uid);

        return $this->make($uid, $spec, $tz);
    }

    /**
     * The tool for the assistant. It reads the person's words.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $uid, array $args): array
    {
        $words = SpokenTasks::words((string) ($args['text'] ?? ''));
        $tz = (string) (DB::table('users')->where('id', $uid)->value('timezone') ?: 'UTC');
        if (! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = 'UTC';
        }
        $said = $words === '' ? null : $this->handle($uid, $words, $tz);
        $said ??= __(WatchWords::QUESTION);
        $list = Watches::ready() ? array_map(fn ($w) => ['id' => (string) $w->id, 'said' => $this->watches->describe($w, $tz)], $this->watches->active($uid)) : [];

        return ['text' => $said, 'data' => ['watches' => $list]];
    }

    private function make(string $uid, array $spec, string $tz): string
    {
        $found = $this->sources->resolve($uid, $spec);
        if (isset($found['say'])) {
            return (string) $found['say'];
        }
        $w = $this->watches->create($uid, $spec, $found['source']);
        if (is_string($w)) {
            return $w;
        }
        Cache::put('wch:last:'.$uid, (string) $w->id, 3600);
        $said = __('Watch set.').' '.$this->watches->describe($w, $tz);
        // Lane wi-voice-state-card: the screen shows a card of the new watch, with Open and Undo.
        app(\App\Services\Assistant\TurnResult::class)->made('watch', (string) $w->id, $this->watches->describe($w, $tz), __('Watches'));
        $value = $found['source']['value'] ?? null;
        if (in_array($w->condition, ['above', 'below'], true) && is_numeric($value)) {
            $said .= ' '.__('It reads :value now.', ['value' => WatchWords::sayValue((float) $value * (float) $w->scale, $w->unit)]);
        }
        if (! $w->armed) {
            $said .= ' '.__('That is true already, so I tell you the next time it happens.');
        }

        return $said;
    }

    private function list(string $uid, string $tz): string
    {
        $all = $this->watches->active($uid);
        if ($all === []) {
            return __('You have no watches.');
        }
        if (count($all) === 1) {
            Cache::put('wch:last:'.$uid, (string) $all[0]->id, 3600);
        }
        $lines = array_map(fn ($w) => $this->watches->describe($w, $tz), $all);

        return (count($all) === 1 ? __('You have one watch.').' ' : __('You have :count watches.', ['count' => count($all)]).' ').implode(' ', $lines);
    }

    /** "cancel that watch": the watch the person made or heard last, else the newest one. */
    private function cancelLast(string $uid): string
    {
        $all = $this->watches->active($uid);
        if ($all === []) {
            return __('You have no watches.');
        }
        $last = (string) Cache::get('wch:last:'.$uid, '');
        $w = collect($all)->firstWhere('id', $last) ?? end($all);
        $this->watches->cancel($uid, [(string) $w->id]);
        Cache::forget('wch:last:'.$uid);

        return __('The :name watch is cancelled.', ['name' => $w->name]);
    }

    private function cancelNamed(string $uid, string $name): string
    {
        $want = SpokenTasks::words($name);
        $all = $this->watches->active($uid);
        $hits = array_values(array_filter($all, fn ($w) => SpokenTasks::words((string) $w->name) === $want));
        if ($hits === []) {
            $hits = array_values(array_filter($all, fn ($w) => $want !== '' && str_contains(SpokenTasks::words((string) $w->name), $want)));
        }
        if ($hits === []) {
            return __('You have no watch called :name.', ['name' => $name]);
        }
        if (count($hits) > 1) {
            return __('More than one watch has that name: :value. Say the full name.', ['value' => implode(', ', array_map(fn ($w) => $w->name, $hits))]);
        }
        $this->watches->cancel($uid, [(string) $hits[0]->id]);

        return __('The :name watch is cancelled.', ['name' => $hits[0]->name]);
    }

    private function cancelAll(string $uid): string
    {
        $n = $this->watches->cancel($uid, array_map(fn ($w) => (string) $w->id, $this->watches->active($uid)));

        return $n === 0 ? __('You have no watches.') : trans_choice('{1} :count watch cancelled.|[2,*] :count watches cancelled.', $n, ['count' => $n]);
    }

    private function refused(string $uid): ?string
    {
        // The one permission check decides and records a refusal.
        return $this->access->call($uid, self::TOOL, 'voice')['allowed'] ? null : __('The assistant may not use your watches. You can change that under This box.');
    }
}
