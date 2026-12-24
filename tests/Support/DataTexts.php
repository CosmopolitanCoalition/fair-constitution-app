<?php

namespace Tests\Support;

use App\Services\Assistant\ToolCatalog;
use App\Services\Node\Bundles;
use App\Services\Routines\Pack\RoutinePack;
use App\Services\Workouts\ExerciseCatalogue;

/**
 * Wave R: the text a person reads or hears that stands in data and not in a sentence of the code. The
 * scanner of ServerText finds sentences; a name, a heading or a list of muscles in a table is
 * no sentence, so each table is read here, field by field.
 *
 * Two users: tests/Unit/DataTextTest.php (every text has an English entry) and
 * `php scripts/i18n/server_text.php --write` (adds the entries). Nothing is translated here.
 */
final class DataTexts
{
    /** Every text => the table it stands in. @return array<string, string> */
    public static function all(string $root): array
    {
        $out = [];
        foreach (self::tables($root) as $table => $texts) {
            foreach ($texts as $text) {
                if (is_string($text) && trim($text) !== '') {
                    $out[$text] ??= $table;
                }
            }
        }

        return $out;
    }

    /** @return array<string, list<mixed>> */
    public static function tables(string $root): array
    {
        $rows = ExerciseCatalogue::all();

        return [
            'exercise library' => [...array_column($rows, 'name'), ...array_column($rows, 'muscles'), ...array_column($rows, 'equipment'), ...array_column($rows, 'description')],
            'routine templates' => self::routines($root),
            'router list' => self::routers($root),
            'install check' => self::under(require $root.'/config/bundle_check.php', ['sentences', 'label', 'levels', 'parts']),
            'powers' => self::under(require $root.'/config/constitution/powers.php', ['name', 'description']),
            'bundles' => self::under(Bundles::CATALOG, ['name', 'note', 'why', 'keeps']),
            'assistant tools' => self::under([ToolCatalog::TOOLKITS, (new \ReflectionClassConstant(ToolCatalog::class, 'TOOLS'))->getValue()], ['name', 'note', 'does', 'reads', 'writes']),
            'place menu' => self::placeMenu($root),
        ];
    }

    /** @return list<string> */
    private static function routines(string $root): array
    {
        $out = [];
        foreach (glob($root.'/resources/routine_pack/*.json') ?: [] as $file) {
            array_push($out, ...RoutinePack::texts(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)));
        }

        // The default of a placeholder that is a word (the name of a device) is shown first in the form.
        array_push($out, ...RoutinePack::defaultTexts());

        return $out;
    }

    /** @return list<string> the names, steps, notes and stand-ins of the router list, without the names of products */
    private static function routers(string $root): array
    {
        $data = json_decode((string) file_get_contents($root.'/resources/reach/routers.json'), true, flags: JSON_THROW_ON_ERROR);
        $out = array_values($data['fallbacks']);
        foreach ($data['entries'] as $e) {
            array_push($out, $e['name'], ...array_merge(...array_values($e['steps'])), ...$e['notes']);
        }

        // The same rule as App\Support\Words: pfSense is a name, not a text.
        return array_values(array_filter($out, fn ($t) => preg_match('/^[^a-z]*[A-Z]|\s/', $t) === 1));
    }

    /** Every text under one of the keys, at any depth. @return list<string> */
    private static function under(array $value, array $keys, bool $inside = false): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $hit = $inside || in_array($key, $keys, true);
            if (is_array($item)) {
                array_push($out, ...self::under($item, $keys, $hit));
            } elseif ($hit && is_string($item) && preg_match('/^[^a-z]*[A-Z]|\s/', $item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * The menu of a place names its words in calls of two small functions ($link and $muted), which put
     * them through __(). The first word of a call is its key, the fourth of $link is an address.
     *
     * @return list<string>
     */
    private static function placeMenu(string $root): array
    {
        preg_match_all('/\$(link|muted)\((\'.*)$/m', (string) file_get_contents($root.'/app/Support/JurisdictionContext.php'), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, , $args]) {
            preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'/', $args, $texts);
            foreach (array_slice($texts[1], 1) as $text) {
                // An address, the key of an array, the name of a picture: no text.
                if (preg_match('/[\/?=]/', $text) || ! preg_match('/^[A-Z]|\s|^(seated|forming)$/', $text)) {
                    continue;
                }
                $out[] = stripslashes($text);
            }
        }

        return $out;
    }
}
