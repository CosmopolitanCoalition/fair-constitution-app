<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Account\AccountClose;
use App\Services\Account\DataExport;
use App\Services\Account\ReAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Lane account-close-export (W-0651): the My data page of Settings.
 *
 * A person asks for an export of their data and downloads it after they confirm who they are. The
 * same page closes the account: it explains what happens, asks for the password or a code again
 * and for the email address typed out, and offers the export first. The node operator sees closed
 * accounts in their waiting period and reopens one at the person's request.
 */
class MyDataController extends Controller
{
    public function __construct(private readonly DataExport $exports, private readonly AccountClose $close, private readonly ReAuth $reauth) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/MyData', $this->state($r));
    }

    public function data(Request $r)
    {
        return response()->json($this->state($r));
    }

    /** The size of an export and whether the disk has room for it. Nothing is written. */
    public function estimate(Request $r)
    {
        $d = $r->validate(['include_media' => 'nullable|boolean']);
        $e = $this->exports->estimate((string) $r->user()->id, (bool) ($d['include_media'] ?? false));

        return response()->json($e + ['size' => DataExport::size($e['bytes']), 'free_size' => $e['free'] !== null ? DataExport::size($e['free']) : null]);
    }

    public function start(Request $r)
    {
        abort_unless($this->exports->ready(), 503, __('This box has not finished its update. Try again later.'));
        $d = $r->validate(['include_media' => 'nullable|boolean']);
        $row = $this->exports->start($r->user(), (bool) ($d['include_media'] ?? false));
        if (is_string($row)) {
            abort(422, $row);
        }

        return response()->json($this->state($r), 201);
    }

    /** A short download link, after the person confirmed who they are. */
    public function link(Request $r, string $id)
    {
        $d = $r->validate(['password' => 'nullable|string|max:300', 'code' => 'nullable|string|max:20']);
        $this->reauth->demand($r->user(), $d['password'] ?? null, $d['code'] ?? null);
        $link = $this->exports->link($r->user(), $id);
        abort_if($link === null, 404, __('That export is not ready.'));

        return response()->json($link);
    }

    public function download(Request $r, string $id)
    {
        $got = $this->exports->download($r->user(), $id, (string) $r->query('key', ''));
        abort_if($got['reason'] === 'missing', 404);
        abort_if($got['reason'] === 'refused', 403, __('This download link is not right or has ended. Make a new link on the My data page.'));
        abort_if($got['reason'] === 'gone', 410, __('This archive was deleted. Ask for a new export.'));

        return response()->download((string) $got['file'], (string) $got['name'], ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store']);
    }

    public function remove(Request $r, string $id)
    {
        abort_if($this->exports->own($r->user(), $id) === null, 404);
        $this->exports->remove($id);

        return response()->json($this->state($r));
    }

    /** Closes the person's own account. The person is signed out at once. */
    public function closeAccount(Request $r)
    {
        abort_unless($this->close->ready(), 503, __('This box has not finished its update. Try again later.'));
        $d = $r->validate(['password' => 'nullable|string|max:300', 'code' => 'nullable|string|max:20', 'confirm' => 'required|string|max:255']);
        $user = $r->user();
        abort_unless(mb_strtolower(trim($d['confirm'])) === mb_strtolower(trim((string) $user->email)), 422, __('Type your email address exactly as it is shown to confirm.'));
        $this->reauth->demand($user, $d['password'] ?? null, $d['code'] ?? null);

        $done = $this->close->close((string) $user->id, 'closed', (string) $user->id);
        if ($done['held'] !== []) {
            return response()->json(['message' => __('Your account is not closed yet. You are the agent of an organization. Name a new agent or close it first.'), 'holds' => $done['held']], 409);
        }
        abort_unless($done['changed'], 409, __('This account is already closed.'));
        Auth::guard('web')->logout();
        if ($r->hasSession()) {
            $r->session()->invalidate();
            $r->session()->regenerateToken();
        }

        return response()->json(['closed' => true, 'redirect' => '/']);
    }

    /** The operator reopens a closed account at the person's request, inside the waiting period. */
    public function reopen(Request $r)
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['user_id' => 'required|uuid', 'reason' => 'required|string|max:300']);
        $problem = $this->close->reopen($d['user_id'], (string) $r->user()->id, $d['reason']);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r));
    }

    private function state(Request $r): array
    {
        $user = $r->user();
        $uid = (string) $user->id;
        $operator = (bool) $user->is_operator;

        return [
            'email' => (string) $user->email,
            'exports' => $this->exports->view($uid),
            'closing' => $this->close->preview($uid),
            'has_code' => $this->reauth->hasCode($user),
            'keep_days' => max(1, (int) config('account.export.keep_days', 7)),
            'link_minutes' => max(1, (int) config('account.export.link_minutes', 15)),
            'operator' => $operator,
            'waiting' => $operator ? $this->close->waiting() : [],
        ];
    }
}
