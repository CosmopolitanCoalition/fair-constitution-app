<?php

namespace Tests\Feature;

use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceLicences;
use Tests\TestCase;

/**
 * Statecraft is given away. So every voice it names has a licence that lets anybody pass it on, and the list of
 * those licences is one file that the app and the installer read (operator order 2026-12-27).
 */
class VoiceLicencesTest extends TestCase
{
    public function test_every_voice_the_app_or_the_installer_names_has_a_licence_row(): void
    {
        $names = array_merge(SpeechStyle::voiceNames(), array_values(LanguageVoices::VOICES));
        preg_match_all("/printf '([a-z]{2}_[A-Z]{2}-\w+-\w+)'/", (string) file_get_contents(base_path('scripts/install/light_lib.sh')), $m);
        $this->assertCount(2, $m[1], 'the installer chooses one of two voices');
        preg_match('/VOICE_PIPER_VOICE:-([^}]+)}/', (string) file_get_contents(base_path('docker-compose.voice-assistant.yml')), $c);
        preg_match("/VOICE_PIPER_VOICE', '([^']+)'/", (string) file_get_contents(base_path('config/assistant.php')), $d);
        $rows = VoiceLicences::rows();
        foreach (array_merge($names, $m[1], [$c[1], $d[1]]) as $name) {
            $this->assertArrayHasKey($name, $rows, $name);
            $this->assertFalse(VoiceLicences::withdrawn($name), $name);
        }
        $this->assertSame($c[1], $d[1], 'the app and the speech service name the same standard voice');
    }

    public function test_each_row_names_a_licence_that_allows_copies_and_the_page_that_says_so(): void
    {
        foreach (VoiceLicences::rows() as $name => $r) {
            $this->assertMatchesRegularExpression('/^(CC0|Public domain|CC BY\b|Own licence:|Free for )/', $r['licence'], $name);
            $this->assertDoesNotMatchRegularExpression('/-ND\b|research|unknown|see /i', $r['licence'], $name);
            $this->assertMatchesRegularExpression('#^https?://\S+$#', $r['source'], $name);
            $this->assertContains($r['built_on'], ['', 'rdh', 'hifi_tts_92', 'ryan'], $name.' is built on a voice that may be passed on');
        }
    }

    public function test_a_withdrawn_voice_is_not_spoken_with_and_a_kept_one_is(): void
    {
        foreach (['en_US-lessac-high', 'en_US-lessac-medium', 'en_GB-alan-medium', 'en_GB-alan-low', 'da_DK-talesyntese-medium', 'ka_GE-natia-medium', 'zh_CN-huayan-medium'] as $v) {
            $this->assertTrue(VoiceLicences::withdrawn($v), $v);
        }
        foreach (['en_US-ljspeech-high', 'en_GB-northern_english_male-medium', 'no_NO-talesyntese-medium', 'my_own-voice-high'] as $v) {
            $this->assertFalse(VoiceLicences::withdrawn($v), $v);
        }
    }
}
