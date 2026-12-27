<?php

namespace App\Services\Assistant\Brain;

use App\Services\Assistant\AssistantKeyset;
use App\Services\Assistant\NodeModelKey;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane brain-voices (W-0732, W-0744) - the brains of one person's assistant and the voice of each.
 *
 * A brain is one source that answers the assistant's turns:
 *   local        the person's local model connection (no key)
 *   own          the person's own model key
 *   subkey:<id>  a model key that a household, an organization or the node operator shares with the person
 *   program      the owner's agent program on the box (Claude Code), with the owner's own sign-in and no key (lane wb-agent)
 *   node         the model this node shares with people (it is named, but a conversation cannot be switched to it)
 *   rules        the built-in rules: tools by phrase, with no model
 *
 * The voices are the ones the voice displays of the person reported (assistant_voice_boxes). A brain
 * speaks with the voice the person chose for it. With no choice, the brains take the installed voices
 * in turn, so two brains have different voices whenever a display has more than one voice.
 *
 * This class opens no key. It reads which connections exist from their saved settings only.
 */
class BrainRoster
{
    public const RULES = 'rules';

    public const LOCAL = 'local';

    public const OWN = 'own';

    public const NODE = 'node';

    /** Lane wb-agent: the owner's agent program answers the owner's questions. */
    public const PROGRAM = 'program';

    public const SUBKEY = 'subkey:';

    /** The most voice names one display may report. */
    private const MAX_VOICES = 200;

    /** @var array<string, bool> */
    private static array $tables = [];

    public function __construct(private readonly NodeChoices $choices) {}

    /** True when this box has the tables of this lane. */
    public function ready(): bool
    {
        return self::table('assistant_brain_voices') && self::table('assistant_brain_switches') && self::table('assistant_voice_boxes');
    }

    /** True for a brain key that names one connection to ask alone: the person's own key or one shared key. */
    public static function named(?string $choice): bool
    {
        if ($choice === self::OWN) {
            return true;
        }

        return is_string($choice) && str_starts_with($choice, self::SUBKEY) && Str::isUuid(substr($choice, strlen(self::SUBKEY)));
    }

    /** The brain choice AssistantService reads for a brain key. */
    public static function choiceFor(string $key): string
    {
        return $key;
    }

    /**
     * The person's brains, in a fixed order: local, own, the shared keys, the owner's agent program, the node's model, the rules.
     *
     * @return list<array{key: string, name: string, words: list<string>, switchable: bool, paid: bool, voice: ?string, spoken_name: ?string, model: ?string, keep_seconds: ?int, server_unload_seconds: ?int}>
     */
    public function brains(string $userId): array
    {
        $rows = $this->settingsRows($userId);
        $out = [];
        $add = function (string $key, string $name, array $words, bool $switchable, ?string $model) use (&$out, $rows): void {
            $row = $rows[$key] ?? null;
            $spoken = $row !== null && trim((string) $row->spoken_name) !== '' ? trim((string) $row->spoken_name) : null;
            if ($spoken !== null) {
                $words[] = self::norm($spoken);
            }
            if ($model !== null && $model !== '') {
                $words[] = self::norm($model);
            }
            $out[] = [
                'key' => $key, 'name' => $spoken ?? $name,
                'words' => array_values(array_unique(array_filter($words, fn ($w) => $w !== ''))),
                'switchable' => $switchable, 'paid' => (bool) ($row->paid ?? false),
                'voice' => $row !== null && $row->voice !== null ? (string) $row->voice : null,
                'spoken_name' => $spoken, 'model' => $model,
                'keep_seconds' => $row !== null && $row->keep_seconds !== null ? (int) $row->keep_seconds : null,
                'server_unload_seconds' => $row !== null && $row->server_unload_seconds !== null ? (int) $row->server_unload_seconds : null,
            ];
        };

        $connections = self::table('user_integrations')
            ? DB::table('user_integrations')->where('user_id', $userId)->whereIn('provider', ['local_model', 'model'])->where('enabled', true)->get(['provider', 'config', 'secret_id'])->keyBy('provider')
            : collect();
        $cfg = function (string $provider) use ($connections): ?array {
            $row = $connections->get($provider);
            $c = $row ? (json_decode((string) $row->config, true) ?: []) : [];

            return ! empty($c['endpoint']) && ! empty($c['model']) && ($provider !== 'model' || $row->secret_id) ? $c : null;
        };
        if (($local = $cfg('local_model')) !== null) {
            $add(self::LOCAL, __('the local model'), ['local', 'local model', 'ollama', 'home model'], true, (string) $local['model']);
        }
        if (($own = $cfg('model')) !== null) {
            $add(self::OWN, __('the main model'), ['main', 'main model', 'cloud', 'cloud model', 'my model', 'own model', 'my own model', 'paid model'], true, (string) $own['model']);
        }
        if (self::table('assistant_subkeys')) {
            $keys = DB::table('assistant_subkeys')->where('receiver_id', $userId)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderBy('created_at')->orderBy('id')->limit(20)->get(['id', 'label', 'model']);
            foreach ($keys as $s) {
                $label = trim((string) $s->label) !== '' ? trim((string) $s->label) : (string) $s->model;
                $add(self::SUBKEY.$s->id, $label, [self::norm($label), self::norm($label).' key'], true, (string) $s->model);
            }
        }
        // Lane wb-agent: the owner's agent program, when the owner let it answer their questions. With no key of
        // the person's own, it is the main model: "use claude" and "switch to the main model" reach it.
        if (rescue(fn () => app(CodingAgent::class)->questionRefusal($userId), 'off', false) === null) {
            $words = ['claude', 'claude code', 'program', 'agent program', 'box program', 'subscription', 'my subscription', 'claude subscription', 'program on this box'];
            if ($own === null) {
                $words = array_merge($words, ['main', 'main model', 'cloud', 'cloud model', 'my model']);
            }
            $add(self::PROGRAM, $own === null ? __('the main model') : __('the program on this box'), $words, true, null);
        }
        if (rescue(fn () => app(NodeModelKey::class)->model(), null, false) !== null) {
            $add(self::NODE, __('the model this box shares'), ['box model', 'node model', 'shared model', 'node', 'model this box shares'], false, null);
        }
        $add(self::RULES, __('the built-in rules'), ['rules', 'built in rules', 'builtin rules', 'no model', 'offline'], true, null);

        return $out;
    }

    /** @return array<string, array<string, mixed>> the brains by key */
    public function keyed(string $userId): array
    {
        $out = [];
        foreach ($this->brains($userId) as $b) {
            $out[$b['key']] = $b;
        }

        return $out;
    }

    /** The key of the brain the words name, or null when the person has no such brain. */
    public function find(string $userId, string $words): ?string
    {
        $w = \App\Services\Assistant\Voice\CommandWords::current()->withoutLead('the_my_our', self::norm($words));
        if ($w === '') {
            return null;
        }
        foreach ($this->brains($userId) as $b) {
            if (in_array($w, $b['words'], true) || self::norm($b['name']) === $w || \App\Services\Assistant\Voice\CommandWords::current()->withoutLead('the_my_our', self::norm($b['name'])) === $w) {
                return $b['key'];
            }
        }

        return null;
    }

    /** The switch row of a conversation of this person, or null. */
    public function pick(string $userId, string $conversationId): ?object
    {
        if (! $this->ready() || ! Str::isUuid($conversationId)) {
            return null;
        }

        return DB::table('assistant_brain_switches')->where('conversation_id', $conversationId)->where('user_id', $userId)->first();
    }

    /**
     * The brain that answers the next turn of this conversation. A switch row comes first. Then the
     * conversation's own model choice and the person's voice choice. Then the first source of the
     * person's order that is connected, the owner's agent program, the node's model, and the rules.
     */
    public function current(string $userId, ?string $conversationId = null): string
    {
        $brains = $this->keyed($userId);
        if ($conversationId !== null && ($pick = $this->pick($userId, $conversationId)) !== null && isset($brains[(string) $pick->brain])) {
            return (string) $pick->brain;
        }
        $choice = null;
        if ($conversationId !== null && Str::isUuid($conversationId) && self::column('assistant_conversations', 'brain')) {
            $choice = DB::table('assistant_conversations')->where('id', $conversationId)->where('user_id', $userId)->value('brain');
        }
        $choice = is_string($choice) && $choice !== '' ? $choice : ($this->choices->get($userId, 'voice')['brain'] ?? null);
        if ($choice === 'local' && isset($brains[self::LOCAL])) {
            return self::LOCAL;
        }
        if ($choice === self::PROGRAM && isset($brains[self::PROGRAM])) {
            return self::PROGRAM;
        }
        foreach (app(AssistantKeyset::class)->order($userId) as $kind) {
            if ($kind === 'self_hosted' && isset($brains[self::LOCAL])) {
                return self::LOCAL;
            }
            if ($kind === 'own_key' && isset($brains[self::OWN])) {
                return self::OWN;
            }
            if ($kind === 'subkey') {
                foreach (array_keys($brains) as $key) {
                    if (str_starts_with($key, self::SUBKEY)) {
                        return $key;
                    }
                }
            }
        }

        if (isset($brains[self::PROGRAM])) {
            return self::PROGRAM;
        }

        return isset($brains[self::NODE]) ? self::NODE : self::RULES;
    }

    /**
     * The voice for a brain on a display with these voices. The person's choice when the display has
     * it. Otherwise the brains take the voices in turn, by their place in the list. Null when the
     * display reported no voice: the display then uses its own default.
     *
     * @param  list<string>  $voices
     */
    public function voiceFor(string $userId, string $brainKey, array $voices): ?string
    {
        if ($voices === []) {
            return null;
        }
        $brains = $this->brains($userId);
        $place = 0;
        foreach ($brains as $i => $b) {
            if ($b['key'] === $brainKey) {
                if ($b['voice'] !== null && in_array($b['voice'], $voices, true)) {
                    return $b['voice'];
                }
                $place = $i;
            }
        }

        return $voices[$place % count($voices)];
    }

    /**
     * The brain and the voice for the next spoken answer of this person on the display of this key.
     *
     * @return array{voice: ?string, voice_brain: string}
     */
    public function forDisplay(string $userId, string $keyId, ?string $conversationId = null): array
    {
        $brain = $this->current($userId, $conversationId);
        $voices = $this->installedVoices($userId, $keyId);
        // Lane reader-language: a person whose language is not English hears the voice of that language, when
        // this display holds it. Without that voice the roster of the brains stays, as before.
        $own = \App\Services\Assistant\Voice\LanguageVoices::voiceFor(\App\Support\ReaderLanguage::of($userId));
        if ($own !== null && in_array($own, $voices, true)) {
            return ['voice' => $own, 'voice_brain' => $brain];
        }

        return ['voice' => $this->voiceFor($userId, $brain, $voices), 'voice_brain' => $brain];
    }

    /**
     * The voices installed on one display of the person, or on all of them when no key is given. Sorted.
     *
     * @return list<string>
     */
    public function installedVoices(string $userId, ?string $keyId = null): array
    {
        if (! self::table('assistant_voice_boxes')) {
            return [];
        }
        $rows = DB::table('assistant_voice_boxes')->where('user_id', $userId)->when($keyId !== null, fn ($q) => $q->where('api_key_id', $keyId))
            ->orderBy('api_key_id')->limit(50)->pluck('voices');
        $all = [];
        foreach ($rows as $raw) {
            foreach ((json_decode((string) $raw, true) ?: []) as $v) {
                if (is_string($v) && ! \App\Services\Assistant\Voice\VoiceLicences::withdrawn($v)) {
                    $all[$v] = true;
                }
            }
        }
        $names = array_keys($all);
        sort($names);

        return $names;
    }

    /**
     * A display reports the voices installed on it. Names that are not plain voice names are left out.
     *
     * @param  list<mixed>  $voices
     * @return list<string> the names kept
     */
    public function report(string $userId, string $keyId, array $voices): array
    {
        $kept = [];
        foreach ($voices as $v) {
            if (is_string($v) && preg_match('/^[A-Za-z0-9_.\-+]{1,120}$/', $v) && count($kept) < self::MAX_VOICES) {
                $kept[$v] = true;
            }
        }
        $names = array_keys($kept);
        sort($names);
        $this->upsertBox($userId, $keyId, ['voices' => json_encode($names), 'seen_at' => now()]);

        return $names;
    }

    /** A display of this person reported that it runs. Written at most once a minute for each display. */
    public function seen(string $userId, string $keyId): void
    {
        if ($keyId === '' || ! self::table('assistant_voice_boxes') || ! Cache::add('bvc:seen:'.$keyId, 1, 60)) {
            return;
        }
        $this->upsertBox($userId, $keyId, ['seen_at' => now()]);
    }

    /** The saved row of one brain, or null. */
    public function setting(string $userId, string $brainKey): ?object
    {
        return $this->settingsRows($userId)[$brainKey] ?? null;
    }

    /**
     * Saves the choices for one brain. Returns a plain sentence when it cannot be saved, or null.
     *
     * @param  array{voice?: ?string, spoken_name?: ?string, paid?: bool, keep_seconds?: ?int}  $d
     */
    public function save(string $userId, string $brainKey, array $d): ?string
    {
        if (! $this->ready()) {
            return __('This box needs its database update first.');
        }
        $brains = $this->keyed($userId);
        if (! isset($brains[$brainKey])) {
            return __('You have no such connection.');
        }
        $voice = isset($d['voice']) && $d['voice'] !== '' ? (string) $d['voice'] : null;
        if ($voice !== null && ! in_array($voice, $this->installedVoices($userId), true)) {
            return __('That voice is not installed on any of your voice displays.');
        }
        $spoken = isset($d['spoken_name']) ? trim((string) $d['spoken_name']) : '';
        if ($spoken !== '') {
            $taken = $this->find($userId, $spoken);
            if ($taken !== null && $taken !== $brainKey) {
                return __('Another connection already answers to that name.');
            }
        }
        $keep = isset($d['keep_seconds']) && $d['keep_seconds'] !== null ? (int) $d['keep_seconds'] : null;
        $min = (int) config('assistant.brain_voices.keep_min_s', 30);
        if ($keep !== null && ($brainKey !== self::LOCAL || $keep < $min)) {
            return $brainKey !== self::LOCAL ? __('Only the local model is kept loaded.') : trans_choice('{1} Use at least :min second.|[2,*] Use at least :min seconds.', (int) $min, ['min' => $min]);
        }
        $values = ['voice' => $voice, 'spoken_name' => $spoken !== '' ? mb_substr($spoken, 0, 60) : null, 'paid' => (bool) ($d['paid'] ?? false), 'keep_seconds' => $keep, 'updated_at' => now()];
        if (DB::table('assistant_brain_voices')->where('user_id', $userId)->where('brain', $brainKey)->exists()) {
            DB::table('assistant_brain_voices')->where('user_id', $userId)->where('brain', $brainKey)->update($values);
        } else {
            DB::table('assistant_brain_voices')->insert($values + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'brain' => $brainKey, 'created_at' => now()]);
        }

        return null;
    }

    /** Keeps the unload time the local server reported, so the keep-loaded call can follow it. */
    public function learnUnload(string $userId, int $seconds): void
    {
        if (! $this->ready() || $seconds <= 0) {
            return;
        }
        if (DB::table('assistant_brain_voices')->where('user_id', $userId)->where('brain', self::LOCAL)->exists()) {
            DB::table('assistant_brain_voices')->where('user_id', $userId)->where('brain', self::LOCAL)->update(['server_unload_seconds' => $seconds, 'updated_at' => now()]);
        } else {
            DB::table('assistant_brain_voices')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'brain' => self::LOCAL, 'server_unload_seconds' => $seconds, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Everything the settings page shows: each brain with its voice, its name and its marks, the
     * installed voices, and the default voice each brain gets.
     *
     * @return array<string, mixed>
     */
    public function view(string $userId): array
    {
        $voices = $this->installedVoices($userId);
        $brains = [];
        foreach ($this->brains($userId) as $b) {
            $brains[] = [
                'key' => $b['key'], 'name' => $b['name'], 'spoken_name' => $b['spoken_name'], 'model' => $b['model'],
                'switchable' => $b['switchable'], 'paid' => $b['paid'], 'voice' => $b['voice'],
                'speaks_with' => $this->voiceFor($userId, $b['key'], $voices),
                'keep_seconds' => $b['key'] === self::LOCAL ? $b['keep_seconds'] : null,
                'server_unload_seconds' => $b['key'] === self::LOCAL ? $b['server_unload_seconds'] : null,
            ];
        }
        $boxes = self::table('assistant_voice_boxes')
            ? DB::table('assistant_voice_boxes')->where('user_id', $userId)->orderByDesc('seen_at')->limit(20)->get(['seen_at', 'voices'])
                ->map(fn ($r) => ['seen_at' => $r->seen_at === null ? null : (string) $r->seen_at, 'voices' => count(json_decode((string) $r->voices, true) ?: [])])->values()->all()
            : [];

        return ['ready' => $this->ready(), 'brains' => $brains, 'voices' => $voices, 'boxes' => $boxes, 'current' => $this->current($userId),
            'keep_min' => (int) config('assistant.brain_voices.keep_min_s', 30)];
    }

    /** Lower case, letters and digits only, single spaces. */
    public static function norm(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($s))));
    }

    /** @return array<string, object> the person's saved brain rows by brain key */
    private function settingsRows(string $userId): array
    {
        if (! self::table('assistant_brain_voices')) {
            return [];
        }
        $out = [];
        foreach (DB::table('assistant_brain_voices')->where('user_id', $userId)->limit(50)->get() as $r) {
            $out[(string) $r->brain] = $r;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $values */
    private function upsertBox(string $userId, string $keyId, array $values): void
    {
        $q = DB::table('assistant_voice_boxes')->where('user_id', $userId)->where('api_key_id', $keyId);
        if ($q->exists()) {
            $q->update($values + ['updated_at' => now()]);
        } else {
            DB::table('assistant_voice_boxes')->insert($values + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'api_key_id' => mb_substr($keyId, 0, 64), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private static function table(string $name): bool
    {
        // A test builds its tables anew, so the answer is read again there.
        if (app()->runningUnitTests()) {
            return (bool) rescue(fn () => Schema::hasTable($name), false, false);
        }

        return (self::$tables[$name] ?? false) ?: (self::$tables[$name] = (bool) rescue(fn () => Schema::hasTable($name), false, false));
    }

    private static function column(string $table, string $column): bool
    {
        $k = $table.'.'.$column;
        if (app()->runningUnitTests()) {
            return (bool) rescue(fn () => Schema::hasColumn($table, $column), false, false);
        }

        return (self::$tables[$k] ?? false) ?: (self::$tables[$k] = (bool) rescue(fn () => Schema::hasColumn($table, $column), false, false));
    }
}
