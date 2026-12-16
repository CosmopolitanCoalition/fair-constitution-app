<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\Setup\Steps\StepPage;
use App\Support\DisplaySession;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use App\Support\SetupTerminalText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Setup flow wave V1 (W-0767, W-0769): the rehearsal of the setup flow (design stage R, R1 to R8).
 *
 * Routes (middleware auth and SetupRehearsal):
 *   GET  /setup/rehearsal/{step?}               the page, for the owner signed in fully
 *   POST /api/setup/rehearsal/check/{step}      the same validation as the real save, no write
 *
 * The page works on a finished box and on a box still in setup. It never passes through
 * SetupController::index or PersonalFirstRunController::page, and it never calls
 * StepPage::props or StepPage::save: a step with a handler shows its real page component with
 * StepPage::sample, which reads no database. A step with no handler shows a card from the step
 * list. The server holds no rehearsal state; every choice is in the address and the browser.
 *
 * The query: variant, device, secure, model, online (read by SetupContext::rehearsal), and
 * state, speed, freeze, view (read here only, for the page).
 */
class RehearsalController extends Controller
{
    /** The states a sample long task can show (resources/js/lib/rehearsalClock.js). */
    public const STATES = ['running', 'halted', 'connection_lost', 'disk_full', 'needs_review', 'done'];

    /** The clock speeds. */
    public const SPEEDS = [1, 60, 600];

    /** The steps that show the sample long task on their card. */
    public const CLOCK_STEPS = ['S4.1', 'S4.2', 'S4.3'];

    /** The page that Exit opens. */
    public const EXIT_URL = '/settings';

    public function page(Request $request, ?string $step = null): Response
    {
        abort_unless(DisplaySession::operator($request), 403);
        $ctx = SetupContext::rehearsal($request);
        if ($step !== null && SetupSteps::find($step) === null) {
            abort(404);
        }
        $order = $this->ordered($ctx);
        $step ??= SetupSteps::first($ctx) ?? ($order[0] ?? null);
        $query = $this->query($request, $ctx);
        [$back, $next] = $this->neighbours($step, $order, $ctx);
        $view = $request->query('view') === 'all' ? 'all' : 'one';

        // steps: the visible step ids (the foundation contract). rows: one row per step, hidden
        // steps included, for the step picker.
        $rows = [];
        foreach ($order as $id) {
            $row = SetupSteps::find($id) ?? [];
            $reason = SetupSteps::hiddenReason($id, $ctx);
            $rows[] = [
                'id' => $id,
                'stage' => (string) ($row['stage'] ?? ''),
                'visible' => $reason === null,
                'reason' => $reason,
                'built' => SetupSteps::handler($id) !== null,
            ];
        }

        $props = [
            'rehearsal' => [
                'step' => $step,
                'variant' => $ctx['variant'],
                'device' => $ctx['device'],
                'secure' => (bool) $ctx['secure'],
                'model_key' => (bool) $ctx['model_key'],
                'online' => (bool) $ctx['online'],
                'state' => $this->state($request),
                'speed' => $this->speed($request),
                'freeze' => $request->query('freeze') === '1',
                'view' => $view,
                'steps' => SetupSteps::visible($ctx),
                'rows' => $rows,
                'stages' => SetupSteps::stages(),
                'variants' => SetupContext::VARIANTS,
                'devices' => SetupContext::DEVICES,
                'states' => self::STATES,
                'speeds' => self::SPEEDS,
                'next_url' => $this->url($next, $query),
                'back_url' => $this->url($back, $query),
                'exit_url' => self::EXIT_URL,
            ],
        ];
        if ($step !== null) {
            $props += $this->show($step, $order, $ctx, $query);
        }
        if ($view === 'all') {
            $sheet = [];
            foreach ($order as $id) {
                if (SetupSteps::hiddenReason($id, $ctx) === null) {
                    $sheet[] = ['id' => $id] + $this->show($id, $order, $ctx, $query);
                }
            }
            $props['sheet'] = $sheet;
        }

        return Inertia::render('Setup/Rehearsal', $props);
    }

    /** The same validation rules as the real save. It opens no write and never calls save. */
    public function check(Request $request, string $step): JsonResponse
    {
        abort_unless(DisplaySession::operator($request), 403);
        $handler = SetupSteps::handler($step);
        if ($handler === null) {
            abort(404);
        }
        $ctx = SetupContext::rehearsal($request);
        Validator::make($request->all(), $handler->rules($request, $ctx))->validate();

        return response()->json(['ok' => true, 'rehearsal' => true]);
    }

    /** ['target' => ...] for a step with a handler, else ['card' => ...]. */
    private function show(string $id, array $order, array $ctx, array $query): array
    {
        $handler = SetupSteps::handler($id);
        if ($handler instanceof StepPage) {
            [$back, $next] = $this->neighbours($id, $order, $ctx);

            return ['target' => [
                'component' => $handler->component(),
                'props' => $handler->sample($ctx) + [
                    'setup' => SetupRun::props(SetupRun::REHEARSAL, $id, $ctx, [
                        'next_url' => $this->url($next, $query),
                        'back_url' => $this->url($back, $query),
                    ]),
                ],
            ]];
        }

        return ['card' => $this->card($id)];
    }

    /** The card of a step with no page: its row, its text keys and, for a terminal step, the terminal lines. */
    private function card(string $id): array
    {
        $row = SetupSteps::find($id) ?? [];
        $slug = SetupSteps::slug($id);
        $terminal = ($row['terminal'] ?? false) === true;
        $choices = [];
        for ($i = 1; $i <= (int) ($row['choices'] ?? 0); $i++) {
            $choices[] = 'c_setupflow.'.$slug.'_c'.$i;
        }

        return [
            'id' => $id,
            'stage' => (string) ($row['stage'] ?? ''),
            'stage_key' => 'c_setupflow.stage_'.($row['stage'] ?? ''),
            'title_key' => 'c_setupflow.'.$slug.'_title',
            'text_key' => 'c_setupflow.'.$slug.'_sees',
            'choice_keys' => $choices,
            'kind' => (string) ($row['kind'] ?? ''),
            'asked' => array_values((array) ($row['asked'] ?? [])),
            'repeat' => (string) ($row['repeat'] ?? 'yes'),
            'terminal' => $terminal,
            'lines' => $terminal ? SetupTerminalText::lines($id) : [],
            'mark' => $terminal ? 'terminal' : 'not_built',
            'clock' => in_array($id, self::CLOCK_STEPS, true),
        ];
    }

    /** @return list<string> every step id in the flow order of this context (the lead of the variant first). */
    private function ordered(array $ctx): array
    {
        $ids = array_keys(SetupSteps::all());
        $lead = array_values(array_intersect(
            (array) ((config('cga.setup_steps')['lead'] ?? [])[$ctx['variant'] ?? ''] ?? []),
            $ids,
        ));

        return array_values(array_merge($lead, array_diff($ids, $lead)));
    }

    /**
     * The visible steps before and after a step, in the whole rehearsal order. The rehearsal walks
     * every step of the variant with Next, across the walks (setup, guest, tool, about).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function neighbours(?string $id, array $order, array $ctx): array
    {
        $at = $id === null ? false : array_search($id, $order, true);
        if ($at === false) {
            return [null, null];
        }
        $back = null;
        for ($i = $at - 1; $i >= 0; $i--) {
            if (SetupSteps::hiddenReason($order[$i], $ctx) === null) {
                $back = $order[$i];
                break;
            }
        }
        $next = null;
        for ($i = $at + 1; $i < count($order); $i++) {
            if (SetupSteps::hiddenReason($order[$i], $ctx) === null) {
                $next = $order[$i];
                break;
            }
        }

        return [$back, $next];
    }

    /** The query that a rehearsal address keeps: the context, the clock state, the speed and freeze. */
    private function query(Request $request, array $ctx): array
    {
        return array_filter([
            'variant' => $ctx['variant'],
            'device' => $ctx['device'],
            'secure' => $ctx['secure'] ? '1' : '0',
            'model' => $ctx['model_key'] ? '1' : '0',
            'online' => $ctx['online'] ? '1' : '0',
            'state' => $this->state($request),
            'speed' => $request->query('speed') !== null ? (string) $this->speed($request) : null,
            'freeze' => $request->query('freeze') === '1' ? '1' : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function url(?string $id, array $query): ?string
    {
        return $id === null ? null : '/setup/rehearsal/'.$id.($query === [] ? '' : '?'.http_build_query($query));
    }

    private function state(Request $request): ?string
    {
        $state = (string) $request->query('state', '');

        return in_array($state, self::STATES, true) ? $state : null;
    }

    private function speed(Request $request): int
    {
        $speed = (int) $request->query('speed', '1');

        return in_array($speed, self::SPEEDS, true) ? $speed : 1;
    }
}
