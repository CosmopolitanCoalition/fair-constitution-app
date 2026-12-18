<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Models\AuditEntry;
use App\Models\User;
use App\Support\SettingLabels;
use App\Support\StatusWords;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * Lane R6 (plain words from the server): what a person reads carries no form id, workflow,
 * clock or role code and no stage note. The codes stay in the audit chain, the API payload
 * fields and a folded "Reference" line; they never sit in a flash message or a visible prop.
 *
 * Three checks, on the sqlite fixture connection with no tables:
 *   1. Every engine-backed write of the civic controllers is run against a recording engine.
 *      The flash message it leaves is read back and checked (a write that needs a table is
 *      skipped; a floor on the count keeps the check honest).
 *   2. The prop builders that need no database (setting notes, panel rules, advocate filing
 *      kinds and case states, community standards, status words, setting names) are rendered
 *      and every string in them is checked.
 *   3. The literal sentences in visible positions of the civic controllers and services
 *      (flash, errors, abort, label/note/title/detail/basis/rule fields) are checked at source.
 */
class ServerWordsPlainTest extends TestCase
{
    /** The patterns a person must never read. */
    private const CODES = '/F-[A-Z]{3}-\d|\bWF-[A-Z]{3}-\d|\bCLK-\d\d|\bR-\d\d\b|\bPhase [A-Z]\b|\(forming|arrives in|ledger #|\bstub\b/';

    /** The controllers whose main routes this lane covers. */
    private const CONTROLLERS = [
        \App\Http\Controllers\Legislature\OversightController::class,
        \App\Http\Controllers\Legislature\BillController::class,
        \App\Http\Controllers\Legislature\CommitteeController::class,
        \App\Http\Controllers\Legislature\SessionController::class,
        \App\Http\Controllers\Legislature\ReferendumController::class,
        \App\Http\Controllers\Legislature\EmergencyPowerController::class,
        \App\Http\Controllers\Legislature\BudgetController::class,
        \App\Http\Controllers\Legislature\ChamberController::class,
        \App\Http\Controllers\Civic\PetitionController::class,
        \App\Http\Controllers\Civic\HallsController::class,
        \App\Http\Controllers\Civic\PublicSquareController::class,
        \App\Http\Controllers\Elections\VacancyController::class,
        \App\Http\Controllers\Elections\CandidacyController::class,
        \App\Http\Controllers\Executive\ExecutiveActionController::class,
        \App\Http\Controllers\Executive\DepartmentController::class,
        \App\Http\Controllers\Executive\DepartmentReportingController::class,
        \App\Http\Controllers\Judiciary\AdvocateController::class,
        \App\Http\Controllers\Judiciary\CaseController::class,
        \App\Http\Controllers\Judiciary\ChallengeController::class,
        \App\Http\Controllers\Organizations\OrganizationController::class,
        \App\Http\Controllers\Organizations\TransferController::class,
        \App\Http\Controllers\Economy\EconomyActionController::class,
        \App\Http\Controllers\Rooms\RoomDirectoryController::class,
    ];

    /** Services whose sentences reach a page or a flash. */
    private const SERVICES = [
        'app/Services/TodayFeedService.php',
        'app/Services/Executive/BoardGovernorService.php',
        'app/Services/Executive/DepartmentService.php',
        'app/Services/Judiciary/JudicialSeatService.php',
        'app/Services/Legislature/CommitteeService.php',
        'app/Services/Legislature/OversightService.php',
        'app/Support/StatusWords.php',
        'app/Support/SettingLabels.php',
    ];

    public function test_flash_messages_of_engine_actions_are_plain(): void
    {
        $calls = [];
        $engine = new class($calls) extends ConstitutionalEngine
        {
            public function __construct(private array &$calls) {}

            public function file(string $formId, ?User $actor, array $payload): EngineResult
            {
                $this->calls[] = $formId;

                return new EngineResult($formId, (new AuditEntry)->forceFill(['seq' => 1]), $payload);
            }
        };
        $this->app->instance(ConstitutionalEngine::class, $engine);

        $actor = (new User)->forceFill(['id' => (string) Str::uuid(), 'name' => 'Ada Reader']);
        $flashes = [];
        foreach (self::CONTROLLERS as $class) {
            $source = (string) file_get_contents((new ReflectionClass($class))->getFileName());
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class || $method->isConstructor() || $method->isStatic()) {
                    continue;
                }
                $args = $this->arguments($method, $actor);
                if ($args === null || ! $this->methodFilesAndFlashes($source, $method)) {
                    continue;
                }
                $this->app['session.store']->flush();
                try {
                    $response = $method->invokeArgs($this->app->make($class), $args);
                } catch (\Throwable) {
                    continue; // needs a table or a row this fixture does not hold
                }
                if (! $response instanceof RedirectResponse) {
                    continue;
                }
                foreach (['status', 'success', 'message'] as $key) {
                    $text = $this->app['session.store']->get($key);
                    if (is_string($text) && $text !== '') {
                        $flashes[$class.'::'.$method->getName()] = $text;
                    }
                }
            }
        }

        $this->assertGreaterThanOrEqual(15, count($flashes), 'Too few engine actions rendered a flash; the check would be empty. Rendered: '.implode(', ', array_keys($flashes)));
        $this->assertSame([], $this->offenders($flashes), 'A flash message shows a code or a stage note.');
    }

    public function test_prop_builders_render_plain_words(): void
    {
        $rendered = [
            'SettingsController::meta' => $this->callPrivate(\App\Http\Controllers\Legislature\SettingsController::class, 'meta'),
            'JudiciaryController::panelRule' => $this->callPrivate(\App\Http\Controllers\Judiciary\JudiciaryController::class, 'panelRule'),
            'AdvocateController::filingTypes' => $this->callPrivate(\App\Http\Controllers\Judiciary\AdvocateController::class, 'filingTypes'),
            'AdvocateController::stateLabels' => $this->callPrivate(\App\Http\Controllers\Judiciary\AdvocateController::class, 'stateLabels'),
            'PublicSquareController::communityStandards' => $this->callPrivate(\App\Http\Controllers\Civic\PublicSquareController::class, 'communityStandards'),
            'StatusWords' => array_map(fn (string $state) => StatusWords::word($state), array_keys(StatusWords::words())),
            'StatusWords::election' => StatusWords::election('special', 'ranked_open'),
            'SettingLabels' => SettingLabels::options(array_keys(SettingLabels::names())),
        ];

        $strings = [];
        foreach ($rendered as $where => $value) {
            if (is_string($value)) {
                $strings[$where] = $value;

                continue;
            }
            array_walk_recursive($value, function ($leaf, $key) use (&$strings, $where) {
                if (is_string($leaf)) {
                    $strings[$where.'.'.$key.'#'.count($strings)] = $leaf;
                }
            });
        }

        $this->assertNotEmpty($strings);
        $this->assertSame([], $this->offenders($strings), 'A rendered prop shows a code or a stage note.');
        $this->assertSame('Special election · Ranked voting open', StatusWords::election('special', 'ranked_open'));
        $this->assertSame('Jury seated', StatusWords::word('jury_empaneled'));
    }

    public function test_visible_literals_in_the_civic_controllers_are_plain(): void
    {
        $files = array_map(fn (string $class) => (new ReflectionClass($class))->getFileName(), self::CONTROLLERS);
        foreach (self::SERVICES as $rel) {
            $files[] = base_path($rel);
        }

        // A string literal in a visible position: __('…'), a flash, an error bag, an abort,
        // or a display field of a prop row.
        $visible = '/(?:__\(\s*|->with\(\s*\'(?:status|success|message)\'\s*,\s*|withErrors\(\s*\[[^\]]*?=>\s*|abort(?:_if|_unless)?\([^,]*,\s*\d+\s*,\s*|\'(?:label|note|title|detail|basis|rule|threshold_gloss|desc|scope_label|court_label|declared_by|banner|what|part)\'\s*=>\s*)(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/';
        $found = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all($visible, $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$literal, $offset]) {
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $found[basename($file).':'.$line] = stripcslashes(substr($literal, 1, -1));
            }
        }

        $this->assertGreaterThan(200, count($found), 'The source scan found too few visible sentences.');
        $this->assertSame([], $this->offenders($found), 'A visible sentence in the source shows a code or a stage note.');
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @param  array<string, string>  $strings  @return array<string, string> */
    private function offenders(array $strings): array
    {
        return array_filter($strings, fn (string $text) => preg_match(self::CODES, $text) === 1);
    }

    /** True when the method's own body files a form and leaves a flash. */
    private function methodFilesAndFlashes(string $source, ReflectionMethod $method): bool
    {
        $lines = explode("\n", $source);
        $body = implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        return str_contains($body, 'engine->file(') && str_contains($body, "->with('status'");
    }

    /**
     * Build call arguments: a POST Request from the actor, and an unsaved model for each
     * route-bound model parameter. Null when a parameter has no safe value.
     *
     * @return list<mixed>|null
     */
    private function arguments(ReflectionMethod $method, User $actor): ?array
    {
        $args = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType) {
                return null;
            }
            if ($type->isBuiltin()) {
                if ($type->getName() !== 'string') {
                    return null;
                }
                $args[] = $parameter->getName() === 'how' ? 'accept' : (string) Str::uuid();

                continue;
            }
            $name = $type->getName();
            if (is_a($name, Request::class, true)) {
                $request = $name::create('/', 'POST', ['kind' => 'impeachment', 'action' => 'open', 'value' => 'yes']);
                $request->setUserResolver(fn () => $actor);
                $request->setLaravelSession($this->app['session.store']);
                $args[] = $request;
            } elseif (is_a($name, Model::class, true)) {
                $model = new $name;
                $model->forceFill([$model->getKeyName() => (string) Str::uuid()]);
                foreach (['jurisdiction_id', 'legislature_id', 'organization_id', 'judiciary_id'] as $column) {
                    $model->setAttribute($column, (string) Str::uuid());
                }
                $model->exists = true;
                $args[] = $model;
            } else {
                return null;
            }
        }

        return $args;
    }

    private function callPrivate(string $class, string $method): mixed
    {
        $reflection = new ReflectionMethod($class, $method);
        $reflection->setAccessible(true);

        return $reflection->isStatic()
            ? $reflection->invoke(null)
            : $reflection->invoke($this->app->make($class));
    }
}
