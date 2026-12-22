<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Setup flow W-0770 and W-0771: the installers for a blank machine.
 *
 * The terminal text of the install steps is kept in one file, scripts/install/setup_text.env.
 * get-started.sh and scripts/install/light-install.sh print each line through txt KEY "fallback".
 * The fallback stays in the script, because the Docker check runs before the code is downloaded,
 * so this class checks that each fallback is the same text as its line in the file.
 *
 * Wave V2 (W-0770, W-0771, W-0793): get-started.ps1 prints every line through Txt KEY FALLBACK from
 * the same file, the light installer prints its step lines through txt, get-started.sh prints the
 * earlyoom, boot check, host service and memory table lines through txt, and the last lines name
 * the Docker guide in the app (<box address>/learn?guide=docker).
 *
 * It also reads the Windows installer, the light installer and the Docker guide, and runs the two
 * shell harnesses (tests/deploy/test_host_units.sh, tests/deploy/test_get_started_contracts.sh)
 * the way PostgresHostSettingsTest runs its harness. Those are skipped when no POSIX shell exists.
 * No container, no database, no network.
 */
class SetupInstallerTextTest extends TestCase
{
    private const GUIDE_URL = 'https://github.com/CosmopolitanCoalition/fair-constitution-app/blob/main/docs/guides/install/docker.md';

    private function repo(): string
    {
        return dirname(__DIR__, 2);
    }

    private function read(string $rel): string
    {
        $path = $this->repo().'/'.$rel;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @return array<string, string> KEY => text of setup_text.env, the format App\Support\SetupTerminalText reads */
    private function textFile(): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', $this->read('scripts/install/setup_text.env')) as $line) {
            $trim = ltrim($line);
            if ($trim === '' || str_starts_with($trim, '#')) {
                continue;
            }
            $at = strpos($line, '=');
            $this->assertNotFalse($at, "A line with no '=': $line");
            $key = trim(substr($line, 0, $at));
            $this->assertArrayNotHasKey($key, $out, "The key $key is in the file twice.");
            $out[$key] = substr($line, $at + 1);
        }

        return $out;
    }

    /**
     * Every txt KEY "fallback" call of a script, as [key, fallback text]. A double-quoted fallback
     * may escape a character with a backslash; a single-quoted one is literal.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function txtCalls(string $script): array
    {
        preg_match_all('/\btxt\s+(S0_[01]_[A-Za-z0-9_]+)\s+(?:"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\')/', $script, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $row) {
            $text = isset($row[3]) && $row[3] !== '' ? $row[3] : (string) preg_replace('/\\\\(.)/', '$1', $row[2]);
            $out[] = [$row[1], $text];
        }

        return $out;
    }

    /**
     * Every Txt 'KEY' 'fallback' call of get-started.ps1, as [key, fallback text]. A PowerShell
     * single-quoted string writes a quote mark as two.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function psTxtCalls(string $script): array
    {
        preg_match_all("/\\bTxt\\s+'(S0_[01]_[A-Za-z0-9_]+)'\\s+'((?:[^']|'')*)'/", $script, $m, PREG_SET_ORDER);

        return array_map(fn ($row) => [$row[1], str_replace("''", "'", $row[2])], $m);
    }

    public function test_the_text_file_keeps_the_format_of_the_rehearsal_reader(): void
    {
        $lines = $this->textFile();
        $this->assertNotEmpty($lines);
        foreach ($lines as $key => $text) {
            $this->assertMatchesRegularExpression('/^S0_[01]_[A-Za-z0-9_]+$/', $key, "The key $key does not start with S0_0_ or S0_1_.");
            $this->assertNotSame('', trim($text), "The key $key has no text.");
            $this->assertStringNotContainsString("\u{2014}", $text, "The key $key holds an em-dash.");
        }
        foreach (['S0_0_question', 'S0_0_guide', 'S0_0_guide_again', 'S0_1_step1', 'S0_1_step2', 'S0_1_step3', 'S0_1_step4', 'S0_1_step5',
            'S0_1_ask_earlyoom', 'S0_1_ask_boot', 'S0_1_ask_host_units', 'S0_1_ready', 'S0_1_lan', 'S0_1_light_ready'] as $key) {
            $this->assertArrayHasKey($key, $lines);
        }
        $this->assertSame('Run this script again when Docker is installed.', $lines['S0_0_guide_again']);
        $this->assertStringContainsString(self::GUIDE_URL, $lines['S0_0_guide']);
    }

    public function test_every_fallback_in_the_scripts_equals_the_file_text(): void
    {
        $lines = $this->textFile();
        $minimum = ['get-started.sh' => 80, 'scripts/install/light-install.sh' => 12];
        foreach ($minimum as $rel => $atLeast) {
            $calls = $this->txtCalls($this->read($rel));
            $this->assertGreaterThanOrEqual($atLeast, count($calls), "$rel prints too few lines through txt.");
            foreach ($calls as [$key, $fallback]) {
                $this->assertArrayHasKey($key, $lines, "$rel uses $key, which setup_text.env does not hold.");
                $this->assertSame($lines[$key], $fallback, "$rel: the fallback of $key differs from setup_text.env.");
            }
        }
    }

    public function test_every_line_of_the_windows_installer_goes_through_the_text_file(): void
    {
        $lines = $this->textFile();
        $ps = $this->read('get-started.ps1');
        $calls = $this->psTxtCalls($ps);
        $this->assertGreaterThanOrEqual(55, count($calls), 'get-started.ps1 prints too few lines through Txt.');
        foreach ($calls as [$key, $fallback]) {
            $this->assertArrayHasKey($key, $lines, "get-started.ps1 uses $key, which setup_text.env does not hold.");
            $this->assertSame($lines[$key], $fallback, "get-started.ps1: the fallback of $key differs from setup_text.env.");
        }
        // No line a person reads is still written in the script: every Say and throw takes Txt.
        foreach (preg_split('/\r?\n/', $ps) as $n => $line) {
            $code = ltrim($line);
            if (str_starts_with($code, '#')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/\bSay\s+[\'"]/', $line, 'get-started.ps1 line '.($n + 1).' prints text that is not in setup_text.env.');
            $this->assertDoesNotMatchRegularExpression('/\bthrow\s+[\'"(](?!Txt)/', $line, 'get-started.ps1 line '.($n + 1).' throws text that is not in setup_text.env.');
        }
        $this->assertStringContainsString('function Txt([string]$key, [string]$fallback, [hashtable]$fill)', $ps);
        $this->assertStringContainsString("'scripts/install/setup_text.env'", $ps);
    }

    public function test_the_light_install_steps_and_the_result_lines_go_through_the_text_file(): void
    {
        $light = $this->read('scripts/install/light-install.sh');
        $this->assertSame(0, preg_match('/^\s*step\s+"[A-Z]/m', $light), 'A light-install step line is still written in the script.');
        $this->assertGreaterThanOrEqual(10, substr_count($light, 'step "$(txt S0_1_light_step_'));
        $keys = array_map(fn ($c) => $c[0], $this->txtCalls($this->read('get-started.sh')));
        foreach (['S0_1_earlyoom_on', 'S0_1_earlyoom_off', 'S0_1_boot_on', 'S0_1_boot_off', 'S0_1_boot_not_asked', 'S0_1_boot_on_loud',
            'S0_1_units_runner_on', 'S0_1_units_runner_restarted', 'S0_1_units_not_asked', 'S0_1_units_device_on',
            'S0_1_mem_title', 'S0_1_mem_why_map_loaded', 'S0_1_mem_provisional', 'S0_1_mem_order', 'S0_1_mem_floor', 'S0_1_mem_show',
            'S0_1_docker_guide_app'] as $key) {
            $this->assertContains($key, $keys, "get-started.sh does not print $key through txt.");
        }
    }

    public function test_the_last_lines_name_the_docker_guide_in_the_app(): void
    {
        $lines = $this->textFile();
        $this->assertArrayHasKey('S0_1_docker_guide_app', $lines);
        $this->assertStringContainsString('{BOX_URL}/learn?guide=docker', $lines['S0_1_docker_guide_app']);
        $this->assertStringContainsString("'{BOX_URL}' \"\$BOX_URL\"", $this->read('get-started.sh'));
        $this->assertStringContainsString('BOX_URL = $boxUrl', $this->read('get-started.ps1'));
    }

    public function test_the_named_lines_go_through_the_text_file(): void
    {
        $keys = array_map(fn ($c) => $c[0], $this->txtCalls($this->read('get-started.sh')));
        // The Docker question, the answer for No, the five step headers, the Y/n questions and the final address lines.
        foreach (['S0_0_question', 'S0_0_missing', 'S0_0_guide', 'S0_0_guide_again', 'S0_1_step1', 'S0_1_step2', 'S0_1_step3',
            'S0_1_step4', 'S0_1_step4_light', 'S0_1_step5', 'S0_1_ask_earlyoom', 'S0_1_ask_boot', 'S0_1_ask_host_units',
            'S0_1_waiting', 'S0_1_ready', 'S0_1_lan', 'S0_1_wizard'] as $key) {
            $this->assertContains($key, $keys, "get-started.sh does not print $key through txt.");
        }
    }

    public function test_no_txt_line_holds_an_em_dash(): void
    {
        foreach (['get-started.sh', 'scripts/install/light-install.sh'] as $rel) {
            foreach (preg_split('/\r?\n/', $this->read($rel)) as $n => $line) {
                if (str_contains($line, 'txt S0_')) {
                    $this->assertStringNotContainsString("\u{2014}", $line, "$rel line ".($n + 1).' holds an em-dash.');
                }
            }
        }
    }

    public function test_the_windows_installer_fills_the_settings_and_prints_the_addresses(): void
    {
        $ps = $this->read('get-started.ps1');
        // A blank DB_PASSWORD and APP_KEY get values chosen on this box.
        $this->assertStringContainsString("Test-EnvBlank 'DB_PASSWORD'", $ps);
        $this->assertStringContainsString("Set-EnvValue 'DB_PASSWORD'", $ps);
        $this->assertStringContainsString("Set-EnvValue 'APP_KEY' ('base64:'", $ps);
        $this->assertStringContainsString('RNGCryptoServiceProvider', $ps);
        // The light branch: the same rule as light_lib.sh, the release check and the full fallback.
        $this->assertStringContainsString('[switch]$Light', $ps);
        $this->assertStringContainsString('[switch]$Full', $ps);
        $this->assertStringContainsString('function Get-FullNeedMb', $ps);
        $this->assertStringContainsString('/latest/download/VERSION', $ps);
        $this->assertStringContainsString('no prebuilt release is published yet', $ps);
        // The light installer runs in the bash of Git for Windows, found by path. The name bash
        // alone finds the WSL launcher in System32 first.
        $this->assertStringContainsString('function Find-GitBash', $ps);
        $this->assertStringContainsString("if (\$c -match '\\\\(System32|WindowsApps)\\\\') { continue }", $ps);
        $this->assertStringContainsString('& $gitBash scripts/install/light-install.sh', $ps);
        $this->assertStringNotContainsString('& bash scripts/install/light-install.sh', $ps);
        $this->assertStringNotContainsString('Get-Command bash', $ps);
        // The addresses: CGA_LAN_URL with no path, and one line per network beside localhost.
        $this->assertStringContainsString('Set-EnvValue \'CGA_LAN_URL\' "http://$($lanIps[0]):$port"', $ps);
        $this->assertStringContainsString("foreach (\$u in \$lanUrls) { Say (Txt 'S0_1_lan' 'From another device on this network: {LAN_URL}' @{ LAN_URL = \$u }) }", $ps);
        $this->assertStringContainsString('$url = "http://localhost:$port/setup"', $ps);
        // Docker missing: the guide address and the line to run again, through the text file.
        $this->assertStringContainsString(self::GUIDE_URL, $ps);
        $this->assertStringContainsString("Txt 'S0_0_guide_again' 'Run this script again when Docker is installed.'", $ps);
    }

    public function test_the_light_installer_prints_the_setup_addresses_and_writes_the_lan_url(): void
    {
        $sh = $this->read('scripts/install/light-install.sh');
        $this->assertStringContainsString('URL="http://localhost:$PORT/setup"', $sh);
        $this->assertStringContainsString('LAN_URL="http://$LAN_IP:$PORT/setup"', $sh);
        $this->assertStringContainsString('set_env CGA_LAN_URL "http://$LAN_IP:$PORT"', $sh);
        $this->assertStringContainsString('txt S0_1_light_ready', $sh);
        $this->assertStringContainsString('txt S0_1_lan', $sh);
        $this->assertStringNotContainsString('The node answers at http://localhost:$PORT"', $sh);
        $this->assertStringContainsString('cga_lan_ip()', $this->read('scripts/install/light_lib.sh'));
    }

    public function test_the_unix_installers_write_the_lan_url_and_the_database_password(): void
    {
        $gs = $this->read('get-started.sh');
        $this->assertStringContainsString('set_env CGA_LAN_URL "http://$LAN_IP:$PORT"', $gs);
        $this->assertStringContainsString('URL="http://localhost:$PORT/setup"', $gs);
        $this->assertStringContainsString('if env_blank DB_PASSWORD; then', $gs);
        $this->assertStringContainsString(self::GUIDE_URL, $gs);
        $deploy = $this->read('deploy.sh');
        $this->assertStringContainsString('set_env DB_PASSWORD "$(od -An -N24 -tx1 /dev/urandom', $deploy);
        $this->assertMatchesRegularExpression('/^CGA_LAN_URL=$/m', $this->read('.env.example'));
    }

    public function test_the_text_fill_in_keeps_no_quote_marks_on_old_bash(): void
    {
        // bash 3.2 (macOS) prints the quote marks of a quoted replacement in ${text//NAME/"VALUE"}.
        foreach (['get-started.sh', 'scripts/install/light-install.sh'] as $rel) {
            $sh = $this->read($rel);
            $this->assertStringContainsString('fill_in() {', $sh, "$rel has no fill_in.");
            $this->assertStringNotContainsString('text="${text//', $sh, "$rel still fills in by pattern substitution.");
        }
    }

    public function test_the_docker_guide_exists_in_plain_words(): void
    {
        $guide = $this->read('docs/guides/install/docker.md');
        foreach (['Docker Desktop', 'Windows', 'macOS', 'Docker Engine', 'Compose', 'Raspberry Pi', 'no internet'] as $word) {
            $this->assertStringContainsString($word, $guide);
        }
        $this->assertStringNotContainsString("\u{2014}", $guide);
    }

    private function needShell(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || ! is_executable('/bin/bash')) {
            $this->markTestSkipped('No POSIX shell on this host.');
        }
    }

    /** @return array{0: int, 1: string} */
    private function harness(string $rel): array
    {
        // The settings file of the box (.env) is in the environment of this process: its memory profile
        // and limits would reach the harness, which measures hosts of its own. Only the basics go in.
        $env = array_filter(['PATH' => getenv('PATH'), 'HOME' => getenv('HOME'), 'TMPDIR' => getenv('TMPDIR')], 'is_string');
        $proc = proc_open(['/bin/bash', $rel], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo(), $env);
        $this->assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out.$err];
    }

    public function test_the_host_units_harness_passes(): void
    {
        $this->needShell();
        [$code, $out] = $this->harness('tests/deploy/test_host_units.sh');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ALL HOST UNIT CASES PASSED', $out);
    }

    public function test_the_get_started_contracts_harness_passes(): void
    {
        $this->needShell();
        [$code, $out] = $this->harness('tests/deploy/test_get_started_contracts.sh');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('ALL GET-STARTED CONTRACT CASES PASSED', $out);
    }
}
