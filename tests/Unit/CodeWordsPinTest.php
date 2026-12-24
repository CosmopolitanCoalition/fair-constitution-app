<?php

namespace Tests\Unit;

use App\Support\CodeWords;
use Tests\Support\CatalogueValue;
use Tests\Support\ServerText;
use Tests\TestCase;

/**
 * Wave R: a stored code is never shown as English words made on the spot.
 *
 * `str_replace('_', ' ', $code)` turns `worker_cooperative` into words that no catalogue holds, so
 * the reader of another language sees English. The code goes through App\Support\CodeWords,
 * StatusWords or SettingLabels, and the words of each known code have an English entry.
 *
 * When this test fails after new code joined: send the code through CodeWords::of() and name its
 * list of codes in CodeWords::lists(), then run `php scripts/i18n/server_text.php --write`.
 *
 * Reads files only. No database. No translation is made.
 */
class CodeWordsPinTest extends TestCase
{
    /** A line that makes words from a code with no call on the line. */
    private const LINE = '/str_replace\(\s*(?:\[\s*)?\'_\'\s*(?:,\s*\'[^\']*\'\s*\])?,\s*(?:\[\s*)?\' \'/';

    /**
     * A call on the same line: the words go to the reader through it. A plain __() on the line is
     * no proof: in __('... :value.', ['value' => str_replace('_', ' ', $code)]) the value stays English.
     */
    private const CALL = '/CodeWords::|StatusWords::|SettingLabels::/';

    /** The lines that stay: "path#a part of the line" => why. Text for a reader is not a reason. */
    private const ALLOWED = [
        'app/Support/CodeWords.php#$words = trim(' => 'The owner of the rule: the next lines pass the words to the call.',
        'app/Support/StatusWords.php#return __(self::WORDS' => 'The owner of the words of a state: the whole answer goes into the call.',
        'app/Support/SettingLabels.php#return __(self::NAMES' => 'The owner of the names of the settings: the whole answer goes into the call.',
        'app/Services/ConstitutionalValidator.php#targetdomain' => 'A hardened file: boxes compare the mark of its exact text (ConstitutionalVersionService). The value is the code the person sent.',
        'app/Models/Election.php#default ' => 'The answer for a kind the list does not know. Every reader of kindLabel() passes the answer to the call.',
        'app/Services/Institutions/InstitutionOpenings.php#Institution opened' => 'The title of a public record. The record holds one language and the record translation serves it.',
        'app/Services/Institutions/InstitutionOpenings.php#str_replace(\'_\', \' \', $institution),' => 'The body of the same public record.',
        'app/Services/Legislature/MinutesDraftBuilder.php#default => str_replace' => 'The draft of the minutes, a public record in one language.',
        'app/Services/Legislature/MinutesDraftBuilder.php#Motion by ' => 'The draft of the minutes, a public record in one language.',
        'app/Services/Legislature/MinutesDraftBuilder.php#Act adopted: ' => 'The draft of the minutes, a public record in one language.',
        'app/Services/Watches/WatchSources.php#entity_id' => 'The id of a device in Home Assistant, used as its name when it has none. It is a name, not a code of this program.',
        'app/Support/SpokenCodes.php#return __(self::WORDS' => 'The owner of the words of a code inside a spoken sentence: the whole answer goes into the call.',
        'app/Services/Assistant/Modes/ModeBook.php#$name = ucfirst(' => 'The stored name of a mode a person made with a key and no name. It is the key the person typed.',
        'app/Services/Assistant/ModuleDocs.php#$out[$id] ??=' => 'Writes the documents under docs/, which are in English.',
        'app/Services/Assistant/PersonalActs.php#$want = str_replace(' => 'Recognition: the words a person said are compared with the list of settings. Nothing is shown.',
        'app/Services/Display/ScreenLayouts.php#Integrations::base($provider)' => 'Recognition: a name a person can say for a connected service. Nothing is shown.',
        'app/Services/Routines/Routines.php#SpokenTasks::words(str_replace' => 'Recognition: the id of a scene is compared with the name that was said. Nothing is shown.',
        'app/Http/Controllers/SetupController.php#ucwords(' => 'A step name on the map data build page of the box operator, which the page scan leaves out too.',
    ];

    public function test_no_line_shows_a_stored_code_as_english_words(): void
    {
        $open = [];
        $used = [];
        $seen = 0;
        foreach (ServerText::files(base_path()) as $path => $file) {
            // The command line, the developer tools, and the folders of the other lanes of wave R.
            if (! str_starts_with($path, 'app/') || ServerText::waits($path) || preg_match('#^app/(Console/|Services/(Demo|Dev)/|Http/Controllers/Dev/)#', $path)) {
                continue;
            }
            foreach (explode("\n", (string) file_get_contents($file)) as $i => $line) {
                if (! preg_match(self::LINE, $line) || preg_match(self::CALL, $line)) {
                    continue;
                }
                $seen++;
                foreach (array_keys(self::ALLOWED) as $place) {
                    [$allowedPath, $part] = explode('#', $place, 2);
                    if ($allowedPath === $path && str_contains($line, $part)) {
                        $used[$place] = true;

                        continue 2;
                    }
                }
                $open[] = $path.':'.($i + 1).'  '.trim($line);
            }
        }
        $this->assertSame([], $open, "Send the code through App\\Support\\CodeWords::of():\n".implode("\n", $open));
        $this->assertGreaterThan(5, $seen, 'The scan reads the server code.');
        foreach (self::ALLOWED as $place => $reason) {
            $this->assertGreaterThan(20, strlen($reason), $place);
            $this->assertArrayHasKey($place, $used, 'An allowed line that no longer exists: take it out. '.$place);
        }
    }

    public function test_the_scan_knows_the_line(): void
    {
        foreach (["'label' => str_replace('_', ' ', \$s),", "return ucfirst(str_replace('_', ' ', (string) \$vote->vote_type));", "\$a = str_replace(['_', '-'], ' ', \$k);", "\$a = str_replace(['_', '-'], [' ', ' '], \$k);"] as $line) {
            $this->assertMatchesRegularExpression(self::LINE, $line);
        }
        foreach (["\$a = str_replace('_', '-', \$k);", "\$a = str_replace(' ', '_', \$k);"] as $line) {
            $this->assertDoesNotMatchRegularExpression(self::LINE, $line);
        }
        $this->assertMatchesRegularExpression(self::CALL, "'label' => \\App\\Support\\CodeWords::of(\$s),");
        $this->assertDoesNotMatchRegularExpression(self::CALL, "__('This case is :value.', ['value' => str_replace('_', ' ', \$case->status)])", 'A value inside a translated sentence is still English.');
    }

    public function test_the_words_of_each_known_code_have_an_english_entry(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $lists = CodeWords::lists();
        $this->assertNotEmpty($lists);
        foreach ($lists as $name => $codes) {
            $this->assertNotEmpty($codes, $name);
            foreach ($codes as $code) {
                $words = str_replace('_', ' ', (string) $code);
                $words = str_ends_with($name, '+') ? ucfirst($words) : $words;
                $this->assertTrue(CatalogueValue::fits($words, $catalogue[$words] ?? null), $name.': '.$words);
                $this->assertSame($words, CodeWords::of((string) $code, str_ends_with($name, '+')), 'English is the code in words.');
            }
        }
        foreach (array_keys((array) config('constitution.vote_types')) as $type) {
            $words = ucfirst(str_replace('_', ' ', (string) $type));
            $this->assertTrue(CatalogueValue::fits($words, $catalogue[$words] ?? null), 'vote type: '.$words);
        }
    }
}
