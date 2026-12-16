<?php

namespace Tests\Unit;

use App\Services\Node\BundlePrograms;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Setup flow W-0771: the chat and calls program of the host program runner.
 *
 * A start request of chat_calls makes the runner (scripts/ops/bundle_supervisor.py) run the fixed
 * step matrix_setup (`php artisan matrix:setup`, then config:cache) and then start the chat
 * services. Only allowed compose profiles, plain names and known step names reach the plan.
 * matrix:setup keeps every secret a box already has; --rotate makes new ones.
 *
 * Runs on the sqlite fixture connection where a table is read. No docker, no network. The
 * matrix:setup cases write only to a temp folder.
 */
class BundleProgramsChatTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        Schema::dropIfExists('node_bundle_requests');
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            foreach (glob($this->tmp.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmp);
        }
        parent::tearDown();
    }

    /** @return list<string> the quoted words of a python set or dict key list in the runner */
    private function runnerWords(string $pattern): array
    {
        $py = (string) file_get_contents(base_path('scripts/ops/bundle_supervisor.py'));
        $this->assertSame(1, preg_match($pattern, $py, $m), "The runner has no $pattern.");
        preg_match_all('/"([a-z0-9_-]+)"/', $m[1], $words);

        return $words[1];
    }

    public function test_the_chat_and_calls_row(): void
    {
        $row = BundlePrograms::find('chat_calls');
        $this->assertNotNull($row);
        $this->assertSame('Chat and calls', $row['name']);
        $this->assertSame('voice', $row['profile']);
        // Wave V2 (W-0781): the call server (livekit) has its own owner program; a chat start asks for it.
        $this->assertSame(['matrix', 'mas'], $row['services']);
        $this->assertSame(['call_server'], $row['with']);
        $this->assertSame([], $row['folders']);
        $this->assertSame('matrix_setup', $row['prepare']);

        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        foreach ($row['services'] as $service) {
            $this->assertMatchesRegularExpression('/^  '.$service.':$/m', $compose, "$service is not a service in docker-compose.yml.");
        }
        $this->assertStringContainsString('profiles: ["voice"]', $compose);
    }

    public function test_the_plan_carries_the_prepare_step(): void
    {
        $this->assertSame([
            'program' => 'chat_calls', 'profile' => 'voice', 'services' => ['matrix', 'mas'], 'folders' => [], 'prepare' => 'matrix_setup',
        ], BundlePrograms::plan('chat_calls'));
        // A program with no prepare step keeps the plan it had.
        $this->assertArrayNotHasKey('prepare', BundlePrograms::plan('stream_server'));
    }

    public function test_only_allowed_profiles_plain_names_and_known_steps_reach_a_plan(): void
    {
        $profiles = $this->runnerWords('/ALLOWED_PROFILES = \{([^}]*)\}/');
        $steps = $this->runnerWords('/PREPARE = \{(.*?)\n\}/s');
        $this->assertContains('voice', $profiles);
        $this->assertSame(['matrix_setup'], array_values(array_intersect($steps, ['matrix_setup'])));
        foreach (BundlePrograms::PREPARE as $step) {
            $this->assertContains($step, $steps, "The runner does not know the step $step.");
        }

        foreach (BundlePrograms::plans() as $plan) {
            $this->assertContains($plan['profile'], $profiles, "{$plan['program']} names a profile the runner refuses.");
            foreach ($plan['services'] as $service) {
                $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9_-]{0,39}$/', $service);
            }
            foreach ($plan['folders'] as $folder) {
                $this->assertMatchesRegularExpression('#^storage/app/[a-z0-9_-]{1,40}$#', $folder);
            }
            if (isset($plan['prepare'])) {
                $this->assertContains($plan['prepare'], BundlePrograms::PREPARE);
            }
        }
    }

    public function test_a_start_request_is_claimed_with_its_prepare_step(): void
    {
        (require base_path('database/migrations/2026_12_25_110000_create_node_bundle_requests.php'))->up();
        $programs = app(BundlePrograms::class);
        $this->assertNull($programs->request('chat_calls', 'start', null));

        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'claim']));
        $plan = json_decode(trim(Artisan::output()), true);
        $this->assertSame('start', $plan['action']);
        $this->assertSame('chat_calls', $plan['program']);
        $this->assertSame('matrix_setup', $plan['prepare']);

        $this->assertSame(0, Artisan::call('node:bundle-host', ['step' => 'list']));
        $list = json_decode(trim(Artisan::output()), true);
        $chat = array_values(array_filter($list, fn ($p) => $p['program'] === 'chat_calls'));
        $this->assertSame('matrix_setup', $chat[0]['prepare'] ?? null);
    }

    /** @return array<string, string> the paths of a box whose chat config files are rendered */
    private function renderedBox(): array
    {
        $this->tmp = sys_get_temp_dir().'/cga-chat-'.bin2hex(random_bytes(6));
        mkdir($this->tmp);
        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($rsa, $rsaPem);
        openssl_pkey_export($ec, $ecPem);
        $indent = fn (string $pem) => implode("\n", array_map(fn ($l) => '      '.$l, preg_split('/\r?\n/', trim($pem))));
        $p = [
            'env' => $this->tmp.'/.env', 'mas' => $this->tmp.'/config.yaml', 'reg' => $this->tmp.'/registration.yaml',
            'syn' => $this->tmp.'/20-mas.yaml', 'lk' => $this->tmp.'/livekit.yaml', 'rsa' => $rsaPem,
        ];
        file_put_contents($p['env'], implode("\n", [
            'APP_KEY=base64:x', 'MATRIX_AS_TOKEN=cga_as_'.str_repeat('a1', 32), 'MATRIX_HS_TOKEN=cga_hs_'.str_repeat('b2', 32),
            'LIVEKIT_API_KEY=cga_0123456789ab', 'LIVEKIT_API_SECRET='.str_repeat('c3', 24), 'OIDC_MAS_CLIENT_SECRET='.str_repeat('d4', 32),
            'MATRIX_MAS_SYNAPSE_SECRET='.str_repeat('e5', 16), 'MATRIX_MAS_ENCRYPTION='.str_repeat('f6', 32), '',
        ]));
        file_put_contents($p['reg'], "id: cga\nas_token: cga_as_".str_repeat('a1', 32)."\nhs_token: cga_hs_".str_repeat('b2', 32)."\n");
        file_put_contents($p['syn'], "matrix_authentication_service:\n  enabled: true\n  secret: ".str_repeat('e5', 16)."\n");
        file_put_contents($p['lk'], "port: 7880\nkeys:\n  cga_0123456789ab: ".str_repeat('c3', 24)."\nlogging:\n  level: info\n");
        file_put_contents($p['mas'], "secrets:\n  encryption: ".str_repeat('f6', 32)."\n  keys:\n  - key: |\n".$indent($rsaPem)."\n  - key: |\n".$indent($ecPem)
            ."\nmatrix:\n  kind: synapse\n  secret: ".str_repeat('e5', 16)."\nupstream_oauth2:\n  providers:\n  - id: 01HZX4GA7JK9MNP8QRSTVWXYZ2\n    client_id: mas-upstream\n    client_secret: "
            .str_repeat('d4', 32)."\n");

        return $p;
    }

    /** @param array<string, string> $p */
    private function runSetup(array $p, bool $rotate = false): void
    {
        $args = ['--issuer' => 'http://localhost:8080', '--mas-issuer' => 'http://localhost:8090', '--server-name' => 'localhost',
            '--env-path' => $p['env'], '--mas-config-path' => $p['mas'], '--registration-path' => $p['reg'],
            '--mas-synapse-conf-path' => $p['syn'], '--livekit-config-path' => $p['lk']];
        if ($rotate) {
            $args['--rotate'] = true;
        }
        $this->assertSame(0, Artisan::call('matrix:setup', $args), Artisan::output());
    }

    public function test_matrix_setup_keeps_the_secrets_of_a_rendered_box(): void
    {
        $p = $this->renderedBox();
        $this->runSetup($p);

        $env = (string) file_get_contents($p['env']);
        $mas = (string) file_get_contents($p['mas']);
        $this->assertStringContainsString('MATRIX_AS_TOKEN=cga_as_'.str_repeat('a1', 32), $env);
        $this->assertStringContainsString('MATRIX_HS_TOKEN=cga_hs_'.str_repeat('b2', 32), $env);
        $this->assertStringContainsString('LIVEKIT_API_KEY=cga_0123456789ab', $env);
        $this->assertStringContainsString('LIVEKIT_API_SECRET='.str_repeat('c3', 24), $env);
        $this->assertStringContainsString('OIDC_MAS_CLIENT_SECRET='.str_repeat('d4', 32), $env);
        $this->assertStringContainsString('MATRIX_MAS_ENCRYPTION='.str_repeat('f6', 32), $env);
        // The address MAS sends a person back to keeps the provider id MAS runs with.
        $this->assertStringContainsString('OIDC_MAS_REDIRECT_URIS="http://localhost:8090/upstream/callback/01HZX4GA7JK9MNP8QRSTVWXYZ2"', $env);
        $this->assertSame(1, substr_count($env, 'MATRIX_AS_TOKEN='));

        $this->assertStringContainsString('as_token: cga_as_'.str_repeat('a1', 32), (string) file_get_contents($p['reg']));
        $this->assertStringContainsString('secret: '.str_repeat('e5', 16), (string) file_get_contents($p['syn']));
        $this->assertStringContainsString('cga_0123456789ab: '.str_repeat('c3', 24), (string) file_get_contents($p['lk']));
        $this->assertStringContainsString('encryption: '.str_repeat('f6', 32), $mas);
        $this->assertStringContainsString('client_secret: '.str_repeat('d4', 32), $mas);
        $this->assertStringContainsString('id: 01HZX4GA7JK9MNP8QRSTVWXYZ2', $mas);
        $rsaBody = preg_split('/\r?\n/', trim($p['rsa']))[1];
        $this->assertStringContainsString($rsaBody, $mas, 'The MAS signing key is kept.');
        $this->assertStringNotContainsString('PRIVATE KEY', $env);

        // A second run changes nothing.
        $before = [file_get_contents($p['env']), file_get_contents($p['reg']), file_get_contents($p['syn']), file_get_contents($p['lk'])];
        $this->runSetup($p);
        $this->assertSame($before, [file_get_contents($p['env']), file_get_contents($p['reg']), file_get_contents($p['syn']), file_get_contents($p['lk'])]);
    }

    public function test_matrix_setup_replaces_development_values_and_rotate_makes_all_new(): void
    {
        $p = $this->renderedBox();
        file_put_contents($p['env'], str_replace('MATRIX_AS_TOKEN=cga_as_'.str_repeat('a1', 32), 'MATRIX_AS_TOKEN=cga_dev_as_token', (string) file_get_contents($p['env'])));
        file_put_contents($p['reg'], "id: cga\nas_token: cga_dev_as_token\nhs_token: cga_hs_".str_repeat('b2', 32)."\n");
        $this->runSetup($p);
        $env = (string) file_get_contents($p['env']);
        $this->assertStringNotContainsString('cga_dev_as_token', $env);
        $this->assertStringNotContainsString('cga_dev_as_token', (string) file_get_contents($p['reg']));
        $this->assertStringContainsString('MATRIX_HS_TOKEN=cga_hs_'.str_repeat('b2', 32), $env);

        $this->runSetup($p, rotate: true);
        $env = (string) file_get_contents($p['env']);
        $this->assertStringNotContainsString('MATRIX_HS_TOKEN=cga_hs_'.str_repeat('b2', 32), $env);
        $this->assertStringNotContainsString('OIDC_MAS_CLIENT_SECRET='.str_repeat('d4', 32), $env);
        $this->assertStringNotContainsString('encryption: '.str_repeat('f6', 32), (string) file_get_contents($p['mas']));
    }
}
