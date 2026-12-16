<?php

namespace Tests\Unit;

use App\Services\Node\BoxAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0777 (lane address). The address every handed-out link starts with: the saved reach address,
 * then the home-network address from the installer, then the page address when it is not this
 * machine, then the page address. Runs on the sqlite fixture connection. The node_public_access
 * table is made here.
 */
class BoxAddressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_public_access');
        Schema::create('node_public_access', function ($t) {
            $t->uuid('id')->primary();
            $t->string('method', 16)->default('tunnel');
            $t->string('public_host', 253)->nullable();
            $t->uuid('secret_id')->nullable();
            $t->string('last_check_status', 24)->nullable();
            $t->string('last_check_detail', 200)->nullable();
            $t->timestampTz('last_check_at')->nullable();
            $t->uuid('updated_by')->nullable();
            $t->timestampsTz();
        });
        config(['cga.lan_url' => null]);
    }

    private function saveReach(string $host): void
    {
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'tunnel', 'public_host' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function at(string $url): Request
    {
        return Request::create($url);
    }

    public function test_the_saved_reach_address_comes_first(): void
    {
        $this->saveReach('home.example.org');
        config(['cga.lan_url' => 'http://192.168.1.20:8080']);

        foreach (['http://localhost:8080/household', 'http://192.168.1.20:8080/household', 'http://box.example.net/household'] as $page) {
            $r = $this->at($page);
            $this->assertSame('https://home.example.org', BoxAddress::base($r), $page);
            $this->assertSame('reach', BoxAddress::source($r), $page);
            $this->assertNull(BoxAddress::note($r), $page);
            $this->assertSame('https://home.example.org/i/abc', BoxAddress::link('/i/abc', $r), $page);
        }
    }

    public function test_no_link_is_built_from_a_host_header_when_a_saved_address_exists(): void
    {
        $this->saveReach('home.example.org');
        $r = $this->at('http://localhost/household');
        $r->headers->set('Host', 'evil.example.com');
        $this->assertSame('evil.example.com', $r->getHost(), 'The request carries the other host.');
        $this->assertSame('https://home.example.org/i/x', BoxAddress::link('i/x', $r));
    }

    public function test_the_home_network_address_comes_second(): void
    {
        config(['cga.lan_url' => 'http://192.168.1.20:8080/']);

        $local = $this->at('http://localhost:8080/household');
        $this->assertSame('http://192.168.1.20:8080', BoxAddress::base($local));
        $this->assertSame('lan', BoxAddress::source($local));
        $this->assertSame('lan', BoxAddress::note($local), 'The page is open at this machine: the note says the link uses the home-network address.');

        $other = $this->at('http://box.example.net/household');
        $this->assertSame('http://192.168.1.20:8080', BoxAddress::base($other));
        $this->assertSame('lan', BoxAddress::source($other));
        $this->assertNull(BoxAddress::note($other), 'The page is open at another address: no note.');
    }

    public function test_the_request_root_comes_third_and_localhost_last(): void
    {
        $other = $this->at('http://192.168.1.20:8080/household');
        $this->assertSame('http://192.168.1.20:8080', BoxAddress::base($other));
        $this->assertSame('request', BoxAddress::source($other));
        $this->assertNull(BoxAddress::note($other));

        $local = $this->at('http://localhost:8080/household');
        $this->assertSame('http://localhost:8080', BoxAddress::base($local));
        $this->assertSame('localhost', BoxAddress::source($local));
        $this->assertSame('localhost_only', BoxAddress::note($local));

        $loop = $this->at('http://127.0.0.1/household');
        $this->assertSame('localhost', BoxAddress::source($loop));
        $this->assertSame('localhost_only', BoxAddress::note($loop));
    }

    public function test_the_base_has_no_trailing_slash(): void
    {
        foreach ([null, 'http://192.168.1.20:8080/', 'http://192.168.1.20:8080///'] as $lan) {
            config(['cga.lan_url' => $lan]);
            foreach (['http://localhost/', 'http://box.example.net/a/b/'] as $page) {
                $base = BoxAddress::base($this->at($page));
                $this->assertFalse(str_ends_with($base, '/'), "$base for $page");
                $this->assertSame($base.'/i/abc', BoxAddress::link('/i/abc', $this->at($page)));
                $this->assertSame($base.'/i/abc', BoxAddress::link('i/abc', $this->at($page)));
            }
        }
        $this->saveReach('home.example.org');
        $this->assertSame('https://home.example.org', BoxAddress::base($this->at('http://localhost/')));
    }

    public function test_a_bad_home_network_value_is_ignored(): void
    {
        $bad = ['', '   ', 'not an address', '192.168.1.20:8080', 'ftp://192.168.1.20', 'javascript:alert(1)', 'http://',
            'http://localhost:8080', 'http://127.0.0.1:8080', 'http://user:pw@192.168.1.20', 'http://bad host/', 'http://192.168.1.20/<x>?a=b c',
            'http://'.str_repeat('a', 300).'.example.org', ['http://192.168.1.20'], 8080];
        foreach ($bad as $value) {
            config(['cga.lan_url' => $value]);
            $this->assertNull(BoxAddress::lan(), var_export($value, true));
            $r = $this->at('http://localhost:8080/household');
            $this->assertSame('localhost', BoxAddress::source($r), var_export($value, true));
            $this->assertSame('http://localhost:8080', BoxAddress::base($r), var_export($value, true));
            $this->assertSame('localhost_only', BoxAddress::note($r), var_export($value, true));
        }
        config(['cga.lan_url' => 'https://Box.Home.Arpa:8443/setup']);
        $this->assertSame('https://box.home.arpa:8443', BoxAddress::lan(), 'A good value keeps its scheme, host and port only.');
        config(['cga.lan_url' => 'http://statecraft:8080']);
        $this->assertSame('http://statecraft:8080', BoxAddress::lan(), 'A one-label machine name is a home-network address.');
    }

    public function test_a_new_saved_reach_address_is_the_base_at_once(): void
    {
        config(['cga.lan_url' => 'http://192.168.1.20:8080']);
        $r = $this->at('http://localhost/household');
        $this->assertSame('lan', BoxAddress::source($r));
        $this->saveReach('reach.example.org');
        $this->assertSame('https://reach.example.org', BoxAddress::base($r), 'SelfAddress::saved() reads the table each time: no cache, no settings file.');
        $this->assertSame('reach', BoxAddress::source($r));
    }
}
