<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactor;
use App\Services\FirstStart\OwnerAccount;
use App\Services\Node\Update\NodeUpdates;
use App\Services\Node\Update\UpdateBox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

/**
 * W-0650, lane node-update - the update page of the node. Only the node owner, on their own signed-in
 * session, opens it or acts on it: everyone else gets 403, a shared display too. Update and Roll back
 * ask again for a code from the authenticator app when the owner has a second factor, and for the
 * password when not. The update and the rollback run on the box; this page starts them and reads their
 * steps. The page asks again every few seconds while a run is on its way, so it keeps working while
 * the app restarts.
 */
class NodeUpdateController extends Controller
{
    public function __construct(private readonly NodeUpdates $updates, private readonly UpdateBox $box, private readonly TwoFactor $twoFactor) {}

    public function page(Request $r)
    {
        $this->ownerOnly($r);

        return Inertia::render('Node/Update', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        $this->ownerOnly($r);

        return response()->json($this->state($r));
    }

    /** Reads the newest released version from the code source. Nothing is installed. */
    public function check(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $this->updates->check((string) $r->user()->id, 'button');

        return response()->json($this->state($r));
    }

    /** The owner switches the daily check on or off. The daily check only reads; it never installs. */
    public function settings(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['daily_check' => 'required|boolean']);
        $this->updates->setDailyCheck((string) $r->user()->id, (bool) $d['daily_check']);

        return response()->json($this->state($r));
    }

    /** Starts the update to the version the last check found. */
    public function start(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $this->confirmAgain($r);
        [$status, $json] = $this->updates->startUpdate((string) $r->user()->id);
        abort_if($status !== 202, $status, UpdateBox::error($json));

        return response()->json(['run' => $json['run']] + $this->state($r));
    }

    /** Goes back to the version before the last update. The data is kept unless the owner asks for the copy. */
    public function rollback(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $this->installed();
        $d = $r->validate(['restore_data' => 'required|boolean']);
        $this->confirmAgain($r);
        [$status, $json] = $this->updates->startRollback((string) $r->user()->id, (bool) $d['restore_data']);
        abort_if($status !== 202, $status, UpdateBox::error($json));

        return response()->json(['run' => $json['run']] + $this->state($r));
    }

    /** The code from the authenticator app when the owner has a second factor, the password when not. */
    private function confirmAgain(Request $r): void
    {
        $d = $r->validate(['code' => 'nullable|string|max:20', 'password' => 'nullable|string|max:500']);
        $id = (string) $r->user()->id;
        // A node without the second factor table asks for the password, like a person with the second factor off.
        if ((bool) rescue(fn () => $this->twoFactor->enabled($id), false, false)) {
            $this->twoFactor->demand($id, $d['code'] ?? null);

            return;
        }
        abort_unless(is_string($d['password'] ?? null) && $d['password'] !== '' && Hash::check($d['password'], (string) $r->user()->password), 422,
            __('Enter your password again to go on.'));
    }

    /** The node owner on their own signed-in session, the same check as the admin command mode. */
    private function ownerOnly(Request $r): void
    {
        abort_unless($this->updates->mayUse($r), 403, __('Only the box owner updates the box, from their own signed-in device.'));
    }

    private function installed(): void
    {
        abort_unless($this->updates->ready(), 422, __('This box cannot keep the update record yet. Run the database update first.'));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $ready = $this->updates->ready();
        $current = $this->updates->current();
        $check = $ready ? $this->updates->lastCheck() : null;
        $box = $this->updates->boxState();
        $d = $box['data'];
        $prev = is_array($d['previous'] ?? null) ? $d['previous'] : null;
        $runs = $this->updates->runs();

        return [
            'ready' => $ready,
            'two_factor_on' => (bool) rescue(fn () => $this->twoFactor->enabled((string) $r->user()->id), false, false),
            // An owner who chose no password at the first start has a placeholder email and a hash nobody
            // holds, so the question below can only be answered after a password is made on the box.
            'password_command' => OwnerAccount::placeholderEmail((string) $r->user()->email)
                ? 'docker compose exec app php artisan user:reset-password '.$r->user()->email : null,
            'daily_check' => $this->updates->dailyCheck(),
            'current' => $current,
            'check' => $check,
            'newer' => $check !== null && $check['ok'] && $check['version'] !== null && $check['version'] !== $current['version'],
            'box' => [
                'set_up' => $this->box->available(),
                'reached' => $box['reached'],
                'error' => $box['error'],
                'busy' => (bool) ($d['busy'] ?? false),
                'memory_mb' => is_int($d['memory_mb'] ?? null) ? $d['memory_mb'] : null,
                'build_min_mb' => is_int($d['build_min_mb'] ?? null) ? $d['build_min_mb'] : null,
                'signed_tags' => (bool) ($d['signed_tags'] ?? false),
                'previous' => $prev === null ? null : [
                    'tag' => is_string($prev['tag'] ?? null) ? mb_substr($prev['tag'], 0, 48) : null,
                    'from_version' => is_string($prev['from']['version'] ?? null) ? mb_substr($prev['from']['version'], 0, 48) : null,
                    'migrations' => is_int($prev['migrations'] ?? null) ? $prev['migrations'] : 0,
                ],
            ],
            'run' => $runs[0] ?? null,
            'busy' => (bool) ($d['busy'] ?? false) || in_array($runs[0]['status'] ?? null, NodeUpdates::ACTIVE, true),
            'history' => $runs,
            'poll_seconds' => max(1, (int) config('node_update.poll_seconds', 3)),
        ];
    }
}
