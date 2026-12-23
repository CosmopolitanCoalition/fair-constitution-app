<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Backup\BackupDelivery;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The backups page of the node. Any signed-in person reads when the last backup, check and
 * delivery happened, and the state of the last backup asked for. Only the node operator sees the
 * target's address, sets or removes the target, and starts a backup or a check.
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

    /** Lane P1: starts a backup now. The page reads its state from the summary (`make`). */
    public function make(Request $r)
    {
        // One owner of the request: the Backups page, the back-up-box guide and the admin action (BackupRequests).
        $why = app(BackupRequests::class)->make((bool) $r->user()->is_operator);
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

    private function state(Request $r): array
    {
        return $this->status->summary((bool) $r->user()->is_operator);
    }
}
