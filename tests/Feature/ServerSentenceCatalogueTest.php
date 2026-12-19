<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Wave V7, lane people (W-0778): every server sentence of the setup, household, invite, link,
 * room and node code is in the English server catalogue (lang/en.json). The language packages
 * are made from that catalogue (scripts/i18n/export_master.py), so a sentence that is not in it
 * is never translated.
 *
 * Reads files only. No database.
 */
class ServerSentenceCatalogueTest extends TestCase
{
    /** The folders and files whose __() sentences must be in the catalogue. */
    private const PLACES = [
        'app/Services/Setup', 'app/Services/Household', 'app/Services/Invites', 'app/Services/Links', 'app/Services/Rooms', 'app/Services/Node',
        'app/Http/Controllers/Setup', 'app/Http/Controllers/Rooms', 'app/Http/Controllers/Node', 'app/Http/Controllers/Invites', 'routes/setup_v2',
        'app/Http/Controllers/Personal/HouseholdController.php', 'app/Services/Notifications/AppNotificationService.php', 'app/Services/Notifier/NoticeBridge.php',
    ];

    /**
     * Files outside PLACES whose sentences reach __() through a variable in PLACES: the setup steps
     * translate what saveBasemap() and Routines::save() return.
     */
    private const SOURCES = ['app/Services/Atlas/AtlasSettings.php', 'app/Services/Routines/Routines.php'];

    /**
     * A sentence written as plain text and translated later through a variable: a refuse('...')
     * sentence, or one that is returned or set (return '...', $why = '...', 'key' => '...',
     * a ?? '...' or a ? '...' : '...'). It starts with a capital letter, holds a space and ends
     * with a full stop, a question mark or an exclamation mark.
     */
    private const LITERAL = '/(?:\breturn|=>|\?\?|[=?:]|\brefuse\((?:\$request,\s*)?)\s*\'([A-Z](?:[^\'\\\\]|\\\\.)*[.?!])\'\s*[;,)]/';

    /** @return array<string, string> sentence => the file it is in */
    private function sentences(): array
    {
        $pattern = '/(?<![A-Za-z0-9_>:$])(?:__|trans_choice)\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\$]|\\\\.)*)")\s*[,)]/s';
        $out = [];
        foreach ([...self::PLACES, ...self::SOURCES] as $place) {
            $path = base_path($place);
            $files = is_dir($path)
                ? iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)))
                : [new \SplFileInfo($path)];
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $found, PREG_SET_ORDER);
                foreach ($found as $m) {
                    $double = isset($m[2]) && $m[2] !== '';
                    $text = $double ? $m[2] : preg_replace('/\\\\([\\\\\'])/', '$1', $m[1]);
                    // A group key (validation.required) and a double-quoted text with escapes are not sentences of the catalogue.
                    if ($text === '' || preg_match('/^[a-z_]+(\.[a-z0-9_]+)+$/', $text) || ($double && str_contains($text, '\\'))) {
                        continue;
                    }
                    $out[$text] ??= $place;
                }
                // Sentences that reach __() through a variable (refuse($why), __($problem)).
                preg_match_all(self::LITERAL, (string) file_get_contents($file->getPathname()), $found, PREG_SET_ORDER);
                foreach ($found as $m) {
                    $text = preg_replace('/\\\\([\\\\\'])/', '$1', $m[1]);
                    if (str_contains($text, ' ')) {
                        $out[$text] ??= $place;
                    }
                }
            }
        }

        return $out;
    }

    public function test_every_server_sentence_of_the_setup_lanes_is_in_the_english_catalogue(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $sentences = $this->sentences();
        $this->assertGreaterThan(100, count($sentences), 'The scan finds the sentences.');
        $this->assertArrayHasKey('Household invitation', $sentences);
        // A sentence that reaches __() only through a variable is found too.
        $this->assertArrayHasKey('This box does not know its home-network address.', $sentences);
        $this->assertArrayHasKey('Enter an address such as https://box.example.org.', $sentences);

        $missing = array_diff_key($sentences, $catalogue);
        $this->assertSame([], $missing, 'Add each sentence to lang/en.json, with the English text as its own value.');
    }

    /**
     * Each sentence has English text in the catalogue. The English value may reword the key: the
     * catalogue says box where a person reads it and uses plain punctuation (commits 847c53c2a and
     * 1dd7ace16 changed those values on purpose), so the key stays the stable id of the sentence.
     */
    public function test_the_english_catalogue_holds_each_sentence_as_its_own_value(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($this->sentences()) as $sentence) {
            $value = $catalogue[$sentence] ?? null;
            $this->assertIsString($value, $sentence);
            $this->assertNotSame('', trim($value), $sentence);
            // The placeholders of the sentence survive the rewording.
            preg_match_all('/:[a-z_]+/', $sentence, $want);
            preg_match_all('/:[a-z_]+/', $value, $have);
            $this->assertEqualsCanonicalizing(array_unique($want[0]), array_unique($have[0]), $sentence);
        }
    }
}
