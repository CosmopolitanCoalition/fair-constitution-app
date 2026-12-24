<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * W-0575 - a clean install, as a person meets it. Two faults and rules of the first run on a box:
 * the database of a slow disk gets the time it needs, and the installer asks for no node size.
 */
class CleanInstallTest extends TestCase
{
    /** The text of the postgres service of one compose file. */
    private function postgres(string $file): string
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents(base_path($file)));
        $this->assertSame(1, preg_match('/^  postgres:\n((?:(?:    .*|\s*)\n)+)/m', $text, $m), $file.' has a postgres service.');

        return $m[1];
    }

    public function test_the_first_database_start_on_a_slow_disk_is_not_counted_as_a_failure(): void
    {
        foreach (['docker-compose.yml', 'docker-compose.light.yml'] as $file) {
            // Seen on Voyager on 2026-12-22: ten tries of five seconds ended before the database
            // files were made, so the first run of the installer stopped with an error.
            $this->assertSame(1, preg_match('/^      start_period: (\d+)s$/m', $this->postgres($file), $m), $file.' gives the first start time.');
            $this->assertGreaterThanOrEqual(600, (int) $m[1], $file);
        }
    }

    public function test_the_installer_asks_no_question_about_the_size_of_the_node(): void
    {
        $text = (string) file_get_contents(base_path('get-started.sh'));

        // Three places ask. system_change_ok: a yes or no for a change of the system. choose_language: the
        // language of the lines, on a first install that has them in more than one language.
        // choose_map_data (W-0793): a light install at a terminal may leave the map data out.
        preg_match_all('/\$\(ask "/', $text, $asks);
        $this->assertCount(3, $asks[0]);
        $this->assertSame(1, substr_count($text, '$(ask "$(txt S0_1_language_ask "'));
        $this->assertSame(1, preg_match('/^choose_map_data\(\) \{.*?^\}/ms', $text, $map));
        $this->assertStringContainsString("if [ \"\$kind\" = \"light\" ]; then\n    if [ \"\$FIRST_RUN\" = \"1\" ] && [ -z \"\$MAP_DATA\" ] && has_tty; then\n      ans=\"\$(ask \"\$(txt S0_1_map_data_ask", $map[0]);
        $this->assertStringContainsString('ans="$(ask "$1 [Y/n] " "${CGA_SYSTEM_CHANGES:-yes}")"', $text);

        // And no text a person reads there names a size or a kind to choose.
        preg_match_all('/system_change_ok "\$\(txt \S+ "([^"]*)/', $text, $questions);
        $this->assertNotEmpty($questions[1]);
        foreach ($questions[1] as $question) {
            $this->assertDoesNotMatchRegularExpression('/\b(node size|size of (the|this) node|small|medium|large)\b/i', $question);
        }
    }
}
