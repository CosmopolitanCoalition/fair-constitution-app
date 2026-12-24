<?php

namespace Tests\Unit;

use App\Services\Assistant\Voice\VoiceFailures;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The sentences the room voice loop says by itself are entries of the catalogue, and the node serves
 * them in the language of the person with the spoken words (GET assistant/flows). The loop keeps
 * the English for the time it has not reached the node (voice-assistant/statecraft_voice/lines.py).
 */
class SpokenLoopLinesTest extends TestCase
{
    public function test_the_loop_and_the_catalogue_hold_the_same_sentences(): void
    {
        $python = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/lines.py'));
        $this->assertSame(1, preg_match('/^ENGLISH = \{\n(.*?)^\}/ms', str_replace("\r\n", "\n", $python), $block));
        preg_match_all('/^    "([a-z0-9_]+)": "([^"]+)",$/m', $block[1], $m);
        $loop = array_combine($m[1], $m[2]);
        $this->assertSame(substr_count(trim($block[1]), "\n") + 1, count($loop), 'Every line of the list is read.');

        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow.json')), true);
        $catalogue = [];
        foreach ($en as $key => $text) {
            if (str_starts_with($key, 'spoken_loop_')) {
                $catalogue[substr($key, strlen('spoken_loop_'))] = $text;
            }
        }
        ksort($loop);
        ksort($catalogue);
        $this->assertSame($loop, $catalogue);
        $this->assertEqualsCanonicalizing(array_keys($loop), SpokenLexicon::LOOP);
    }

    public function test_the_node_serves_the_sentences_and_the_clock_in_the_language(): void
    {
        $dir = storage_path('framework/testing/loop-lines-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir.'/de');
        File::copyDirectory(resource_path('js/i18n/locales/en'), $dir.'/en');
        File::put($dir.'/de/c_flow.json', (string) json_encode(['spoken_loop_miss' => 'MISS DE']));
        try {
            $served = SpokenLexicon::for('de', new SpokenWords($dir))->served();
            $this->assertSame('MISS DE', $served['say']['miss']);
            // A sentence that language does not hold yet is served in English, not left out.
            $this->assertSame('I heard nothing to write down.', $served['say']['dictate_empty']);
            $this->assertSame(24, $served['clock']['hours']);
            $this->assertSame('Montag', $served['clock']['days'][0]);
            $this->assertCount(12, $served['clock']['months']);
        } finally {
            File::deleteDirectory($dir);
        }

        $en = SpokenLexicon::for('en')->served();
        foreach (VoiceFailures::SENTENCES as $code => $text) {
            $this->assertSame($text, $en['say']['fault_'.$code]);
        }
        $this->assertSame([12, 'A M', 'P M', 'Monday', 'January'], [$en['clock']['hours'], $en['clock']['am'], $en['clock']['pm'], $en['clock']['days'][0], $en['clock']['months'][0]]);
    }
}
