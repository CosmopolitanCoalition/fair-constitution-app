<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Backup\BackupDelivery;
use App\Services\Backup\BackupDrive;
use App\Services\Backup\BackupPlans;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The backups page of the node. Any signed-in person reads when the last backup, check and
 * delivery happened, and the state of the last backup asked for. Only the node operator sees the
 * target's address and the attached drives, sets or removes the target, sets the plan, and starts a
 * backup, a check or a restore test.
 */
class BackupsController extends Controller
{
    public function __construct(private readonly BackupStatus $status, private readonly BackupDelivery $delivery) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/Backups', $this->state($r));
    }

    public function data(Request $r)
    {
        return response()->json($this->state($r));
    }

    /** Sets the backup target. A key typed here goes to the credential vault and is never sent back. */
    public function target(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->delivery->ready(), 422, __('This box cannot store a backup target yet. Run the database update first.'));
        $d = $r->validate([
            'kind' => 'required|string|in:'.implode(',', BackupDelivery::TARGET_KINDS),
            'destination' => 'required|string|max:500',
            'port' => 'nullable|integer|min:1|max:65535',
            'endpoint' => 'nullable|string|max:300',
            'region' => 'nullable|string|max:40',
            'prefix' => 'nullable|string|max:200',
            'access_key' => 'nullable|string|max:200',
            'secret' => 'nullable|string|max:16000',
        ]);
        $this->delivery->saveTarget((string) $r->user()->id, $d);

        return response()->json($this->state($r));
    }

    public function forget(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->delivery->ready(), 422, __('This box has no backup target.'));
        $this->delivery->clearTarget();

        return response()->json($this->state($r));
    }

    /** Lane P1: starts a backup now. The page reads its state from the summary (`make`, `plans`). */
    public function make(Request $r)
    {
        $d = $r->validate(['kind' => 'nullable|string|in:'.implode(',', BackupPlans::KINDS)]);
        // One owner of the request: the Backups page, the back-up-box guide and the admin action (BackupRequests).
        $why = app(BackupRequests::class)->make((bool) $r->user()->is_operator, $d['kind'] ?? 'people');
        abort_if($why !== null, 403, (string) $why);

        return response()->json($this->state($r));
    }

    /** Starts a check of the newest backup of every kind. The page reads the result when it is recorded. */
    public function check(Request $r)
    {
        // One owner of the request: the Backups page and the back-up-box guide (BackupRequests).
        $why = app(BackupRequests::class)->check((bool) $r->user()->is_operator);
        abort_if($why !== null, 403, (string) $why);

        return response()->json($this->state($r));
    }

    /** W-0511, W-0513: how often one kind runs, at which hour, and how long the copies stay. */
    public function plan(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403, __(BackupRequests::NOT_OWNER_PLAN));
        $d = $r->validate([
            'kind' => 'required|string|in:'.implode(',', BackupPlans::KINDS),
            'enabled' => 'sometimes|boolean',
            'every' => 'sometimes|string|in:'.implode(',', array_keys(BackupPlans::EVERY)),
            'hour' => 'sometimes|integer|min:0|max:23',
            'weekday' => 'sometimes|integer|min:0|max:6',
            'keep' => 'sometimes|nullable|integer|min:1|max:500',
            'keep_days' => 'sometimes|nullable|integer|min:0|max:3650',
        ]);
        $why = app(BackupRequests::class)->plan(true, $d['kind'], $d, (string) $r->user()->id);
        abort_if($why !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    /** W-0513: the owner asks for a restore test into a scratch place. The scheduler starts it within a minute. */
    public function test(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403, __(BackupRequests::NOT_OWNER_CHECK));
        $d = $r->validate(['kind' => 'nullable|string|in:'.implode(',', BackupPlans::KINDS)]);
        $why = app(BackupRequests::class)->test(true, $d['kind'] ?? null);
        abort_if($why !== null, 422, (string) $why);

        return response()->json($this->state($r));
    }

    /** Lets the chosen drive go, so it can be unplugged with nothing half written, or uses it again. */
    public function rest(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['rest' => 'required|boolean']);
        $target = $this->delivery->target();
        abort_unless($target?->kind === 'drive', 422, __('This box has no backup target.'));
        app(BackupDrive::class)->choose((string) $target->destination, (bool) $d['rest']);

        return response()->json($this->state($r));
    }

    private function state(Request $r): array
    {
        return $this->status->summary((bool) $r->user()->is_operator);
    }
}
