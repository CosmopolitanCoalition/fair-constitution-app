<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Lane sec-box (W-0659, W-0661). The ports and the container rights of the node, read from the
 * compose files as text. No Docker, no database, no network. The same rules, with the full entry
 * list of every published port, are in tests/js/boxPortsAndRights.test.mjs; this test keeps the
 * hard ones inside the PHP suite, so a change that publishes the database fails here too.
 */
class BoxPortsAndRightsTest extends TestCase
{
    /** The services that hold data, run the queue or serve speech. None of them faces the network. */
    private const LOCAL_ONLY = [
        'docker-compose.yml' => ['postgres', 'matrix', 'redis', 'redis_queue'],
        'docker-compose.ha.yml' => ['haproxy', 'etcd', 'patroni1', 'patroni2'],
        'docker-compose.headscale.yml' => ['headscale'],
        'docker-compose.voice-assistant.yml' => ['whisper', 'whisper-live', 'piper'],
    ];

    private const ALL_FILES = [
        'docker-compose.yml', 'docker-compose.public.yml', 'docker-compose.ha.yml', 'docker-compose.headscale.yml',
        'docker-compose.voice-assistant.yml', 'docker-compose.voice-local.yml', 'docker-compose.livekit-host.yml',
    ];

    private static function path(string $file): string
    {
        return dirname(__DIR__, 2).'/'.$file;
    }

    /**
     * The service blocks of one compose file: name => ['text' => block text, 'ports' => list of specs].
     *
     * @return array<string, array{text: string, ports: list<string>}>
     */
    private static function services(string $file): array
    {
        $lines = preg_split('/\R/', (string) file_get_contents(self::path($file))) ?: [];
        $out = [];
        $inServices = false;
        $cur = null;
        $inPorts = false;
        foreach ($lines as $line) {
            if (preg_match('/^[a-z_][a-z0-9_-]*:/', $line) === 1) {
                $inServices = str_starts_with($line, 'services:');
                $cur = null;

                continue;
            }
            if (! $inServices) {
                continue;
            }
            if (preg_match('/^ {2}([a-z0-9_-]+):\s*$/', $line, $m) === 1) {
                $cur = $m[1];
                $out[$cur] = ['text' => '', 'ports' => []];
                $inPorts = false;

                continue;
            }
            if ($cur === null) {
                continue;
            }
            $out[$cur]['text'] .= $line."\n";
            if (preg_match('/^ {4}[a-z_]+:/', $line) === 1) {
                $inPorts = preg_match('/^ {4}ports:/', $line) === 1 && ! str_contains($line, '!reset');

                continue;
            }
            if ($inPorts && preg_match('/^ {6}-\s*"?([^"#]+?)"?\s*(#.*)?$/', $line, $p) === 1) {
                $out[$cur]['ports'][] = trim($p[1]);
            }
        }

        return $out;
    }

    public function test_the_parser_finds_the_database_port(): void
    {
        $base = self::services('docker-compose.yml');

        $this->assertArrayHasKey('postgres', $base);
        $this->assertNotEmpty($base['postgres']['ports']);
    }

    public function test_the_database_the_cache_and_the_box_services_bind_the_local_address_only(): void
    {
        foreach (self::LOCAL_ONLY as $file => $names) {
            $services = self::services($file);
            foreach ($names as $name) {
                $this->assertArrayHasKey($name, $services, "$file has no service $name");
                foreach ($services[$name]['ports'] as $spec) {
                    $this->assertStringContainsString('127.0.0.1', $spec, "$file $name publishes $spec to the network");
                }
            }
        }
        $base = self::services('docker-compose.yml');
        $this->assertSame([], $base['redis']['ports'], 'the cache publishes no port');
        $this->assertSame([], $base['redis_queue']['ports'], 'the queue publishes no port');
    }

    public function test_no_container_is_privileged_or_holds_the_docker_socket(): void
    {
        foreach (self::ALL_FILES as $file) {
            foreach (self::services($file) as $name => $svc) {
                $this->assertDoesNotMatchRegularExpression('/^\s+privileged:\s*true/m', $svc['text'], "$file $name is privileged");
                $this->assertStringNotContainsString('docker.sock', $svc['text'], "$file $name mounts the Docker socket");
                $this->assertDoesNotMatchRegularExpression('/^\s+(pid|ipc):\s*["\']?host/m', $svc['text'], "$file $name shares a host namespace");
                if (preg_match('/^\s+network_mode:\s*host/m', $svc['text']) === 1) {
                    $this->assertSame('docker-compose.livekit-host.yml', $file, "$file $name uses the host network");
                }
                if (preg_match('/^ {4}cap_add:/m', $svc['text']) === 1) {
                    $this->assertSame('relay', $name, "$file $name adds a capability");
                }
            }
        }
    }

    public function test_every_base_service_but_the_relay_sets_no_new_privileges(): void
    {
        foreach (self::services('docker-compose.yml') as $name => $svc) {
            if ($name === 'relay') {
                continue;
            }
            $this->assertStringContainsString('no-new-privileges:true', $svc['text'], "docker-compose.yml $name");
        }
    }

    public function test_the_installers_write_the_database_port_on_the_local_address(): void
    {
        foreach (['deploy.sh', 'deploy.ps1'] as $file) {
            $writes = array_filter(preg_split('/\R/', (string) file_get_contents(self::path($file))) ?: [],
                fn (string $l) => preg_match('/POSTGRES_HOST_PORT"?\s+"/', $l) === 1);
            $this->assertNotEmpty($writes, "$file writes no database port");
            foreach ($writes as $w) {
                $this->assertStringContainsString('127.0.0.1:', $w, "$file: ".trim($w));
            }
        }
    }
}
