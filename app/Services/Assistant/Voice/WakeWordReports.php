<?php

namespace App\Services\Assistant\Voice;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-sounds (W-0743) - which wake words work on each room box of a person.
 *
 * The room loop sends the words it loaded and the words whose model is missing or did not load,
 * each time that list changes. The settings page shows them per box. Held in the cache for a week,
 * never stored in a table. No audio and nothing a person said is in a report.
 *
 * The word of a box is a setting of the box (its settings.json). The report also carries that word
 * (model) and the words whose files are on the box (available). A person chooses another word of
 * that list on the settings page (ask). The answer to the next report of the box names it, the box
 * writes it to its settings, and its next report shows it as the word: the wish is then done.
 */
class WakeWordReports
{
    public const KEEP_SECONDS = 604800;

    /** The most boxes kept per person. */
    public const MAX_BOXES = 20;

    public const REASONS = ['not_found', 'not_loaded'];

    /** The name of a wake word model on a box: its file name without the ending (wakewords.py, NAME). */
    public const NAME = '/^[a-z0-9][a-z0-9_\-]{0,59}$/';

    /** The most words a box tells that it holds (wakewords.py, SHELF_MAX). */
    public const MAX_AVAILABLE = 20;

    /**
     * @param  list<string>  $active  the words that wake the box
     * @param  list<array{name: string, reason: string}>  $missing  the words that do not work
     * @param  ?string  $model  the word of the box (a model name, or '' for none); null from an older loop
     * @param  list<array{name: string, word: string}>  $available  the words whose files are on the box
     * @return ?string the word a person chose for this box and the box does not have yet, or null
     */
    public function put(string $userId, string $apiKeyId, array $active, array $missing, ?string $model = null, array $available = []): ?string
    {
        $all = Cache::get(self::key($userId)) ?? [];
        $ask = $all[$apiKeyId]['ask'] ?? null;
        // The wish is done when the box has the word, and it ends when the box holds that word no more.
        if ($ask !== null && ($model === null || $ask === $model || ($ask !== '' && ! in_array($ask, array_column($available, 'name'), true)))) {
            $ask = null;
        }
        $all[$apiKeyId] = ['active' => array_values($active), 'missing' => array_values($missing), 'at' => now()->getTimestamp(),
            'model' => $model, 'available' => array_values($available), 'ask' => $ask];
        // The newest boxes stay when there are too many.
        uasort($all, fn ($a, $b) => $b['at'] <=> $a['at']);
        Cache::put(self::key($userId), array_slice($all, 0, self::MAX_BOXES, true), self::KEEP_SECONDS);

        return $ask;
    }

    /**
     * A person chooses the word of one of their boxes: a word the box holds, or '' for no word of its own.
     * False when the box is not theirs, has not told its words, or does not hold the word.
     */
    public function ask(string $userId, string $box, string $name): bool
    {
        $all = Cache::get(self::key($userId)) ?? [];
        foreach ($all as $keyId => $r) {
            if (self::boxId((string) $keyId) !== $box) {
                continue;
            }
            if (($r['model'] ?? null) === null || ($name !== '' && ! in_array($name, array_column($r['available'] ?? [], 'name'), true))) {
                return false;
            }
            $all[$keyId]['ask'] = $name === $r['model'] ? null : $name;
            Cache::put(self::key($userId), $all, self::KEEP_SECONDS);

            return true;
        }

        return false;
    }

    /** The name of a box on the page: never the id of its key. */
    public static function boxId(string $apiKeyId): string
    {
        return substr(hash('sha256', 'vsn-box:'.$apiKeyId), 0, 16);
    }

    /**
     * The boxes of a person, newest first, each with its name and a plain sentence per word that does not work.
     *
     * model is the word of the box, available the words it holds, asked the word a person chose that the
     * box has not taken yet. An older loop tells neither: model is null and the page offers no choice.
     *
     * @return list<array{id: string, box: string, active: list<string>, missing: list<array{name: string, reason: string, text: string}>, at: int, model: ?string, available: list<array{name: string, word: string}>, asked: ?string}>
     */
    public function view(string $userId): array
    {
        $all = Cache::get(self::key($userId)) ?? [];
        $names = $all !== [] && Schema::hasTable('device_pairings')
            ? DB::table('device_pairings')->whereIn('api_key_id', array_keys($all))->where('user_id', $userId)->pluck('name', 'api_key_id')->all()
            : [];
        $out = [];
        foreach ($all as $keyId => $r) {
            $out[] = [
                'id' => self::boxId((string) $keyId),
                'model' => $r['model'] ?? null,
                'available' => $r['available'] ?? [],
                'asked' => $r['ask'] ?? null,
                'box' => (string) ($names[$keyId] ?? ''),
                'active' => $r['active'],
                'missing' => array_map(fn ($m) => $m + ['text' => self::problem((string) $m['name'], (string) $m['reason'])], $r['missing']),
                'at' => (int) $r['at'],
            ];
        }

        return $out;
    }

    /** One plain sentence for a wake word that does not work. The loop logs the same sentence (wakewords.py). */
    public static function problem(string $word, string $reason): string
    {
        return $reason === 'not_found'
            ? __('The wake word model for :word is missing, so add its files to the wakewords folder or remove it from the settings.', ['word' => $word])
            : __('The wake word model for :word did not load, so train it again or remove it from the settings.', ['word' => $word]);
    }

    private static function key(string $userId): string
    {
        return 'vsn:wake:'.$userId;
    }
}
