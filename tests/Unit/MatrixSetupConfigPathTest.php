<?php

namespace Tests\Unit;

use App\Console\Commands\MatrixSetupCommand;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Setup flow wave V2 (W-0771 leftover): matrix:setup with no --mas-config-path.
 *
 * Without the option the command writes the MAS config to matrix.setup.mas_output_path (by default
 * docker/matrix/mas/config.generated.yaml) and, when that file does not exist yet, keeps the
 * secrets of the MAS config that runs (matrix.setup.mas_running_path, by default
 * docker/matrix/mas/config.yaml). Both config keys point at a temp folder here, so the test writes
 * nothing in the repository. Every key and secret is made at run time. No docker, no network.
 */
class MatrixSetupConfigPathTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/cga-maspath-'.bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    public function test_the_default_paths_are_the_repository_files_and_config_sets_them(): void
    {
        config(['matrix.setup.mas_output_path' => null, 'matrix.setup.mas_running_path' => null]);
        $this->assertSame(base_path('docker/matrix/mas/config.generated.yaml'), MatrixSetupCommand::masOutputPath());
        $this->assertSame(base_path('docker/matrix/mas/config.yaml'), MatrixSetupCommand::masRunningPath());

        config(['matrix.setup.mas_output_path' => $this->tmp.'/out.yaml', 'matrix.setup.mas_running_path' => $this->tmp.'/run.yaml']);
        $this->assertSame($this->tmp.'/out.yaml', MatrixSetupCommand::masOutputPath());
        $this->assertSame($this->tmp.'/run.yaml', MatrixSetupCommand::masRunningPath());
    }

    public function test_without_the_option_the_running_config_secrets_are_kept(): void
    {
        $out = $this->tmp.'/config.generated.yaml';
        $running = $this->tmp.'/config.yaml';
        config(['matrix.setup.mas_output_path' => $out, 'matrix.setup.mas_running_path' => $running]);

        // A box whose MAS runs with its own secrets, and whose .env has none of them yet.
        $rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($rsa, $rsaPem);
        openssl_pkey_export($ec, $ecPem);
        $indent = fn (string $pem) => implode("\n", array_map(fn ($l) => '      '.$l, preg_split('/\r?\n/', trim($pem))));
        $encryption = bin2hex(random_bytes(32));
        $clientSecret = bin2hex(random_bytes(32));
        $masSecret = bin2hex(random_bytes(16));
        $ulid = '01HZX4GA7JK9MNP8QRSTVWXYZ3';
        file_put_contents($running, "secrets:\n  encryption: ".$encryption."\n  keys:\n  - key: |\n".$indent($rsaPem)."\n  - key: |\n".$indent($ecPem)
            ."\nmatrix:\n  kind: synapse\n  secret: ".$masSecret."\nupstream_oauth2:\n  providers:\n  - id: ".$ulid."\n    client_id: mas-upstream\n    client_secret: "
            .$clientSecret."\n");
        $before = (string) file_get_contents($running);
        $env = $this->tmp.'/.env';
        file_put_contents($env, "APP_KEY=base64:x\n");

        $this->assertSame(0, Artisan::call('matrix:setup', [
            '--issuer' => 'http://localhost:8080', '--mas-issuer' => 'http://localhost:8090', '--server-name' => 'localhost',
            '--env-path' => $env, '--registration-path' => $this->tmp.'/registration.yaml',
            '--mas-synapse-conf-path' => $this->tmp.'/20-mas.yaml', '--livekit-config-path' => $this->tmp.'/livekit.yaml',
        ]), Artisan::output());

        // The written config is at the configured output path, never in the repository.
        $this->assertFileExists($out);
        $written = (string) file_get_contents($out);
        $this->assertStringContainsString('encryption: '.$encryption, $written);
        $this->assertStringContainsString('client_secret: '.$clientSecret, $written);
        $this->assertStringContainsString('id: '.$ulid, $written);
        $rsaBody = preg_split('/\r?\n/', trim($rsaPem))[1];
        $this->assertStringContainsString($rsaBody, $written, 'The MAS signing key is kept.');

        // .env carries the kept values. The running config is read, never written.
        $envText = (string) file_get_contents($env);
        $this->assertStringContainsString('OIDC_MAS_CLIENT_SECRET='.$clientSecret, $envText);
        $this->assertStringContainsString('MATRIX_MAS_ENCRYPTION='.$encryption, $envText);
        $this->assertStringContainsString('MATRIX_MAS_SYNAPSE_SECRET='.$masSecret, $envText);
        $this->assertStringContainsString('/upstream/callback/'.$ulid, $envText);
        $this->assertSame($before, (string) file_get_contents($running));
    }

    public function test_without_any_config_new_secrets_are_made_and_written_to_the_output_path(): void
    {
        $out = $this->tmp.'/config.generated.yaml';
        config(['matrix.setup.mas_output_path' => $out, 'matrix.setup.mas_running_path' => $this->tmp.'/absent.yaml']);
        $env = $this->tmp.'/.env';
        file_put_contents($env, "APP_KEY=base64:x\n");

        $this->assertSame(0, Artisan::call('matrix:setup', [
            '--issuer' => 'http://localhost:8080', '--mas-issuer' => 'http://localhost:8090', '--server-name' => 'localhost',
            '--env-path' => $env, '--registration-path' => $this->tmp.'/registration.yaml',
            '--mas-synapse-conf-path' => $this->tmp.'/20-mas.yaml', '--livekit-config-path' => $this->tmp.'/livekit.yaml',
        ]), Artisan::output());

        $this->assertFileExists($out);
        $this->assertFileDoesNotExist($this->tmp.'/absent.yaml');
        $this->assertMatchesRegularExpression('/^OIDC_MAS_CLIENT_SECRET=[0-9a-f]{64}$/m', (string) file_get_contents($env));
    }
}
