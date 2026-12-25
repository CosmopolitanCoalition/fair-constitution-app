<?php

namespace Tests\Unit;

use App\Services\Node\BundlePrograms;
use App\Services\Node\ExposedServices;
use Tests\TestCase;

/** W-1112 - the list of open ports covers every port a compose file publishes, and it compares right. */
class ExposedServicesTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> file, service, container port of each published port */
    private function published(): array
    {
        $out = [];
        foreach (glob(base_path('docker-compose*.yml')) as $file) {
            $service = null;
            $in = $services = false;
            foreach (preg_split('/\r?\n/', (string) file_get_contents($file)) as $line) {
                if (preg_match('/^\S/', $line) === 1 && ! str_starts_with($line, '#')) {
                    [$services, $service, $in] = [str_starts_with($line, 'services:'), null, false];
                } elseif ($services && preg_match('/^ {2}([\w-]+):/', $line, $m) === 1) {
                    [$service, $in] = [$m[1], false];
                } elseif ($service !== null && preg_match('/^ {4}\S/', $line) === 1 && ! preg_match('/^ {4}#/', $line)) {
                    $in = str_starts_with($line, '    ports:') && ! str_contains($line, '!reset');
                } elseif ($in && preg_match('/^ {6}-\s*["\']?([^"\'#]+?)["\']?\s*(#.*)?$/', $line, $m) === 1) {
                    preg_match('/:((?:\$\{[^}]*\}|\d+)(?:\/\w+)?)$/', trim($m[1]), $p);
                    $out[] = [basename($file), $service, $p[1] ?? $m[1]];
                }
            }
        }

        return $out;
    }

    public function test_every_published_port_is_on_the_list(): void
    {
        $listed = [];
        foreach (ExposedServices::CATALOGUE as $row) {
            foreach ($row['parts'] as $part) {
                $listed[] = implode(' ', $part);
            }
        }
        $found = array_values(array_unique(array_map(fn ($p) => implode(' ', $p), $this->published())));
        $this->assertGreaterThan(20, count($found));
        $this->assertSame([], array_values(array_diff($found, $listed)), 'Give each published port a service in App\Services\Node\ExposedServices.');
    }

    public function test_each_row_is_whole(): void
    {
        foreach (ExposedServices::CATALOGUE as $id => $row) {
            $this->assertNotSame('', $row['name'].$row['why'], $id);
            $this->assertContains($row['reach'], ExposedServices::choices($id), $id);
            $this->assertNotSame([], ExposedServices::ports($id), $id);
            $this->assertTrue($row['program'] === null || isset(BundlePrograms::PROGRAMS[$row['program']]), $id.' names a program the box can stop');
            $this->assertTrue($row['parts'] !== [] || ($row['from'] ?? []) !== [], $id.' names what listens');
            foreach ($row['ports'] as $list) {
                foreach ($list as $port) {
                    $this->assertTrue(is_int($port) || config('exposed.ports.'.$port) !== null, $id);
                }
            }
        }
        // What holds the records and the chat of people is never open to a network.
        foreach (['database', 'chat', 'voice', 'call_queue', 'device_control'] as $id) {
            $this->assertSame(['box'], ExposedServices::choices($id));
        }
        // The pages of the box can never be shut: closing them would lock the owner out.
        $this->assertNotContains('box', ExposedServices::choices('web'));
    }

    public function test_the_ports_follow_the_settings_and_the_real_remote_sign_in(): void
    {
        config(['exposed.ports.web' => '127.0.0.1:8181', 'exposed.ports.names' => 'none']);
        $this->assertSame([['proto' => 'tcp', 'port' => 8181]], ExposedServices::ports('web'));
        $this->assertSame([], ExposedServices::ports('names'));
        $ssh = ['proto' => 'tcp', 'port' => 2222, 'bind' => 'net', 'program' => 'sshd', 'service' => null, 'short' => false];
        $allow = ExposedServices::allow([], [$ssh]);
        $this->assertContains(['proto' => 'tcp', 'port' => 2222, 'reach' => 'home'], $allow);
        $this->assertNotContains(5432, array_column($allow, 'port'), 'a port for the box only is never opened');
        // A choice the service does not allow is not taken.
        $this->assertSame('box', ExposedServices::reach('database', ['database' => 'internet']));
        $this->assertSame('internet', ExposedServices::reach('remote_login', ['remote_login' => 'internet']));
    }

    public function test_the_comparison_names_the_unlisted_port_the_wide_database_and_what_would_stop(): void
    {
        $l = fn ($port, $program, $service = null, $bind = 'net', $proto = 'tcp', $short = false) => compact('proto', 'port', 'bind', 'program', 'service', 'short');
        config(['exposed.ports.web' => 8080, 'exposed.ports.database' => 5432, 'exposed.ports.remote_login' => 22]);
        $r = ExposedServices::compare([], [$l(8080, 'docker-proxy', 'nginx'), $l(22, 'sshd'), $l(5432, null, 'postgres'), $l(9999, 'sample'), $l(7001, 'inner', null, 'box'),
            $l(1935, 'other-program'), $l(40001, 'browser', null, 'net', 'udp', true)], [['proto' => 'tcp', 'port' => 22, 'from' => 'outside']]);
        $this->assertSame([[9999, 'sample'], [1935, 'other-program']], array_map(fn ($x) => [$x['port'], $x['who']], $r['unlisted']), 'another program on a listed port is not listed');
        $this->assertSame([null, 'mesh'], array_column($r['unlisted'], 'through'), 'the rules know numbers, so the number of the stream server stays open');
        $stops = array_map(fn ($x) => [$x['port'], $x['from']], $r['blocked']);
        $this->assertNotContains([1935, 'home'], $stops, 'the page never says that a port stops which stays open');
        $this->assertContains([1935, 'outside'], $stops);
        $by = array_column($r['services'], null, 'id');
        $this->assertSame(['open', false], [$by['web']['seen'], $by['web']['wide']]);
        $this->assertTrue($by['database']['wide']);
        $this->assertSame('quiet', $by['stream']['seen']);
        $this->assertSame(1, $r['short']);
        $this->assertSame([22, 'outside', true], [$r['blocked'][0]['port'], $r['blocked'][0]['from'], $r['blocked'][0]['tried']], 'what was tried comes first');
        $this->assertContains([8080, 'outside'], array_map(fn ($x) => [$x['port'], $x['from']], $r['blocked']));
        $this->assertNotContains([8080, 'home'], array_map(fn ($x) => [$x['port'], $x['from']], $r['blocked']));
        $this->assertContains([9999, 'home'], array_map(fn ($x) => [$x['port'], $x['from']], $r['blocked']));

        $this->assertSame(['unknown'], array_values(array_unique(array_column(ExposedServices::compare([], null)['services'], 'seen'))));
    }
}
