<?php

namespace Tests\Feature;

use App\Services\Setup\DeployPackageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use RuntimeException;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Distributable deploy-script package (Workstream B). Pins:
 *   - all four (os x kind) renders produce a script with the right filename;
 *   - a SOLO package carries NO secret (no APP_KEY, DB creds, or private key) and
 *     reaches its own /setup;
 *   - a JOIN package bakes THIS box's self-URL as the host + a real join key;
 *   - a JOIN render with no self-URL set throws a clear, actionable message.
 *
 * The join renders mint a real key (DB write + audit append), so they run under
 * the live-pg posture and SKIP when Postgres is unreachable.
 */
class DeployPackageServiceTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_deploy_package';

    /** Substrings that would betray a secret leaking into a shared script. */
    private const SECRET_MARKERS = ['APP_KEY', 'base64:', 'PRIVATE KEY', 'DB_PASSWORD', 'fc_password'];

    public function test_solo_renders_for_both_os_without_any_secret(): void
    {
        $svc = app(DeployPackageService::class);

        $cases = [
            ['unix', 'cga-solo-unix.sh'],
            ['windows', 'cga-solo-windows.ps1'],
        ];

        foreach ($cases as [$os, $expectedFilename]) {
            $script = $svc->render($os, 'solo');

            $this->assertSame($expectedFilename, $script['filename']);
            $this->assertNotSame('', trim($script['body']));
            // A fresh solo run must land on its OWN setup page.
            $this->assertStringContainsString('/setup', $script['body']);
            // The deploy invocation must sit on its OWN line — a missing newline
            // would glue it onto the preceding say/Say string and break the script.
            $this->assertMatchesRegularExpression(
                '/^\.\/deploy\.(sh|ps1)\b/m',
                $script['body'],
                "solo/{$os} must invoke deploy on its own line"
            );

            foreach (self::SECRET_MARKERS as $marker) {
                $this->assertStringNotContainsString(
                    $marker,
                    $script['body'],
                    "solo/{$os} must not leak a secret marker: {$marker}"
                );
            }
        }
    }

    public function test_windows_scripts_are_pure_ascii(): void
    {
        $svc = app(DeployPackageService::class);

        $body = $svc->render('windows', 'solo')['body'];

        $this->assertSame(
            0,
            preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $body),
            'a .ps1 must be pure-ASCII — a stray multibyte byte breaks PowerShell 5.1 parsing'
        );
    }

    /**
     * The scripts speak the language of the operator who made them. A translation is data: it can
     * hold no command, and a letter outside ASCII reaches the person from a pure-ASCII .ps1.
     */
    public function test_the_scripts_speak_the_language_of_the_operator_and_a_translation_runs_nothing(): void
    {
        $start = 'Starting the app. The FIRST run downloads and builds everything (10-30 min); later starts take seconds...';
        // Set in memory: the entries of lang/es.json would win over a file.
        Lang::setLoaded(['*' => ['*' => ['es' => [
            'Found the app at :dir' => 'La aplicación está en :dir',
            $start => "Inicio \"; touch bad; \$(touch bad) `touch bad` 'x'\ntouch bad",
            'Downloads the app, starts it in Docker, and opens your own setup page so you found your own world.' => "Descarga\ntouch bad",
        ]]]]);
        try {
            app()->setLocale('es');
            $svc = app(DeployPackageService::class);
            $unix = $svc->render('unix', 'solo')['body'];
            $this->assertStringContainsString('say "La aplicación está en $APP_DIR"', $unix);
            $this->assertStringContainsString('say "Inicio \\"; touch bad; \\$(touch bad) \\`touch bad\\` \'x\' touch bad"', $unix);
            $this->assertStringContainsString('# Descarga touch bad', $unix);

            $windows = $svc->render('windows', 'solo')['body'];
            $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $windows));
            $this->assertStringContainsString("Say (([Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('".base64_encode('La aplicación está en :dir')."'))).Replace(':dir', \$AppDir))", $windows);
            $this->assertStringContainsString("Say ('Inicio \"; touch bad; \$(touch bad) `touch bad` ''x'' touch bad')", $windows);
            $this->assertStringContainsString('# Downloads the app, starts it in Docker', $windows, 'A comment with a line break gives way to the English text.');
        } finally {
            app()->setLocale('en');
            Lang::setLoaded([]);
        }

        // No message stands as a literal in the scripts of the source file.
        $source = (string) file_get_contents(app_path('Services/Setup/DeployPackageService.php'));
        $this->assertSame(0, preg_match_all('/^\s*(?:.*\|\| )?(?:say|fail|Say|throw) ["\'](?! )/m', $source));
    }

    public function test_a_join_render_with_no_self_url_throws_a_clear_message(): void
    {
        config(['cga.federation_self_url' => null]);

        $svc = app(DeployPackageService::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Set your peer-reachable address');

        $svc->render('unix', 'join');
    }

    /** The join scripts without the database: the key service gives a fixed sample key. */
    public function test_the_join_scripts_hold_the_host_the_key_and_the_messages(): void
    {
        config(['cga.federation_self_url' => 'http://box-a.example:8080']);
        $key = str_repeat('a', 12).'.'.str_repeat('0', 64);
        $this->mock(\App\Services\Mirror\MirrorJoinKeyService::class)->shouldReceive('mint')->twice()->andReturn([$key]);
        $svc = app(DeployPackageService::class);

        $unix = $svc->render('unix', 'join')['body'];
        $this->assertMatchesRegularExpression('/^\.\/deploy\.sh .*--join "http:\/\/box-a\.example:8080" --key "'.preg_quote($key, '/').'"$/m', $unix);
        $this->assertStringContainsString("\nsay \"This box is now a read-only mirror of http://box-a.example:8080.\"\n", $unix);

        $windows = $svc->render('windows', 'join')['body'];
        $this->assertMatchesRegularExpression('/^\.\/deploy\.ps1 .*-Join "http:\/\/box-a\.example:8080" -Key "'.preg_quote($key, '/').'"$/m', $windows);
        $this->assertStringContainsString("\nSay (('This box is now a read-only mirror of :host.').Replace(':host', 'http://box-a.example:8080'))\n", $windows);
        foreach ([$unix, $windows] as $body) {
            $this->assertDoesNotMatchRegularExpression('/\{[A-Z_]+\}/', $body, 'Every placeholder is filled.');
        }
    }

    public function test_join_bakes_the_host_self_url_and_a_key_for_both_os(): void
    {
        $this->onLivePg(function () {
            $selfUrl = 'http://box-a.example:8080';
            config(['cga.federation_self_url' => $selfUrl]);

            $svc = app(DeployPackageService::class);

            $cases = [
                ['unix', 'cga-join-unix.sh'],
                ['windows', 'cga-join-windows.ps1'],
            ];

            foreach ($cases as [$os, $expectedFilename]) {
                $script = $svc->render($os, 'join');

                $this->assertSame($expectedFilename, $script['filename']);
                // The host to join is baked in.
                $this->assertStringContainsString($selfUrl, $script['body'], "join/{$os} must name the host self-URL");
                // A join key (handle.secret) is baked in — the join flow's --key/-Key.
                $this->assertMatchesRegularExpression(
                    '/[a-z0-9]{12}\.[0-9a-f]{64}/',
                    $script['body'],
                    "join/{$os} must carry a minted join key (handle.secret)"
                );
                // The script drives the join flow, on its own line.
                $flag = $os === 'windows' ? '-Join' : '--join';
                $this->assertStringContainsString($flag, $script['body']);
                $this->assertMatchesRegularExpression(
                    '/^\.\/deploy\.(sh|ps1)\b.*'.preg_quote($flag, '/').'/m',
                    $script['body'],
                    "join/{$os} must invoke deploy --join on its own line"
                );
            }
        });
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
        }
    }
}
