<?php

namespace App\Services\I18n;

use InvalidArgumentException;

/**
 * W-0446. The language package reader and writer, in PHP.
 *
 * The app image has PHP and node, and no Python. This class is the PHP port of
 * scripts/i18n/export_master.py and scripts/i18n/import_translated.py, with
 * the same file format, so the queued jobs run on every box. The two Python
 * scripts stay as desk tools and read and write the same tree.
 *
 * THE PACKAGE TREE (one layout for every language, English included):
 *   <code>/README.txt            the language, the counts, the rules, the glossary
 *   <code>/ui/<namespace>.json   the browser catalogues: key -> text, complete
 *   <code>/php/<code>.json       the server catalogue: English line -> text, complete
 *
 * THE CATALOGUES IT READS AND WRITES:
 *   <i18n>/locales/<code>/<namespace>.json   one flat map per namespace
 *   <lang>/<code>.json                       the Laravel lines (namespace "lang")
 *   <i18n>/meta/<code>/<namespace>.json      per-key status (locked, reviewed, machine)
 *
 * No database, no process, no network. The two roots are handed in, so a test
 * runs the whole round trip on a fixture directory.
 */
class LanguagePackageCatalog
{
    /** The source locale. Its package is the English master. */
    public const SOURCE_LOCALE = 'en';

    /** The namespace name of the Laravel lines. */
    public const LANG_NS = 'lang';

    /** A machine pass or an import never replaces a string with one of these statuses. */
    private const PROTECTED_STATUS = ['reviewed', 'locked'];

    /** The most rows one detail list of a report holds. The counts are always complete. */
    public const DETAIL_LIMIT = 200;

    // The rails, the same patterns scripts/i18n/translate_catalog.py holds.
    private const PLACEHOLDER = '/(?<!\{\')\{([A-Za-z_$][\p{L}\p{N}_$]*)\}/u';
    private const LARAVEL_TOKEN = '/(?<![A-Za-z0-9_:]):[A-Za-z_][A-Za-z0-9_]*/u';
    private const ID_TOKEN = '/(?<![A-Za-z0-9])(?:R|WF|F|I|CLK)-[0-9A-Z]+(?:-[0-9A-Z]+)*(?![0-9A-Z])/u';
    private const CITATION = '/Art\.\s*[IVXLC]+(?:\s*§+\s*\d+(?:\s*[\x{2013}\x{2014}-]\s*\d+)?(?:\s*,\s*\d+)*)?/u';
    private const ESCAPED = '/\{\'[|{}@]\'\}/u';

    /** Lane language-pack: an HTML tag, opening or closing. Group 1 is the tag name. */
    private const MARKUP = '/<\/?([A-Za-z][A-Za-z0-9-]*)(?:\s[^<>]*)?\/?>/u';

    /** Zero-width and direction marks. They are not content. */
    private const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{00AD}]/u';

    /** Sentence end marks in the scripts the app targets. */
    private const TERMINATORS = '/[.!?\x{06D4}\x{061F}\x{061B}\x{0964}\x{0965}\x{3002}\x{FF01}\x{FF1F}\x{05C3}\x{1362}\x{1367}\x{1368}\x{0589}\x{17D4}\x{17D5}\x{104B}\x{104A}\x{0F0D}\x{0F0E}]/u';

    /** Scripts that mark no sentence end. */
    private const NO_SENTENCE_PUNCTUATION = ['Thai', 'Laoo'];

    /** How much shorter than English a correct translation can be, by script. */
    private const SHORT_FLOOR = [
        'Hans' => 0.12, 'Hant' => 0.12, 'Jpan' => 0.15, 'Kore' => 0.25,
        'Thai' => 0.30, 'Laoo' => 0.30, 'Khmr' => 0.30, 'Mymr' => 0.30,
        'Arab' => 0.40, 'Hebr' => 0.40, 'Thaa' => 0.40,
    ];

    private const SHORT_FLOOR_DEFAULT = 0.45;

    /** One line per namespace for the README: what the strings are about. */
    private const NAMESPACE_CONTEXT = [
        'auth' => 'Sign-in, registration, and operator-login screens.',
        'c_achievements' => 'Civic achievement and progress badges.',
        'c_bill' => 'Bill drafting and reading views.',
        'c_civic' => 'Shared civic-surface labels used across pages.',
        'c_community' => 'Community landing and member views.',
        'c_education' => 'Lessons, courses, and training content.',
        'c_electoral' => 'Electoral surface controls and status labels.',
        'c_executive' => 'Executive-branch surface labels.',
        'c_explore' => 'Explore and discovery surface.',
        'c_federation' => 'Federation and mesh surface labels.',
        'c_geodata' => 'Map and geodata surface labels.',
        'c_host' => 'Live-session host controls.',
        'c_invite' => 'Invitation surface labels.',
        'c_judiciary' => 'Judiciary surface labels.',
        'c_learn' => 'Guided learning flyout and walkthroughs.',
        'c_legislature' => 'Legislature surface labels.',
        'c_legislature_workspace' => 'Legislature workspace tools and panels.',
        'c_live_commons' => 'Live commons shared room labels.',
        'c_loading' => 'Loading and progress messages.',
        'c_navigation' => 'Primary navigation labels.',
        'c_organizations' => 'Organizations surface labels.',
        'c_references' => 'Constitutional reference text and citations.',
        'c_rooms' => 'Live room controls: chamber, court, and floor.',
        'c_setup' => 'Setup wizard surface labels.',
        'c_shell' => 'Application shell chrome.',
        'c_shellv2' => 'Application shell chrome, version 2.',
        'c_surface' => 'Generic surface scaffolding labels.',
        'c_term_sync' => 'Term-sync and glossary alignment labels.',
        'c_ui' => 'Shared UI control labels.',
        'chrome' => 'Layout chrome: header, footer, and navigation.',
        'civic' => 'Civic pages body copy.',
        'components' => 'Shared component labels.',
        'dev' => 'Developer tools and dev-bar. Not a product surface.',
        'elections' => 'Elections pages: ballots, candidacy, and results.',
        'executive' => 'Executive pages body copy.',
        'flows' => 'Guided flow and journey step copy.',
        'invite' => 'Invitation pages body copy.',
        'judiciary' => 'Judiciary pages body copy.',
        'jurisdictions' => 'Jurisdiction pages: places and boundaries.',
        'lang' => 'Server-produced messages: validation text, refusals, and record labels.',
        'legislature' => 'Legislature pages body copy.',
        'operator' => 'Operator console: instance and mesh administration.',
        'organizations' => 'Organizations pages body copy.',
        'pages' => 'Top-level page copy not tied to a folder.',
        'places' => 'Place and jurisdiction directory labels.',
        'registry' => 'Surface and journey registry labels.',
        'setup' => 'Setup pages body copy.',
        'support' => 'Help and support copy.',
        'system' => 'System, clocks, and status pages.',
    ];

    private string $i18nDir;

    private string $langDir;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $registry;

    /**
     * @param  string|null  $i18nDir   the i18n root (default resources/js/i18n)
     * @param  string|null  $langDir   the Laravel lang root (default lang)
     * @param  array<string, array<string, mixed>>|null  $registry  the locale registry (default config('locales.locales'))
     */
    public function __construct(?string $i18nDir = null, ?string $langDir = null, ?array $registry = null)
    {
        $this->i18nDir = rtrim(str_replace('\\', '/', $i18nDir ?? base_path('resources/js/i18n')), '/');
        $this->langDir = rtrim(str_replace('\\', '/', $langDir ?? base_path('lang')), '/');
        $this->registry = $registry;
    }

    // ── Where the catalogues live ────────────────────────────────────────────

    /** True when this object reads and writes the app's own catalogues, not a fixture copy. */
    public function isDefaultRoot(): bool
    {
        return $this->i18nDir === rtrim(str_replace('\\', '/', base_path('resources/js/i18n')), '/');
    }

    /** The English file of one namespace. */
    public function englishPath(string $ns): string
    {
        return $ns === self::LANG_NS
            ? $this->langDir . '/' . self::SOURCE_LOCALE . '.json'
            : $this->i18nDir . '/locales/' . self::SOURCE_LOCALE . '/' . $ns . '.json';
    }

    /** The file of one namespace in one language. */
    public function catalogPath(string $ns, string $locale): string
    {
        return $ns === self::LANG_NS
            ? $this->langDir . '/' . $locale . '.json'
            : $this->i18nDir . '/locales/' . $locale . '/' . $ns . '.json';
    }

    /** The status file of one namespace in one language. */
    public function metaPath(string $ns, string $locale): string
    {
        return $this->i18nDir . '/meta/' . $locale . '/' . $ns . '.json';
    }

    /**
     * Every namespace that has an English file: the browser namespaces in
     * name order, then the Laravel lines when lang/en.json exists.
     *
     * @return list<string>
     */
    public function namespaces(): array
    {
        $names = [];
        foreach (glob($this->i18nDir . '/locales/' . self::SOURCE_LOCALE . '/*.json') ?: [] as $file) {
            $names[] = basename($file, '.json');
        }
        sort($names, SORT_STRING);
        if (is_file($this->langDir . '/' . self::SOURCE_LOCALE . '.json')) {
            $names[] = self::LANG_NS;
        }

        return $names;
    }

    /**
     * One catalogue file as a key -> value map. A missing or broken file is
     * an empty map.
     *
     * @return array<int|string, mixed>
     */
    public function load(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    // ── Export ───────────────────────────────────────────────────────────────

    /**
     * Write the complete package tree for one language under $outRoot/<code>.
     * $progress is called after each namespace with (done, total, namespace).
     *
     * $name replaces the registry name in the README, for a requested language.
     *
     * @param  callable(int, int, string): void|null  $progress
     * @return array{locale:string, language:string, namespaces:int, files:int, strings:int,
     *               translated:int, to_translate:int, verbatim:int}
     */
    public function export(string $locale, string $outRoot, ?callable $progress = null, ?string $name = null): array
    {
        $this->assertLocaleCode($locale);

        $row = $this->registryRow($locale);
        // Lane language-pack: a requested language is not in the registry yet. Its package carries the requested name.
        if ($name !== null && $name !== '') {
            $row['name'] = $name;
            $row['endonym'] = $name;
        }
        $source = $locale === self::SOURCE_LOCALE;
        $outDir = rtrim(str_replace('\\', '/', $outRoot), '/') . '/' . $locale;

        $summary = [
            'locale' => $locale, 'language' => $row['name'], 'namespaces' => 0, 'files' => 0,
            'strings' => 0, 'translated' => 0, 'to_translate' => 0, 'verbatim' => 0,
        ];
        $rows = [];
        $namespaces = $this->namespaces();
        $total = count($namespaces);

        foreach ($namespaces as $i => $ns) {
            [$strings, $counts] = $this->completeNamespace($locale, $ns);
            if ($strings !== []) {
                $rel = $ns === self::LANG_NS ? 'php/' . $locale . '.json' : 'ui/' . $ns . '.json';
                $this->writeFile($outDir . '/' . $rel, $this->encodeFlat($strings));

                $surface = self::NAMESPACE_CONTEXT[$ns] ?? 'Strings for the ' . $ns . ' namespace.';
                $rows[] = ['file' => $rel, 'surface' => $surface, 'used_by' => $this->usedBy($ns), 'counts' => $counts];

                $summary['namespaces']++;
                $summary['files']++;
                foreach (['strings', 'translated', 'to_translate', 'verbatim'] as $k) {
                    $summary[$k] += $counts[$k];
                }
            }
            if ($progress !== null) {
                $progress($i + 1, $total, $ns);
            }
        }

        if ($rows !== []) {
            $this->writeFile($outDir . '/README.txt', $this->readme($locale, $row, $rows, $summary, $source));
            $summary['files']++;
        }

        return $summary;
    }

    /**
     * The complete file of one namespace: every English key, in the English
     * order, with the translation the app holds or the English text.
     *
     * @return array{0: array<int|string, string>, 1: array{strings:int, translated:int, to_translate:int, verbatim:int}}
     */
    public function completeNamespace(string $locale, string $ns): array
    {
        $counts = ['strings' => 0, 'translated' => 0, 'to_translate' => 0, 'verbatim' => 0];
        $en = $this->load($this->englishPath($ns));
        if ($en === []) {
            return [[], $counts];
        }
        $source = $locale === self::SOURCE_LOCALE;
        $target = $source ? [] : $this->load($this->catalogPath($ns, $locale));

        $out = [];
        foreach ($en as $key => $text) {
            if (! is_string($text)) {
                continue;
            }
            $cur = $target[$key] ?? null;
            $translated = is_string($cur) && $this->strip($cur) !== '' && $this->norm($cur) !== $this->norm($text);
            $out[$key] = $translated ? $cur : $text;
            $counts['strings']++;
            if ($source) {
                continue;
            }
            if ($translated) {
                $counts['translated']++;
            } elseif (! $this->hasTranslatableContent($text)) {
                $counts['verbatim']++;
            } else {
                $counts['to_translate']++;
            }
        }

        return [$out, $counts];
    }

    // ── Import ───────────────────────────────────────────────────────────────

    /**
     * Check a translated package and, when $dryRun is false, write the
     * accepted strings. $target is a package tree or one file from it.
     *
     * Each string lands in exactly one count:
     *   added        the language had no translation for this key; it gets one
     *   changed      the language had a different translation; it is replaced
     *   same         the language already holds this exact translation
     *   unchanged    the value is still the English text; not a translation
     *   rejected     refused, with a reason; the other keys are not affected
     * A rejected key is also listed under `placeholders` when its {name} or
     * :name tokens do not match the English, and under `unknown` when the key
     * is not in the English catalogue. `missing` counts the English keys the
     * package files do not carry.
     *
     * $progress is called after each file with (done, total, file).
     *
     * @param  callable(int, int, string): void|null  $progress
     * @return array<string, mixed>
     */
    public function import(string $target, string $locale, bool $dryRun, ?callable $progress = null): array
    {
        $this->assertLocaleCode($locale);
        if ($locale === self::SOURCE_LOCALE) {
            throw new InvalidArgumentException(__('English is the source catalogue. It is never imported.'));
        }

        $report = [
            'dry_run' => $dryRun, 'locale' => $locale,
            'files' => 0, 'accepted' => 0, 'added' => 0, 'changed' => 0, 'same' => 0,
            'unchanged' => 0, 'rejected' => 0, 'missing' => 0, 'unknown_count' => 0,
            'placeholder_count' => 0, 'written' => 0,
            'rejections' => [], 'placeholders' => [], 'unknown' => [], 'missing_keys' => [], 'skipped' => [],
            'per_file' => [],
        ];

        $script = (string) ($this->registryRow($locale)['script'] ?: 'Latn');
        $paths = $this->gatherFiles($target);
        $total = count($paths);

        foreach ($paths as $i => $path) {
            $name = $this->cleanText(basename($path));
            $payload = json_decode((string) @file_get_contents($path), true);
            [$ns, $strings, $problem] = $this->identify($path, $payload, $locale);

            if ($problem !== null) {
                $this->note($report['skipped'], ['file' => $name, 'reason' => $problem]);
            } else {
                $en = $this->load($this->englishPath($ns));
                if ($en === []) {
                    $this->note($report['skipped'], ['file' => $name, 'reason' => 'no English namespace [' . $ns . ']']);
                } else {
                    $report['files']++;
                    // Lane language-pack: the counts of this one file, for the per-file lines of the report.
                    $counted = ['added', 'changed', 'same', 'unchanged', 'rejected'];
                    $before = array_intersect_key($report, array_flip($counted));
                    $this->importNamespace($report, $ns, $locale, $script, $name, $strings, $en, $dryRun);
                    $row = ['file' => $name, 'namespace' => $ns];
                    foreach ($counted as $k) {
                        $row[$k] = $report[$k] - $before[$k];
                    }
                    $this->note($report['per_file'], $row);
                }
            }
            if ($progress !== null) {
                $progress($i + 1, $total, $name);
            }
        }

        return $report;
    }

    /**
     * Check and apply one package file against one namespace.
     *
     * @param  array<string, mixed>  $report
     * @param  array<int|string, mixed>  $strings
     * @param  array<int|string, mixed>  $en
     */
    private function importNamespace(array &$report, string $ns, string $locale, string $script, string $file, array $strings, array $en, bool $dryRun): void
    {
        $targetPath = $this->catalogPath($ns, $locale);
        $metaPath = $this->metaPath($ns, $locale);
        $target = $this->load($targetPath);
        $meta = $this->loadMeta($metaPath);
        $wrote = 0;

        foreach ($strings as $key => $value) {
            $key = (string) $key;

            if (! array_key_exists($key, $en) || ! is_string($en[$key])) {
                $report['rejected']++;
                $report['unknown_count']++;
                $this->note($report['unknown'], ['namespace' => $ns, 'key' => $key]);
                $this->note($report['rejections'], ['locale' => $locale, 'namespace' => $ns, 'key' => $key, 'reason' => 'key not in the English namespace']);

                continue;
            }
            $english = $en[$key];

            if (! is_string($value) || $this->strip($value) === '') {
                $report['rejected']++;
                $this->note($report['rejections'], ['locale' => $locale, 'namespace' => $ns, 'key' => $key, 'reason' => 'empty value']);

                continue;
            }
            if ($this->norm($value) === $this->norm($english)) {
                $report['unchanged']++;

                continue;
            }

            $held = $target[$key] ?? null;
            $new = $this->strip($value);
            if (is_string($held) && $held === $new) {
                $report['same']++;

                continue;
            }

            $status = isset($meta->{$key}) && is_object($meta->{$key}) ? ($meta->{$key}->status ?? null) : null;
            $reason = null;
            if (is_string($status) && in_array($status, self::PROTECTED_STATUS, true)) {
                $reason = 'locked or human-reviewed (' . $status . ')';
            } else {
                $reason = $this->qa($english, $value, $script);
                if ($reason === null && ! $this->compilesVueI18n($value)) {
                    $reason = 'vue-i18n cannot compile';
                }
            }

            if ($reason !== null) {
                $report['rejected']++;
                $this->note($report['rejections'], ['locale' => $locale, 'namespace' => $ns, 'key' => $key, 'reason' => $reason]);
                if ($reason === 'placeholder mismatch' || $reason === 'laravel token mismatch') {
                    $report['placeholder_count']++;
                    $this->note($report['placeholders'], [
                        'namespace' => $ns, 'key' => $key,
                        'expected' => $this->tokens($english), 'found' => $this->tokens($value),
                    ]);
                }

                continue;
            }

            $hadTranslation = is_string($held) && $this->strip($held) !== '' && $this->norm($held) !== $this->norm($english);
            $report[$hadTranslation ? 'changed' : 'added']++;
            $report['accepted']++;

            if (! $dryRun) {
                $target[$key] = $new;
                if (! isset($meta->{$key}) || ! is_object($meta->{$key})) {
                    $meta->{$key} = new \stdClass();
                }
                $meta->{$key}->status = 'machine';
                $meta->{$key}->provider = 'ai-first-pass';
                $meta->{$key}->source = $file;
                $wrote++;
            }
        }

        // The English keys this file does not carry. Not an error: they stay as they are.
        foreach ($en as $key => $text) {
            if (is_string($text) && ! array_key_exists($key, $strings)) {
                $report['missing']++;
                $this->note($report['missing_keys'], ['namespace' => $ns, 'key' => (string) $key]);
            }
        }

        if ($wrote > 0 && ! $dryRun) {
            // The catalogue keeps the English key order; keys English does not have follow.
            $ordered = [];
            foreach ($en as $key => $_) {
                if (array_key_exists($key, $target)) {
                    $ordered[$key] = $target[$key];
                }
            }
            foreach ($target as $key => $val) {
                if (! array_key_exists($key, $ordered)) {
                    $ordered[$key] = $val;
                }
            }
            $this->writeFile($targetPath, $this->encodeFlat($ordered));
            $this->writeFile($metaPath, $this->encodeNested($meta));
            $report['written'] += $wrote;
        }
    }

    /**
     * Which namespace one package file belongs to, and its strings.
     * ui/<ns>.json and php/<code>.json are the package tree. A file with a
     * "_meta" block and a "strings" map is the retired chunk shape.
     *
     * @return array{0: string|null, 1: array<int|string, mixed>, 2: string|null}  namespace, strings, problem
     */
    private function identify(string $path, mixed $payload, string $locale): array
    {
        if (! is_array($payload)) {
            return [null, [], 'not a JSON object'];
        }
        if (isset($payload['strings'], $payload['_meta']) && is_array($payload['strings']) && is_array($payload['_meta'])) {
            $ns = $payload['_meta']['namespace'] ?? null;

            return is_string($ns) && $this->isCleanName($ns)
                ? [$ns, $payload['strings'], null]
                : [null, [], 'the file does not name its namespace'];
        }

        $parent = basename(dirname(str_replace('\\', '/', $path)));
        $stem = basename($path, '.json');
        if ($parent === 'ui') {
            return $this->isCleanName($stem) ? [$stem, $payload, null] : [null, [], 'not a namespace name'];
        }
        if ($parent === 'php') {
            // The file may still carry the name of the package it was translated from (php/en.json).
            return [self::LANG_NS, $payload, null];
        }

        // One file uploaded on its own has lost its folder. Its name still says what it is.
        if ($this->isCleanName($stem) && is_file($this->englishPath($stem)) && $stem !== self::LANG_NS) {
            return [$stem, $payload, null];
        }
        if ($stem === $locale || $stem === self::SOURCE_LOCALE) {
            return [self::LANG_NS, $payload, null];
        }

        return [null, [], 'not a package file (expected ui/<namespace>.json or php/<code>.json)'];
    }

    /**
     * Every .json file under a directory, in name order, or the one file.
     *
     * @return list<string>
     */
    private function gatherFiles(string $target): array
    {
        if (is_file($target)) {
            return [str_replace('\\', '/', $target)];
        }
        if (! is_dir($target)) {
            throw new InvalidArgumentException('no such file or directory: ' . $target);
        }

        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && strtolower($file->getExtension()) === 'json') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    // ── The checks on one string ─────────────────────────────────────────────

    /**
     * Why a translation is not admissible, or null when it is. The same rails
     * as qa() in scripts/i18n/translate_catalog.py.
     */
    public function qa(string $source, string $out, string $script = 'Latn'): ?string
    {
        $out = $this->strip($out);
        $mOut = $this->measure($out);
        $mSrc = $this->measure($source);
        if ($mOut === '') {
            return 'empty';
        }
        if ($this->sortedMatches(self::PLACEHOLDER, $source, 1) !== $this->sortedMatches(self::PLACEHOLDER, $out, 1)) {
            return 'placeholder mismatch';
        }
        if ($this->sortedMatches(self::LARAVEL_TOKEN, $source) !== $this->sortedMatches(self::LARAVEL_TOKEN, $out)) {
            return 'laravel token mismatch';
        }
        if ($this->sortedMatches(self::ID_TOKEN, $source) !== $this->sortedMatches(self::ID_TOKEN, $out)) {
            return 'ID token altered';
        }
        if ($this->sortedMatches(self::CITATION, $source) !== $this->sortedMatches(self::CITATION, $out)) {
            return 'citation altered';
        }
        if (count($this->sortedMatches(self::ESCAPED, $source)) !== count($this->sortedMatches(self::ESCAPED, $out))) {
            return 'escaped reserved character altered';
        }
        // Lane language-pack: a translation may keep the markup of the English text, never add to it.
        if ($this->addsMarkup($source, $out)) {
            return 'markup added';
        }

        $lenOut = mb_strlen($mOut, 'UTF-8');
        $lenSrc = mb_strlen($mSrc, 'UTF-8');
        if ($lenOut > max(60, $lenSrc * 4)) {
            return 'implausible length';
        }
        $floor = self::SHORT_FLOOR[$script] ?? self::SHORT_FLOOR_DEFAULT;
        if ($lenSrc >= 40 && $lenOut < $lenSrc * $floor) {
            return 'suspiciously short for ' . $script . '. Source content likely dropped ('
                . $lenOut . '/' . $lenSrc . ' chars, floor ' . rtrim(rtrim(number_format($floor, 2, '.', ''), '0'), '.') . ')';
        }
        if (in_array($script, self::NO_SENTENCE_PUNCTUATION, true)) {
            return null;
        }
        $srcN = (int) preg_match_all(self::TERMINATORS, $source);
        $outN = (int) preg_match_all(self::TERMINATORS, $out);
        $lossRatio = max($floor * 1.6, 0.35);
        if ($srcN >= 2 && $outN < $srcN && $lenOut < $lenSrc * $lossRatio) {
            return 'sentence count fell ' . $srcN . ' -> ' . $outN;
        }

        return null;
    }

    /**
     * A structural check that vue-i18n can compile the message: no stray
     * brace, no link sign with nothing after it. The full compile is
     * scripts/i18n/check.mjs.
     */
    public function compilesVueI18n(string $text): bool
    {
        $stripped = (string) preg_replace('/\{\'[^\']*\'\}/u', '', $text);
        $stripped = (string) preg_replace('/\{\s*[A-Za-z_$][\p{L}\p{N}_$]*\s*\}|\{\s*\d+\s*\}/u', '', $stripped);
        if (str_contains($stripped, '{') || str_contains($stripped, '}')) {
            return false;
        }

        return preg_match('/@[.:]\s*(?![\p{L}\p{N}_(])/u', $text) !== 1;
    }

    /**
     * Lane language-pack. True when the translation holds an HTML tag that the
     * English text does not hold, or more tags of one kind, or a script link
     * that the English text does not hold. Translated text is data: it must
     * never bring markup of its own into a page.
     */
    public function addsMarkup(string $source, string $out): bool
    {
        $count = static function (string $text): array {
            preg_match_all(self::MARKUP, $text, $m);
            $tally = [];
            foreach ($m[1] ?? [] as $tag) {
                $tag = strtolower((string) $tag);
                $tally[$tag] = ($tally[$tag] ?? 0) + 1;
            }

            return $tally;
        };
        $src = $count($source);
        foreach ($count($out) as $tag => $n) {
            if ($n > ($src[$tag] ?? 0)) {
                return true;
            }
        }
        $script = '/javascript\s*:|data\s*:\s*text\/html/i';

        return preg_match($script, $out) === 1 && preg_match($script, $source) !== 1;
    }

    /** True when the string has words to translate, not only tokens, citations and numbers. */
    public function hasTranslatableContent(string $text): bool
    {
        $masked = $text;
        foreach ([self::ESCAPED, self::ID_TOKEN, self::CITATION, self::PLACEHOLDER, self::LARAVEL_TOKEN] as $pattern) {
            $masked = (string) preg_replace($pattern, '[0]', $masked);
        }
        $remainder = (string) preg_replace('/\[\d+\]/', '', $masked);

        return preg_match('/\p{L}/u', $remainder) === 1;
    }

    /**
     * The {name} and :name tokens of one string, sorted, for the report.
     *
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        $found = [];
        foreach ($this->sortedMatches(self::PLACEHOLDER, $text, 1) as $name) {
            $found[] = '{' . $name . '}';
        }

        return array_merge($found, $this->sortedMatches(self::LARAVEL_TOKEN, $text));
    }

    /** @return list<string> */
    private function sortedMatches(string $pattern, string $text, int $group = 0): array
    {
        preg_match_all($pattern, $text, $m);
        $found = $m[$group] ?? [];
        sort($found, SORT_STRING);

        return array_values($found);
    }

    /** The form a length is counted on: composed, without combining marks and invisible marks. */
    private function measure(string $s): string
    {
        $composed = $this->nfc($s);
        $stripped = (string) preg_replace('/\p{Mn}/u', '', $composed);

        return (string) preg_replace(self::INVISIBLE, '', $stripped);
    }

    /** Composed and trimmed, so a different byte form of the same text is not read as a change. */
    private function norm(string $s): string
    {
        return $this->strip($this->nfc($s));
    }

    private function nfc(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if (is_string($n)) {
                return $n;
            }
        }

        return $s;
    }

    /** Trim every kind of white space at both ends, not only the ASCII kind. */
    private function strip(string $s): string
    {
        $out = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $s);

        return is_string($out) ? $out : trim($s);
    }

    // ── The README ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     */
    private function readme(string $locale, array $row, array $rows, array $totals, bool $source): string
    {
        $glossary = $source ? [] : $this->glossary($locale);
        $phpFile = 'php/' . $locale . '.json';

        $lines = [
            'CGA language package: ' . $row['name'] . ' (' . $locale . ')'
                . ($source ? ' - THE ENGLISH SOURCE MASTER' : ' - ' . $row['endonym']),
            'Exported ' . gmdate('Y-m-d H:i') . ' UTC',
            '',
            'LAYOUT (the same for every language, English included)',
            '  ui/<namespace>.json   the browser catalogues (vue-i18n): key -> text',
            '  ' . $phpFile . str_repeat(' ', max(1, 22 - strlen($phpFile))) . 'the server catalogue (Laravel __()): English line -> text',
            '  README.txt            this file',
            '',
            'CONTENT',
            '  Every file is COMPLETE: every key of the English source is present, in the English order.',
        ];
        if ($source) {
            $lines[] = '  This is the source: every value IS the English text. Nothing here is translated.';
            $lines[] = '  Strings: ' . $totals['strings'] . ' in ' . $totals['files'] . ' files.';
        } else {
            $lines[] = '  A value that is still English is a string this language does not have yet.';
            $lines[] = '  Strings: ' . $totals['strings'] . ' total | translated ' . $totals['translated']
                . ' | to translate ' . $totals['to_translate'] . ' | copy verbatim ' . $totals['verbatim']
                . ' (citations, ID tokens, placeholder-only lines)';
        }

        $lines[] = '';
        $lines[] = 'HOW TO TRANSLATE';
        foreach ($this->instructions((string) $row['name'], (string) $row['endonym'], (string) $row['dir'], $source) as $ln) {
            $lines[] = '  ' . $ln;
        }

        if ($glossary !== []) {
            ksort($glossary, SORT_STRING);
            $lines[] = '';
            $lines[] = 'GLOSSARY (settled terms: use these renderings)';
            foreach ($glossary as $term => $val) {
                $lines[] = '  ' . $term . ' -> ' . $val;
            }
        }

        $lines[] = '';
        $lines[] = 'FILES';
        $pad = str_repeat(' ', 34);
        foreach ($rows as $r) {
            $c = $r['counts'];
            $stat = $source
                ? 'strings ' . $c['strings']
                : 'strings ' . $c['strings'] . ' | translated ' . $c['translated'] . ' | to translate ' . $c['to_translate'] . ' | verbatim ' . $c['verbatim'];
            $lines[] = '  ' . str_pad((string) $r['file'], 34) . ' ' . $stat;
            $lines[] = '  ' . $pad . ' ' . $r['surface'];
            if ($r['used_by'] !== []) {
                $lines[] = '  ' . $pad . ' used by: ' . implode(', ', array_slice($r['used_by'], 0, 8))
                    . (count($r['used_by']) > 8 ? ' ...' : '');
            }
        }

        $lines[] = '';
        $lines[] = 'RETURN';
        $lines[] = '  Import the whole zip, or any one file from it, on /system/translations, addressed to ' . $row['name'] . '.';
        $lines[] = '  Values left in English are skipped as untranslated. A value that drops a placeholder,';
        $lines[] = '  an ID token or a citation is rejected with the reason. Nothing is written before you confirm.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * The rules for a translator, a person or a model. Self-contained.
     *
     * @return list<string>
     */
    private function instructions(string $language, string $native, string $direction, bool $source): array
    {
        if ($source) {
            $head = [
                'This is the English SOURCE package of the Cosmopolitan Governance App: every '
                    . 'translatable user-interface string, in the same file layout every language package uses.',
                'Translate only the values (the right-hand side of every key) in each ui/ and php/ '
                    . 'file into the language you were asked for, and import the result under that language. Rules, all mandatory:',
            ];
            $glossaryLine = '6. Use the settled glossary (the GLOSSARY section of README.txt). When an English '
                . 'term there appears, use its rendering in your target language.';
        } else {
            $head = [
                'You are translating user-interface strings for the Cosmopolitan Governance App into '
                    . $language . ' (' . $native . ').',
                'Translate only the values (the right-hand side of every key) in each ui/ and php/ '
                    . 'file. A value still in English is one this language does not have yet. Rules, all mandatory:',
            ];
            $glossaryLine = '6. Use the settled glossary (the GLOSSARY section of README.txt). When an English '
                . 'term there appears, use its ' . $language . ' rendering.';
        }

        $lines = array_merge($head, [
            '1. Keep every key exactly as written. Do not add, remove, reorder, or rename keys.',
            '2. Keep every {placeholder} token unchanged. Same name, same braces.',
            '3. Never translate ID tokens such as F-LEG-017, R-09, WF-SYS-03, or CLK-06. Copy them verbatim.',
            "4. Never translate article citations such as Art. II §2 or Art. V §1\u{2013}2. Copy them verbatim.",
            '5. Keep HTML tags, markdown, and vue-i18n syntax unchanged. The pipe | separates '
                . "plural forms, @:key links a message, and {'{'} escapes a literal brace.",
            $glossaryLine,
            '7. Keep the tone plain, precise, and non-bureaucratic. Short sentences.',
            '8. Return each file as the same JSON object, every key present, values translated. No prose. No code fences.',
        ]);
        if ($direction === 'rtl' && ! $source) {
            $lines[] = '9. ' . $language . ' is written right-to-left. Return natural right-to-left text; do not reorder the placeholders.';
        }

        return $lines;
    }

    /**
     * The settled terms for one language, from glossary/term-base.json.
     *
     * @return array<string, string>
     */
    private function glossary(string $locale): array
    {
        $out = [];
        foreach ($this->load($this->i18nDir . '/glossary/term-base.json') as $term => $val) {
            $term = (string) $term;
            if (str_starts_with($term, '_') || ! is_array($val)) {
                continue;
            }
            if (! empty($val['do_not_translate'])) {
                $out[$term] = $term;

                continue;
            }
            $rendering = $val['translations'][$locale] ?? null;
            if (is_string($rendering) && $rendering !== '') {
                $out[$term] = $rendering;
            }
        }

        return $out;
    }

    /**
     * The pages and components that own a namespace, from the extraction
     * record meta/en/<ns>.json. One small file read, never a walk of the source.
     *
     * @return list<string>
     */
    private function usedBy(string $ns): array
    {
        $files = [];
        foreach ($this->load($this->metaPath($ns, self::SOURCE_LOCALE)) as $entry) {
            if (is_array($entry) && ! empty($entry['file']) && is_string($entry['file'])) {
                $files[str_replace('\\', '/', $entry['file'])] = true;
            }
        }
        $names = array_map('strval', array_keys($files));
        sort($names, SORT_STRING);

        return $names;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** @return array{name:string, endonym:string, dir:string, script:string} */
    private function registryRow(string $locale): array
    {
        $all = $this->registry ?? (array) config('locales.locales', []);
        $row = is_array($all[$locale] ?? null) ? $all[$locale] : [];

        return [
            'name' => (string) ($row['name'] ?? $locale),
            'endonym' => (string) ($row['endonym'] ?? $row['name'] ?? $locale),
            'dir' => (string) ($row['dir'] ?? 'ltr'),
            'script' => (string) ($row['script'] ?? 'Latn'),
        ];
    }

    /** A locale code is letters, digits and hyphens only. It becomes a folder name. */
    private function assertLocaleCode(string $locale): void
    {
        if (preg_match('/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/', $locale) !== 1) {
            throw new InvalidArgumentException('not a locale code: ' . $locale);
        }
    }

    /** A namespace name is letters, digits, underscore and hyphen only. It becomes a file name. */
    private function isCleanName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $name) === 1;
    }

    /**
     * Add one row to a detail list, up to DETAIL_LIMIT rows.
     *
     * @param  list<array<string, mixed>>  $list
     * @param  array<string, mixed>  $row
     */
    private function note(array &$list, array $row): void
    {
        if (count($list) < self::DETAIL_LIMIT) {
            $list[] = $row;
        }
    }

    /** A file name from an upload can hold bytes that are not UTF-8. The report must stay valid JSON. */
    private function cleanText(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }

    /** The status file as an object tree, so an empty entry stays an object when it is written back. */
    private function loadMeta(string $path): \stdClass
    {
        if (! is_file($path)) {
            return new \stdClass();
        }
        $decoded = json_decode((string) file_get_contents($path));

        return $decoded instanceof \stdClass ? $decoded : new \stdClass();
    }

    /**
     * A flat key -> text map as JSON: two-space indent, real characters, one
     * line feed at the end. The same bytes Python's json.dumps(indent=2,
     * ensure_ascii=False) writes.
     *
     * @param  array<int|string, mixed>  $map
     */
    private function encodeFlat(array $map): string
    {
        if ($map === []) {
            return "{}\n";
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;
        $rows = [];
        foreach ($map as $key => $value) {
            $rows[] = '  ' . json_encode((string) $key, $flags) . ': ' . json_encode($value, $flags);
        }

        return "{\n" . implode(",\n", $rows) . "\n}\n";
    }

    /** A nested tree as JSON with a two-space indent and one line feed at the end. */
    private function encodeNested(\stdClass $tree): string
    {
        $json = (string) json_encode(
            $tree,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS,
        );
        // PHP indents by four spaces. The catalogues use two.
        $json = (string) preg_replace_callback(
            '/^(?: {4})+/m',
            static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[0]), 2)),
            $json,
        );

        return $json . "\n";
    }

    /** Write a file through a temporary file, so a killed job never leaves half a catalogue. */
    private function writeFile(string $path, string $bytes): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $bytes) === false) {
            throw new \RuntimeException('could not write ' . $path);
        }
        // The new file keeps the mode of the file it replaces, so the desk can still edit it.
        $mode = is_file($path) ? @fileperms($path) : false;
        @chmod($tmp, $mode !== false ? ($mode & 0777) : 0664);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('could not write ' . $path);
        }
    }
}
