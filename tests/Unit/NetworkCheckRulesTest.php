<?php

namespace Tests\Unit;

use App\Services\Reach\NetworkCheck;
use App\Services\Reach\NetworkProbe;
use App\Services\Reach\PeerPortCheck;
use App\Services\Reach\RouterGuide;
use Tests\TestCase;

/**
 * Lane S2 (wn-reach-check) - the pure rules of the network check: address classes, carrier-grade
 * NAT detection, the route table and NAT-PMP readers, the verdict choice, the router list schema,
 * and how a linked node's answer is read. No network call is made.
 */
final class NetworkCheckRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No linked node is asked in these rules.
        $this->app->instance(PeerPortCheck::class, new class extends PeerPortCheck
        {
            public function __construct() {}

            public function ask(): ?array
            {
                return null;
            }
        });
    }

    public function test_carrier_grade_nat_is_the_shared_range_only(): void
    {
        foreach (['100.64.0.1', '100.100.10.10', '100.127.255.254'] as $ip) {
            $this->assertTrue(NetworkCheck::isCgnat($ip), $ip);
            $this->assertFalse(NetworkCheck::isPublic($ip), $ip);
        }
        foreach (['100.63.255.255', '100.128.0.0', '192.168.1.1', '8.8.8.8', '::1', 'not an ip'] as $ip) {
            $this->assertFalse(NetworkCheck::isCgnat($ip), $ip);
        }
    }

    public function test_address_classes(): void
    {
        foreach (['10.0.0.5', '172.16.0.1', '172.31.255.1', '192.168.1.40', 'fd00::1'] as $ip) {
            $this->assertTrue(NetworkCheck::isPrivate($ip), $ip);
            $this->assertFalse(NetworkCheck::isPublic($ip), $ip);
        }
        foreach (['8.8.8.8', '1.1.1.1', '172.32.0.1', '2001:4860:4860::8888'] as $ip) {
            $this->assertFalse(NetworkCheck::isPrivate($ip), $ip);
            $this->assertTrue(NetworkCheck::isPublic($ip), $ip);
        }
        $this->assertTrue(NetworkCheck::isContainerRange('172.18.0.1'));
        $this->assertFalse(NetworkCheck::isContainerRange('192.168.1.1'));
        $this->assertTrue(NetworkCheck::isLoopbackOrLinkLocal('127.0.0.1'));
        $this->assertTrue(NetworkCheck::isLoopbackOrLinkLocal('169.254.10.1'));
        $this->assertTrue(NetworkCheck::isLoopbackOrLinkLocal('fe80::1'));
        $this->assertFalse(NetworkCheck::isLoopbackOrLinkLocal('192.168.1.40'));
    }

    public function test_the_default_gateway_is_read_from_the_route_table(): void
    {
        $table = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
            ."eth0\t0001A8C0\t00000000\t0001\t0\t0\t0\t00FFFFFF\t0\t0\t0\n"
            ."eth0\t00000000\t0101A8C0\t0003\t0\t0\t100\t00000000\t0\t0\t0\n";
        $this->assertSame('192.168.1.1', NetworkCheck::defaultGateway($table));
        $this->assertNull(NetworkCheck::defaultGateway("Iface\tDestination\tGateway\neth0\t0001A8C0\t00000000\n"));
        $this->assertNull(NetworkCheck::defaultGateway(''));
    }

    public function test_a_nat_pmp_answer_is_read_only_on_success(): void
    {
        $ok = "\x00\x80\x00\x00".pack('N', 1234).inet_pton('100.70.1.2');
        $this->assertSame('100.70.1.2', NetworkProbe::readNatPmp($ok));
        $refused = "\x00\x80\x00\x03".pack('N', 1234).inet_pton('0.0.0.0');
        $this->assertNull(NetworkProbe::readNatPmp($refused));
        $this->assertNull(NetworkProbe::readNatPmp("\x00\x80"));
        $this->assertNull(NetworkProbe::readNatPmp("\x01\x80\x00\x00".pack('N', 1).inet_pton('1.2.3.4')));
    }

    public function test_the_verdict_names_one_way(): void
    {
        $check = app(NetworkCheck::class);
        $rows = fn (array $states) => array_map(fn ($id) => ['id' => $id, 'state' => $states[$id] ?? 'unknown'], NetworkCheck::CHECKS);

        $this->assertSame(['reachable', 'tunnel_up'], $this->way($check->verdict($rows(['tunnel' => 'pass', 'cgnat' => 'fail']))));
        $this->assertSame(['reachable', 'ports_open'], $this->way($check->verdict($rows(['ports' => 'pass', 'public' => 'pass']))));
        $this->assertSame(['tunnel', 'cgnat'], $this->way($check->verdict($rows(['public' => 'pass', 'cgnat' => 'fail', 'ports' => 'fail']))));
        $this->assertSame(['tunnel', 'double_nat'], $this->way($check->verdict($rows(['public' => 'pass', 'cgnat' => 'unknown', 'double_nat' => 'fail']))));
        $this->assertSame(['tunnel', 'no_public'], $this->way($check->verdict($rows(['public' => 'fail']))));
        $this->assertSame(['open_ports', 'router_ok'], $this->way($check->verdict($rows(['public' => 'pass', 'cgnat' => 'pass', 'double_nat' => 'pass', 'ports' => 'fail']))));
        // The router could not be asked: the way that needs no router change.
        $this->assertSame(['tunnel', 'unsure'], $this->way($check->verdict($rows(['public' => 'pass', 'ports' => 'fail']))));

        foreach (NetworkCheck::WAYS as $way) {
            $this->assertContains($way, ['reachable', 'open_ports', 'tunnel']);
        }
    }

    public function test_the_verdict_steps_come_from_the_router_list(): void
    {
        $check = app(NetworkCheck::class);
        $rows = array_map(fn ($id) => ['id' => $id, 'state' => in_array($id, ['public', 'cgnat', 'double_nat'], true) ? 'pass' : 'unknown'], NetworkCheck::CHECKS);

        $v = $check->verdict($rows, ['box' => '192.168.1.40', 'gateway' => '192.168.1.1', 'router_about' => ['Netgate', 'pfSense']]);
        $this->assertSame('pfsense', $v['router']['id']);
        $this->assertTrue($v['router']['matched']);
        $this->assertNotEmpty($v['steps']);
        $this->assertStringContainsString('192.168.1.40', implode(' ', $v['steps']));

        $v = $check->verdict($rows, []);
        $this->assertSame('generic', $v['router']['id']);
        $this->assertFalse($v['router']['matched']);
        $text = implode(' ', $v['steps']);
        $this->assertStringNotContainsString('{box}', $text);
        $this->assertStringNotContainsString('{gateway}', $text);

        $cg = array_map(fn ($r) => $r['id'] === 'cgnat' ? ['id' => 'cgnat', 'state' => 'fail'] : $r, $rows);
        $v = $check->verdict($cg, []);
        $this->assertSame('tunnel', $v['way']);
        $this->assertSame('cgnat', $v['router']['id']);
        $this->assertNotEmpty($v['notes']);
    }

    public function test_the_router_list_follows_its_schema(): void
    {
        $guide = new RouterGuide;
        $this->assertSame([], $guide->faults());
        $ids = array_column($guide->entries(), 'id');
        foreach (['generic', 'pfsense', 'unifi', 'cgnat'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertSame('generic', $guide->router(['Some Maker', 'Model X'])['id']);
        $this->assertSame('unifi', $guide->router(['Ubiquiti Inc.', 'UniFi Dream Machine'])['id']);
        $this->assertSame('cgnat', $guide->provider('cgnat')['id']);
        $this->assertNull($guide->provider('unknown-sign'));
    }

    public function test_a_port_counts_only_when_this_box_answered(): void
    {
        $nonce = 'one-time-value';
        $mine = hash('sha256', $nonce);
        $r = PeerPortCheck::read(['state' => 'done', 'seen' => '8.8.8.8', 'ports' => ['80' => ['answered' => true, 'reach' => $mine], '443' => ['answered' => true, 'reach' => null]]], $nonce);
        $this->assertSame(['state' => 'done', 'seen' => '8.8.8.8', 'ports' => [80 => true, 443 => false]], $r);

        // Another site or the router answered: it does not count.
        $r = PeerPortCheck::read(['state' => 'done', 'seen' => '8.8.8.8', 'ports' => [80 => ['answered' => true, 'reach' => hash('sha256', 'other')], 443 => ['answered' => false]]], $nonce);
        $this->assertSame([80 => false, 443 => false], $r['ports']);

        $this->assertSame('private', PeerPortCheck::read(['state' => 'private', 'seen' => '192.168.1.9'], $nonce)['state']);
        $this->assertSame('silent', PeerPortCheck::read(['nonsense' => true], $nonce)['state']);
    }

    /** @return array{0: string, 1: string} */
    private function way(array $v): array
    {
        return [$v['way'], $v['reason']];
    }
}
