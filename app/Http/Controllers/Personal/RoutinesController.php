<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The routines page: a person makes, changes, removes and starts their own routines. */
class RoutinesController extends Controller
{
    public function __construct(private readonly Routines $routines) {}

    public function page(Request $r)
    {
        $uid = (string) $r->user()->id;

        return Inertia::render('Personal/Routines', [
            'routines' => $this->routines->list($uid),
            'kinds' => array_map(fn ($kind, $needsWords) => ['id' => $kind, 'needs_words' => $needsWords], array_keys(Routines::KINDS), array_values(Routines::KINDS)),
            'max_steps' => Routines::MAX_STEPS,
            // W-0601: the tools the person may use right now, by toolkit, with the values each one takes.
            'tools' => app(RoutineTools::class)->available($uid),
            'tool_values_max' => RoutineTools::MAX_VALUES,
            // The scene step works only through the person's own Home Assistant. The page says so when it is not connected.
            // The row is only looked at. The stored secret is not opened to draw a page.
            'home_assistant' => DB::table('user_integrations')->where('user_id', $uid)->where('provider', 'home_assistant')->where('enabled', true)->exists(),
            'timezone' => (string) ($r->user()->timezone ?: config('app.timezone')),
        ]);
    }

    public function index(Request $r)
    {
        return ['routines' => $this->routines->list((string) $r->user()->id)];
    }

    public function store(Request $r)
    {
        return $this->saved($r, null);
    }

    public function update(Request $r, string $id)
    {
        return $this->saved($r, $id);
    }

    public function destroy(Request $r, string $id)
    {
        abort_unless($this->routines->delete((string) $r->user()->id, $id), 404);

        return $this->index($r);
    }

    /** The button on the page. The routine runs now and the page shows what it said. */
    public function run(Request $r, string $id)
    {
        $said = $this->routines->run((string) $r->user()->id, $id, 'button');
        abort_if($said === null, 404);

        return $this->index($r) + ['said' => $said];
    }

    /** The owner approves or refuses the step one of their runs waits at. The run goes on at once. */
    public function decide(Request $r, string $run)
    {
        $d = $r->validate(['approve' => 'required|boolean']);
        $decided = $this->routines->decide((string) $r->user()->id, $run, (bool) $d['approve']);

        return $this->index($r) + ['decided' => $decided];
    }

    /** Looks again at the person's runs that wait for an approval, after one was decided on another screen. */
    public function check(Request $r)
    {
        $this->routines->resumeWaiting((string) $r->user()->id);

        return $this->index($r);
    }

    /** Scheduled runs the room has not read aloud yet. The voice loop asks with the person's key. */
    public function unspoken(Request $r)
    {
        return ['data' => $this->routines->unspoken((string) $r->user()->id)];
    }

    private function saved(Request $r, ?string $id)
    {
        $d = $r->validate([
            'name' => 'required|string|max:80', 'phrase' => 'nullable|string|max:80',
            'steps' => 'required|array|min:1|max:'.Routines::MAX_STEPS,
            'steps.*.kind' => 'required|string|in:'.implode(',', array_keys(Routines::KINDS)).','.RoutineTools::KIND, 'steps.*.text' => 'nullable|string|max:300',
            // A step that calls a tool: the tool, its fixed values, and whether the owner approves it in advance.
            'steps.*.tool' => 'nullable|string|max:60', 'steps.*.args' => 'nullable|array|max:'.RoutineTools::MAX_VALUES, 'steps.*.pre_approved' => 'nullable|boolean',
            'run_at' => ['nullable', 'string', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'],
            'days' => 'nullable|array|max:7', 'days.*' => 'integer|between:1,7', 'enabled' => 'nullable|boolean',
        ]);
        $problem = $this->routines->save((string) $r->user()->id, $id, ['days' => $d['days'] ?? [], 'enabled' => $d['enabled'] ?? true] + $d);
        abort_if($problem !== null, 422, (string) $problem);

        return $this->index($r);
    }
}
