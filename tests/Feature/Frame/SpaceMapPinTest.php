<?php

namespace Tests\Feature\Frame;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Lane F1 (the one frame): THE ROUTE-TO-SPACE PIN. resources/js/lib/spaces.js owns the map of
 * every address to one of the five spaces (me, household, organizations, community, box), or to
 * 'none' for an address outside the signed-in frame. This test reads the rule lines of that file
 * and fails when a NAMED GET route of the router has no space. The JS pin
 * (tests/js/spaces.test.mjs) checks the route files and the page registry.
 */
class SpaceMapPinTest extends TestCase
{
    private const SPACES = ['me', 'household', 'organizations', 'community', 'box', 'none'];

    /** @return array<string, string> prefix => space */
    private function rules(): array
    {
        $text = (string) file_get_contents(base_path('resources/js/lib/spaces.js'));
        preg_match_all("/^\\s*\\['(\\/[^']*)', '(me|household|organizations|community|box|none)'\\],\\s*$/m", $text, $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as [, $prefix, $space]) {
            $rules[$prefix] = $space;
        }

        return $rules;
    }

    /** The space of a route address: the longest prefix wins; '/' matches the front page only. */
    private function spaceOf(string $uri, array $rules): ?string
    {
        $path = '/'.ltrim($uri, '/');
        $path = strlen($path) > 1 ? rtrim($path, '/') : $path;
        $best = null;
        $len = -1;
        foreach ($rules as $prefix => $space) {
            $hit = $prefix === '/' ? $path === '/' : ($path === $prefix || str_starts_with($path, $prefix.'/'));
            if ($hit && strlen($prefix) > $len) {
                [$best, $len] = [$space, strlen($prefix)];
            }
        }

        return $best;
    }

    public function test_the_owner_file_has_rules_for_each_space(): void
    {
        $rules = $this->rules();
        $this->assertGreaterThan(100, count($rules), 'the rule reader found too few lines in resources/js/lib/spaces.js');
        foreach (self::SPACES as $space) {
            $this->assertContains($space, $rules, "no rule maps to $space");
        }
    }

    public function test_every_named_get_route_has_a_space(): void
    {
        $rules = $this->rules();
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || $route->getName() === null) {
                continue;
            }
            if ($this->spaceOf($route->uri(), $rules) === null) {
                $missing[] = $route->getName().' /'.$route->uri();
            }
        }
        $this->assertSame([], $missing, 'These named GET routes have no space. Add a rule line to resources/js/lib/spaces.js.');
    }

    public function test_the_frame_pages_sit_in_their_spaces(): void
    {
        $rules = $this->rules();
        $this->assertSame('household', $this->spaceOf('spaces/household', $rules));
        $this->assertSame('organizations', $this->spaceOf('spaces/organizations', $rules));
        $this->assertSame('community', $this->spaceOf('spaces/community', $rules));
        $this->assertSame('box', $this->spaceOf('spaces/box/setup', $rules));
        $this->assertSame('me', $this->spaceOf('keys', $rules));
        $this->assertSame('me', $this->spaceOf('workspace', $rules));
    }
}
