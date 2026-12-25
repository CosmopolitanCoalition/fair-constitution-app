<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Flows\Box\SetupHelp;
use App\Services\Flows\FlowRegistry;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupRecipes;
use App\Services\Node\FirstRun;
use App\Services\Payments\Providers\PaymentProviders;
use App\Support\SetupSteps;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * a11y:page-list: every GET route with what it answers, for the accessibility sweep.
 *
 * A route is a page when its action renders an Inertia component or a Blade view. The
 * answer comes from the source of the action and the declared return type, so a data
 * endpoint outside /api is known without a hand list. The command reads the router and
 * the source files only. It opens no database.
 *
 *   kind       page | view | redirect | data | file | unknown
 *   components the Inertia components or views the action can render
 *   wheres     the pattern of each parameter that has one (a list like "a|b" gives samples)
 *   samples    addresses from the lists in the code (setup steps, guides, flows), no record needed
 *
 * tests/browser/roster/refresh-route-list.mjs keeps the output in the repository.
 */
final class A11yPageListCommand extends Command
{
    protected $signature = 'a11y:page-list';

    protected $description = 'Print every GET route as JSON, with what it answers (page, data, file, redirect). Read only.';

    private const DEPTH = 4;

    public function handle(): int
    {
        $router = app('router');
        $samples = $this->samples();
        $rows = [];

        /** @var Route $route */
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            [$kind, $components] = $this->describe($route);
            $rows[] = [
                'uri' => '/'.ltrim($route->uri(), '/'),
                'name' => $route->getName(),
                'middleware' => array_values(array_map(
                    static fn ($m): string => is_string($m) ? $m : 'closure',
                    $router->gatherRouteMiddleware($route),
                )),
                'action' => str_replace('App\\Http\\Controllers\\', '', $route->getActionName()),
                'kind' => $kind,
                'components' => $components,
                'wheres' => (object) $route->wheres,
                'samples' => $samples['/'.ltrim($route->uri(), '/')] ?? [],
            ];
        }

        $this->output->writeln((string) json_encode($rows, JSON_UNESCAPED_SLASHES), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * Addresses that come from the lists in the code: the setup steps, the guides, the flows.
     * One address for each different page component, and two or three of a kind that repeats.
     *
     * @return array<string, list<string>>
     */
    private function samples(): array
    {
        $rehearsal = [];
        $shown = [];
        foreach (SetupSteps::all() as $row) {
            $id = (string) $row['id'];
            $handler = rescue(fn () => SetupSteps::handler($id), null, false);
            $component = $handler?->component() ?? '';
            if ($component !== '' && ! isset($shown[$component])) {
                $shown[$component] = true;
                $rehearsal[] = $id;
            }
        }
        $flows = rescue(fn () => app(FlowRegistry::class)->ids(), [], false);
        $guides = rescue(fn () => ConnectGuides::ids(), [], false);
        $pay = rescue(fn () => array_values(array_intersect(PaymentProviders::ids(), $guides)), [], false);
        // A guide that only an organization can open has no page at the address of a person (it answers 404).
        $own = rescue(fn () => array_values(array_filter($guides, static fn (string $id): bool => Integrations::validKey($id) && SetupRecipes::service($id) !== null)), [], false);
        $help = rescue(fn () => array_keys(SetupHelp::all()), [], false);
        $at = static fn (string $base, array $ids): array => array_map(static fn ($id): string => $base.$id, $ids);

        return [
            '/setup/rehearsal/{step?}' => $at('/setup/rehearsal/', $rehearsal),
            '/setup/walk/{step}' => $at('/setup/walk/', array_slice($rehearsal, 0, 1)),
            '/setup/stage/{id}' => $at('/setup/stage/', array_slice($rehearsal, 0, 2)),
            '/setup/personal/{step?}' => $at('/setup/personal/', FirstRun::STEPS),
            '/setup/step/{n}' => $at('/setup/step/', range(0, 6)),
            '/connections/services/{provider}/setup' => array_map(static fn (string $id): string => "/connections/services/$id/setup", array_slice($own, 0, 2)),
            '/connections/payments/{provider}/setup' => array_map(static fn (string $id): string => "/connections/payments/$id/setup", $pay),
            '/connections/setup/{recipe}' => ['/connections/setup/mail_imap'],
            '/help/setup/{service}' => $at('/help/setup/', array_slice($help, 0, 2)),
            '/flows/{flow}' => $at('/flows/', array_slice($flows, 0, 3)),
            '/tour/flows/{flow}' => $at('/tour/flows/', array_slice($flows, 0, 1)),
            '/journeys/{id}' => $at('/journeys/', array_slice(array_keys((array) config('cga.journeys')), 0, 1)),
            '/demo/{kind}' => ['/demo/legislature', '/demo/executive', '/demo/court'],
            '/legislature/{sub?}' => ['/legislature/session'],
            '/system/translations/review/{locale}' => ['/system/translations/review/es'],
        ];
    }

    /** @return array{0:string,1:list<string>} */
    private function describe(Route $route): array
    {
        $action = $this->reflect($route);
        if ($action === null) {
            return ['unknown', []];
        }

        $seen = [];
        $source = $this->sourceOf($action, self::DEPTH, $seen);
        // An action that hands the request to another controller: app(OtherController::class)->show(...).
        if ($action instanceof ReflectionMethod && preg_match('/app\((\w+Controller)::class\)->(\w+)\(/', $source, $to) === 1) {
            $other = $action->getDeclaringClass()->getNamespaceName().'\\'.$to[1];
            if (method_exists($other, $to[2])) {
                $source .= $this->sourceOf(new ReflectionMethod($other, $to[2]), self::DEPTH, $seen);
            }
        }

        preg_match_all('/(?:Inertia::render|\binertia)\(\s*[\'"]([A-Za-z0-9_\/]+)[\'"]/', $source, $m);
        $components = array_values(array_unique($m[1]));
        if ($components !== [] || preg_match('/(?:Inertia::render|\binertia)\(/', $source) === 1) {
            return ['page', $components];
        }

        $types = $this->returnTypes($action);
        $is = static fn (string $end): bool => array_filter($types, static fn (string $t): bool => str_ends_with($t, $end)) !== [];

        if (preg_match_all('/(?:\bview|View::make|response\(\)->view)\(\s*[\'"]([A-Za-z0-9_.\-]+)[\'"]/', $source, $v) >= 1) {
            return ['view', array_values(array_unique($v[1]))];
        }
        // One action that answers a page to a person and a document to a program: a helper takes the name of the view.
        if (preg_match('/[\'"]text\/html/i', $source) === 1 && preg_match('/\bview\(\s*\$/', $source) === 1
            && preg_match_all('/\$this->\w+\(\s*[\'"]([a-z0-9\-]+(?:\.[a-z0-9\-]+)+)[\'"]/', $source, $v) >= 1) {
            return ['view', array_values(array_unique($v[1]))];
        }
        if ($is('JsonResponse') || preg_match('/response\(\)->json\(|new JsonResponse|JsonResponse\(/', $source) === 1) {
            return ['data', []];
        }
        if ($is('StreamedResponse') || $is('BinaryFileResponse')
            || preg_match('/->download\(|->file\(|streamDownload\(|->stream\(|[\'"]Content-Type[\'"]/i', $source) === 1) {
            return ['file', []];
        }
        if ($is('RedirectResponse') || $is('Redirector') || preg_match('/redirect\(|to_route\(|Redirect::/', $source) === 1
            || str_contains($route->getActionName(), 'RedirectController')) {
            return ['redirect', []];
        }
        if ($types === ['array']) {
            return ['data', []];
        }
        // An HTML page that a service of the app writes, for example a public site of a person.
        if ($action instanceof ReflectionMethod && $is('\\Response')
            && preg_match_all('/(?:\bview|View::make|response\(\)->view)\(\s*[\'"]([A-Za-z0-9_.\-]+)[\'"]/', $this->servicesOf($action, $source), $v) >= 1) {
            return ['view', array_values(array_unique($v[1]))];
        }

        return ['unknown', []];
    }

    private function reflect(Route $route): ?ReflectionFunctionAbstract
    {
        $uses = $route->getAction('uses');
        try {
            if ($uses instanceof \Closure) {
                return new ReflectionFunction($uses);
            }
            if (is_string($uses)) {
                [$class, $method] = array_pad(explode('@', $uses, 2), 2, '__invoke');

                return new ReflectionMethod($class, $method);
            }
        } catch (\ReflectionException) {
            return null;
        }

        return null;
    }

    /**
     * The text of the action and of the methods of the same class it calls.
     *
     * @param array<string, bool> $seen
     */
    private function sourceOf(ReflectionFunctionAbstract $f, int $depth, array &$seen): string
    {
        $file = $f->getFileName();
        if ($file === false || $f->getStartLine() === false) {
            return '';
        }
        $key = $file.':'.$f->getStartLine();
        if (isset($seen[$key])) {
            return '';
        }
        $seen[$key] = true;

        $lines = array_slice((array) file($file), $f->getStartLine() - 1, $f->getEndLine() - $f->getStartLine() + 1);
        $text = implode('', $lines);
        if ($depth === 0 || ! $f instanceof ReflectionMethod) {
            return $text;
        }

        preg_match_all('/(?:\$this->|self::|static::|parent::)([A-Za-z_]\w*)\(/', $text, $m);
        foreach (array_unique($m[1]) as $name) {
            $class = $f->getDeclaringClass();
            if ($class->hasMethod($name)) {
                $text .= "\n".$this->sourceOf($class->getMethod($name), $depth - 1, $seen);
            }
        }

        return $text;
    }

    /** The text of the methods that the source calls on the injected services of its class. */
    private function servicesOf(ReflectionMethod $action, string $source): string
    {
        $class = $action->getDeclaringClass();
        $text = '';
        preg_match_all('/\$this->([A-Za-z_]\w*)->([A-Za-z_]\w*)\(/', $source, $calls, PREG_SET_ORDER);
        $seen = [];
        foreach ($calls as [, $property, $method]) {
            $type = $class->hasProperty($property) ? $class->getProperty($property)->getType() : null;
            if (! $type instanceof ReflectionNamedType || ! str_starts_with($type->getName(), 'App\\') || ! method_exists($type->getName(), $method)) {
                continue;
            }
            // "missing" is the not-found page of every address, so it says nothing about this one.
            if ($method !== 'missing') {
                $text .= $this->sourceOf(new ReflectionMethod($type->getName(), $method), self::DEPTH, $seen);
            }
        }

        return $text;
    }

    /** @return list<string> */
    private function returnTypes(ReflectionFunctionAbstract $f): array
    {
        $type = $f->getReturnType();
        if ($type instanceof ReflectionNamedType) {
            return [$type->getName()];
        }
        if ($type instanceof ReflectionUnionType) {
            return array_values(array_map(static fn ($t): string => (string) $t, $type->getTypes()));
        }

        return [];
    }
}
