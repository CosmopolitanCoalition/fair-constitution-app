<?php

namespace Tests\Unit;

use App\Console\Commands\A11ySweepAccountCommand;
use App\Console\Concerns\GuardsSyntheticData;
use App\Http\Controllers\Demo\SimConsoleController;
use App\Support\DemoBox;
use App\Support\GameMode;
use App\Support\InstanceClass;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Work row W-1023 (operator ruling 2026-12-19, night): "Demo data is active only in the tour
 * mode; outside it everything is live."
 *
 * The places found in the code that show or make demo data outside practice and the tour, each
 * behind the one owner App\Support\DemoBox (scale_demo or sandbox). No database: the class of the
 * box is set through its test seam. The simulation mode of the community and the display demo
 * have their own tests on the sqlite fixture (CommunityModeTest, DemoDisplaySwitchTest).
 */
final class DemoDataBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        InstanceClass::flush();
        GameMode::flush();
        parent::tearDown();
    }

    private function box(string $class, ?string $mode): void
    {
        InstanceClass::override($class);
        GameMode::override($mode);
    }

    public function test_a_demo_class_box_is_scale_demo_or_sandbox_and_nothing_else(): void
    {
        $this->box(InstanceClass::PRODUCTION, GameMode::PRODUCTION);
        self::assertFalse(DemoBox::is());
        $this->box(InstanceClass::PRODUCTION, null);
        self::assertFalse(DemoBox::is(), 'a world that has not chosen is live');
        $this->box(InstanceClass::SCALE_DEMO, GameMode::PRODUCTION);
        self::assertTrue(DemoBox::is());
        $this->box(InstanceClass::PRODUCTION, GameMode::SANDBOX);
        self::assertTrue(DemoBox::is());

        // The command guard reads the same owner.
        $guard = (string) file_get_contents((new \ReflectionClass(GuardsSyntheticData::class))->getFileName());
        self::assertStringContainsString('if (DemoBox::is()) {', $guard);
    }

    public function test_the_simulated_world_console_and_its_two_read_addresses_are_not_found_on_a_live_box(): void
    {
        $this->box(InstanceClass::PRODUCTION, GameMode::PRODUCTION);
        $gate = new ReflectionMethod(SimConsoleController::class, 'demoBoxOnly');
        $controller = (new \ReflectionClass(SimConsoleController::class))->newInstanceWithoutConstructor();
        try {
            $gate->invoke($controller);
            self::fail('A live box served the simulated world console.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
        $this->box(InstanceClass::SCALE_DEMO, GameMode::PRODUCTION);
        $gate->invoke($controller);

        // Each of the three public reads calls the gate first.
        foreach (['show', 'progress', 'rails'] as $method) {
            $m = new ReflectionMethod(SimConsoleController::class, $method);
            $lines = array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1);
            self::assertStringContainsString('$this->demoBoxOnly();', $lines[2], $method.' calls the gate before any read');
        }
        // The three addresses are the three reads the row names.
        foreach (['simworld.console' => 'show', 'api.simworld.progress' => 'progress', 'api.simworld.rails' => 'rails'] as $name => $method) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route);
            self::assertStringEndsWith('SimConsoleController@'.$method, (string) $route->getActionName());
        }
    }

    public function test_the_command_that_makes_a_test_resident_carries_the_guard(): void
    {
        self::assertContains(GuardsSyntheticData::class, class_uses(A11ySweepAccountCommand::class));
        $m = new ReflectionMethod(A11ySweepAccountCommand::class, 'handle');
        $body = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        $guard = strpos($body, '$this->guardSyntheticData()');
        self::assertNotFalse($guard);
        self::assertLessThan(strpos($body, 'DB::table('), $guard, 'the guard runs before the first read');
        self::assertLessThan(strpos($body, 'User::create('), $guard, 'the guard runs before the account is made');

        // On a live box the command refuses and makes nothing.
        $this->box(InstanceClass::PRODUCTION, GameMode::PRODUCTION);
        $this->artisan('a11y:sweep-account')->assertExitCode(1);
    }

    public function test_the_menu_the_tour_and_the_lessons_show_demo_data_on_a_demo_class_box_only(): void
    {
        $root = dirname(__DIR__, 2);
        $surfaces = (string) file_get_contents($root.'/resources/js/registry/surfaces.js');
        // The menu row of the simulated world is marked, and the menu reads the mark.
        self::assertMatchesRegularExpression("/\\{ id: 'simworld',[^}]*demoBox: true \\}/", $surfaces);
        $menu = (string) file_get_contents($root.'/resources/js/Components/ShellV2/MenuNav.vue');
        self::assertStringContainsString('(!i.demoBox || instance.value.demo === true || instance.value.sandbox === true)', $menu);
        // No stop of the tour holds the id of a demo row: the tour opens lists and pages of the box itself.
        preg_match('/export const TOUR = \[(.*?)\n\];/s', $surfaces, $tour);
        self::assertNotEmpty($tour);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $tour[1]);
        self::assertStringContainsString("{ act: 'Live rooms', href: '/rooms', title: 'A live committee hearing'", $tour[1]);
        // The general demo recording stands in for a lesson film on a demo class box only.
        $lesson = (string) file_get_contents($root.'/resources/js/Pages/Learn/Lesson.vue');
        self::assertStringContainsString('const showFilm = computed(() => Boolean(props.video) && (!videoIsDefault.value || demoBox.value));', $lesson);
        self::assertStringContainsString('<FrameCard v-if="showFilm"', $lesson);
        $flyout = (string) file_get_contents($root.'/resources/js/Components/ShellV2/LearnFlyout.vue');
        self::assertStringContainsString('!assignedVideo.value && authoredIsDefault.value && demoBox.value', $flyout);
    }
}
