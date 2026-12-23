<?php

namespace Tests\Feature;

use App\Http\Middleware\BrowserToPage;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0568, operator order 2026-12-23: a browser that opens /connections/mailboxes lands on the page
 * that holds the mailbox list. The page that fetches the list still gets the data. The same rule
 * holds for every data address that a menu or a link of a page names.
 */
class BrowserToPageTest extends TestCase
{
    /** What a browser sends when it opens an address as a page: on https, and on http to a home address. */
    private const NAVIGATE = ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8', 'Sec-Fetch-Mode' => 'navigate'];

    private const NAVIGATE_HTTP = ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8', 'Upgrade-Insecure-Requests' => '1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function signIn(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_230000_credential_types', '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_19_110000_create_outside_channels_and_threads',
            '2027_01_06_110000_create_node_mail_tables', '2027_01_30_100000_create_connected_mailboxes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::query()->findOrFail($id));
    }

    public function test_a_browser_lands_on_the_mail_page_and_a_fetch_still_reads_the_list(): void
    {
        $this->signIn();
        foreach ([self::NAVIGATE, self::NAVIGATE_HTTP] as $headers) {
            $this->get('/connections/mailboxes', $headers)->assertRedirect('/workspace/inbox');
        }
        // The page's own fetch, on https and on http, and a program with no such header.
        foreach ([['Accept' => 'application/json', 'Sec-Fetch-Mode' => 'cors'], ['Accept' => 'application/json'], []] as $headers) {
            $this->get('/connections/mailboxes', $headers)->assertOk()->assertHeader('Content-Type', 'application/json')->assertJsonStructure(['data']);
        }
        $this->get('/connections/mailboxes', self::NAVIGATE + ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJsonStructure(['data']);
    }

    public function test_only_a_browser_that_opens_a_page_is_sent_on(): void
    {
        $ask = fn (array $h, string $m = 'GET') => BrowserToPage::opensAPage(Request::create('/x', $m, [], [], [], collect($h)->mapWithKeys(
            fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all()));
        $this->assertTrue($ask(self::NAVIGATE));
        $this->assertTrue($ask(self::NAVIGATE_HTTP));
        $this->assertFalse($ask(self::NAVIGATE, 'POST'));
        $this->assertFalse($ask(self::NAVIGATE + ['X-Inertia' => 'true']));
        $this->assertFalse($ask(['Accept' => 'text/html', 'Sec-Fetch-Mode' => 'cors', 'Upgrade-Insecure-Requests' => '1']));

        // A refusal and a file to keep are given as they are.
        $r = Request::create('/connections/mailboxes', 'GET', [], [], [], ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $step = new BrowserToPage;
        $this->assertSame(302, $step->handle($r, fn () => new JsonResponse([]))->getStatusCode());
        $this->assertSame(403, $step->handle($r, fn () => new JsonResponse([], 403))->getStatusCode());
        $this->assertSame(200, $step->handle($r, fn () => new JsonResponse([], 200, ['Content-Disposition' => 'attachment']))->getStatusCode());
    }

    public function test_each_named_page_is_a_page_and_programs_keep_their_data(): void
    {
        foreach (BrowserToPage::PAGES as $data => $page) {
            $this->assertTrue(BrowserToPage::isPage(strtok($page, '?')), "$data points to $page, which is no page.");
        }
        $this->assertSame('/node/reach', BrowserToPage::pageFor('/node/reach/data'));
        $this->assertSame('/settings/domains', BrowserToPage::pageFor('/settings/domains/list'));
        $this->assertNull(BrowserToPage::pageFor('/api/flows'));
        $this->assertNull(BrowserToPage::pageFor('/.well-known/openid-configuration'));
    }

    /** Every address that a menu, a link or a spoken page name carries is a page, or leads to one. */
    public function test_no_menu_and_no_link_of_a_page_ends_on_plain_data(): void
    {
        $links = [];
        foreach (json_decode((string) file_get_contents(resource_path('registry/pages.json')), true) as $group) {
            foreach (is_array($group) ? $group : [] as $page) {
                if (is_array($page) && is_string($page['href'] ?? null)) {
                    $links[$page['href']] = 'pages.json';
                }
            }
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $f) {
            if (! in_array($f->getExtension(), ['vue', 'js'], true) || str_contains(str_replace('\\', '/', $f->getPathname()), '/i18n/locales/')) {
                continue;
            }
            preg_match_all('~\bhref\b["\']?\s*[:=]\s*["\'`]{1,2}(/[A-Za-z0-9/_.-]*)~', (string) file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $href) {
                $links[$href] ??= $f->getFilename();
            }
        }
        $this->assertGreaterThan(200, count($links));
        $lost = [];
        foreach ($links as $href => $from) {
            try {
                $route = app('router')->getRoutes()->match(Request::create($href, 'GET'));
            } catch (\Throwable) {
                continue; // The start of a longer address, or a file.
            }
            [$class, $method] = array_pad(explode('@', $route->getActionName()), 2, '__invoke');
            if ($class === 'Closure' || ! method_exists($class, $method) || (string) (new \ReflectionMethod($class, $method))->getReturnType() !== JsonResponse::class) {
                continue;
            }
            if (BrowserToPage::pageFor(strtok($href, '?')) === null) {
                $lost[] = "$href ($from)";
            }
        }
        $this->assertSame([], $lost);
    }
}
