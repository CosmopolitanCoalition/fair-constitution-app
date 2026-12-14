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
 */
class WakeWordReports
{
    public const KEEP_SECONDS = 604800;

    /** The most boxes kept per person. */
    public const MAX_BOXES = 20;

    public const REASONS = ['not_found', 'not_loaded'];

    /**
     * @param  list<string>  $active  the words that wake the box
     * @param  list<array{name: string, reason: string}>  $missing  the words that do not work
     */
    public function put(string $userId, string $apiKeyId, array $active, array $missing): void
    {
        $all = Cache::get(self::key($userId)) ?? [];
        $all[$apiKeyId] = ['active' => array_values($active), 'missing' => array_values($missing), 'at' => now()->getTimestamp()];
        // The newest boxes stay when there are too many.
        uasort($all, fn ($a, $b) => $b['at'] <=> $a['at']);
        Cache::put(self::key($userId), array_slice($all, 0, self::MAX_BOXES, true), self::KEEP_SECONDS);
    }

    /**
     * The boxes of a person, newest first, each with its name and a plain sentence per word that does not work.
     *
     * @return list<array{box: string, active: list<string>, missing: list<array{name: string, reason: string, text: string}>, at: int}>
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
            ? "The wake word model for {$word} is missing, so add its files to the wakewords folder or remove it from the settings."
            : "The wake word model for {$word} did not load, so train it again or remove it from the settings.";
    }

    private static function key(string $userId): string
    {
        return 'vsn:wake:'.$userId;
    }
}
