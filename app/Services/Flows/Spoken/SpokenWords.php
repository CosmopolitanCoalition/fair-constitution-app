<?php

namespace App\Services\Flows\Spoken;

use App\Support\PagePlural;

/**
 * Lane F29-W1: the words of a guided flow for the spoken path. One source: the same catalogue files
 * the flow page reads (resources/js/i18n/locales/<locale>/<catalogue>.json). A key the flow's own
 * catalogue does not hold reads from c_flow, as on the page. A locale that does not hold the key
 * reads English. A counted text gives the form of its number. No text of a flow is written a second time for speech.
 */
class SpokenWords
{
    /** The catalogue of the flow page's own words, and of the spoken path's own words (keys spoken_*). */
    public const SHARED = 'c_flow';

    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    public function __construct(private readonly ?string $dir = null) {}

    /** The text of a key of the flow's catalogue, with its {name} places filled. An unknown key gives ''. */
    public function t(array $def, ?string $key, array $args = [], ?string $locale = null): string
    {
        if (! is_string($key) || $key === '') {
            return '';
        }
        $locale = $this->locale($locale);
        $cats = array_unique([(string) ($def['catalogue'] ?? self::SHARED), self::SHARED]);
        foreach (array_unique([$locale, 'en']) as $loc) {
            foreach ($cats as $cat) {
                $text = $this->file($loc, $cat)[$key] ?? null;
                if (is_string($text) && $text !== '') {
                    return self::fill(PagePlural::pick($text, $args, $loc), $args);
                }
            }
        }

        return '';
    }

    /**
     * Lane F29-W4: the text of a key in ONE locale, with no English in its place. Null when that
     * locale does not hold it. The spoken word lists read it (SpokenLexicon) to know which lists a
     * language holds itself.
     */
    public function raw(string $locale, string $key, string $catalogue = self::SHARED): ?string
    {
        $text = $this->file($this->locale($locale), $catalogue)[$key] ?? null;

        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /** The folder of the catalogues. */
    public function dir(): string
    {
        return $this->dir ?? resource_path('js/i18n/locales');
    }

    /** One line of a read service ({ key, args, keys }), as the facts screen of the page reads it. */
    public function line(array $def, array $line, ?string $locale = null): string
    {
        $args = (array) ($line['args'] ?? []);
        foreach ((array) ($line['keys'] ?? []) as $name => $key) {
            $args[$name] = $this->t($def, is_string($key) ? $key : null, [], $locale);
        }

        return $this->t($def, is_string($line['key'] ?? null) ? $line['key'] : null, $args, $locale);
    }

    /**
     * The words of a read service, in the order its facts screen shows them (screens/LegFacts.vue,
     * Leg2Facts.vue, CourtFacts.vue, CitFacts.vue, Info.vue): `words`, then a count against a
     * threshold (`meter`: { have, need }, said with the page's own key meter_label, "4 of 5"), then
     * each line ({ key, args, keys }). One source of words: the catalogue the page shows.
     *
     * @return list<string>
     */
    public function facts(array $def, ?array $got, ?string $locale = null): array
    {
        $out = [];
        if (is_string($got['words'] ?? null) && trim($got['words']) !== '') {
            $out[] = trim($got['words']);
        }
        $m = $got['meter'] ?? null;
        if (is_array($m) && is_numeric($m['have'] ?? null) && is_numeric($m['need'] ?? null) && $m['need'] > 0
            && ($text = $this->t($def, 'meter_label', ['have' => max(0, $m['have'] + 0), 'need' => $m['need'] + 0], $locale)) !== '') {
            $out[] = rtrim($text, '.').'.';
        }
        foreach ((array) ($got['lines'] ?? []) as $line) {
            if (is_array($line) && ($text = $this->line($def, $line, $locale)) !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    private static function fill(string $text, array $args): string
    {
        return (string) preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/i', function (array $m) use ($args) {
            $v = $args[$m[1]] ?? '';

            return is_scalar($v) ? (string) $v : '';
        }, $text);
    }

    private function locale(?string $locale): string
    {
        $locale = $locale ?? (string) app()->getLocale();

        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }

    /** @return array<string, mixed> */
    private function file(string $locale, string $catalogue): array
    {
        if (! preg_match('/^c_[a-z0-9_]+$/', $catalogue)) {
            return [];
        }
        $id = $locale.'/'.$catalogue;
        if (! isset($this->files[$id])) {
            $path = $this->dir().'/'.$id.'.json';
            $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $this->files[$id] = is_array($data) ? $data : [];
        }

        return $this->files[$id];
    }
}
