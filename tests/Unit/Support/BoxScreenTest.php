<?php

namespace Tests\Unit\Support;

use App\Support\BoxScreen;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/** The kind of the box's own screen goes with every redirect of /pair (a real box, 2026-12-30). */
class BoxScreenTest extends TestCase
{
    public function test_the_kind_goes_with_the_redirect_and_nothing_else_does(): void
    {
        $tv = Request::create('/pair?name=box&kind=tv&screen=tv');
        $this->assertSame('/first-start?screen=tv', BoxScreen::with($tv, '/first-start'));
        $this->assertSame('/workspace?a=1&screen=tv#x', BoxScreen::with($tv, '/workspace?a=1#x'));
        $this->assertSame('/car', BoxScreen::with(Request::create('/pair?screen=other'), '/car'));
        $this->assertSame('/car', BoxScreen::with(Request::create('/pair?screen[]=tv'), '/car'));
        $this->assertSame('/car', BoxScreen::with(Request::create('/pair'), '/car'));
    }

    public function test_the_pair_page_and_the_gate_use_it(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertSame(3, substr_count((string) file_get_contents($root.'/app/Http/Controllers/Device/DevicePairController.php'), 'redirect(BoxScreen::with('));
        $this->assertStringContainsString('BoxScreen::with($request, \App\Services\FirstStart\FirstStart::PATH)', (string) file_get_contents($root.'/app/Http/Middleware/RedirectIfSetupIncomplete.php'));
    }
}
