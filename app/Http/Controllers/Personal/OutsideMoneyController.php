<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\AssetOwners;
use App\Services\Payments\Outside\OutsideMoney;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Work row W-1117: the Outside money page: the balances and the transactions this box reads from the banks
 * and exchanges of one owner. Only a person with the "spending" right for the owner sees or changes them.
 * No answer holds a key, and nothing here moves money.
 */
class OutsideMoneyController extends Controller
{
    public function __construct(private readonly AssetOwners $owners, private readonly OutsideMoney $money, private readonly PaymentAccounts $accounts) {}

    public function show(Request $r)
    {
        [$type, $id] = [$r->query('owner_type'), $r->query('owner_id')];
        $view = is_string($type) && is_string($id) ? $this->money->view($r->user(), $type, $id) : null;

        return Inertia::render('Personal/OutsideMoney', [
            'holders' => $this->owners->managed($r->user(), AssetOwners::TYPES, 'spending'),
            'back' => $r->session()->get('outside_money'), // how the approval at the bank ended, one time
            'view' => $view ?? $this->money->view($r->user(), 'user', (string) $r->user()->id),
        ]);
    }

    public function read(Request $r): array
    {
        [$type, $id] = $this->holder($r);

        return $this->view($r, $type, $id);
    }

    /** The owner asks for a read now. */
    public function ask(Request $r, string $account): array
    {
        [$type, $id] = $this->holder($r);
        $this->refuse($this->money->ask($r->user(), $account));

        return $this->view($r, $type, $id);
    }

    /** End a connection. The person says whether the copied data goes too. */
    public function disconnect(Request $r, string $account): array
    {
        [$type, $id] = $this->holder($r);
        $forget = (bool) $r->validate(['forget' => 'required|boolean'])['forget'];
        $row = $this->accounts->find($account);
        abort_unless($row !== null && PaymentProviders::kind((string) $row->provider) === PaymentProviders::READ, 404);
        $this->refuse($this->accounts->remove($r->user(), $account, $forget));

        return $this->view($r, $type, $id);
    }

    /** Delete the copied data of a provider that is not connected any more. */
    public function forget(Request $r, string $provider): array
    {
        [$type, $id] = $this->holder($r);
        $this->refuse($this->money->forget($r->user(), $type, $id, $provider));

        return $this->view($r, $type, $id);
    }

    public function banks(Request $r, string $account): JsonResponse
    {
        $d = $r->validate(['country' => 'required|string|size:2']);
        $out = $this->money->banks($r->user(), $account, strtoupper($d['country']));

        return $out['ok'] ? response()->json(['banks' => array_column($out['banks'], 'name')]) : response()->json(['message' => $out['message']], 422);
    }

    /** The address of the page where the person approves the reading at the bank. */
    public function approve(Request $r, string $account): JsonResponse
    {
        $d = $r->validate(['country' => 'required|string|size:2', 'bank' => 'required|string|max:160']);
        $out = $this->money->approve($r->user(), $account, strtoupper($d['country']), $d['bank']);

        return $out['ok'] ? response()->json(['url' => $out['url']]) : response()->json(['message' => $out['message']], 422);
    }

    /** The person comes back from the bank. */
    public function approved(Request $r): RedirectResponse
    {
        $word = fn (string $k) => is_string($r->query($k)) ? mb_substr($r->query($k), 0, 2000) : '';
        $out = $this->money->back($r->user(), $word('state'), $word('code'));
        $of = $out['owner'] !== null && $out['owner'][0] !== 'user' ? '?'.http_build_query(['owner_type' => $out['owner'][0], 'owner_id' => $out['owner'][1]]) : '';

        // The code of the bank leaves the address of the page.
        return redirect(OutsideMoney::PAGE.$of)->with('outside_money', ['ok' => $out['ok'], 'message' => $out['message']]);
    }

    /** @return array{string, string} the holder named in the request. A person who does not manage it is refused. */
    private function holder(Request $r): array
    {
        $d = $r->validate(['owner_type' => 'required|in:'.implode(',', AssetOwners::TYPES), 'owner_id' => 'required|string|max:64']);
        abort_unless($this->owners->manages($r->user(), $d['owner_type'], $d['owner_id'], 'spending'), 403, __('You do not manage that holder.'));

        return [$d['owner_type'], $d['owner_id']];
    }

    private function refuse(?string $problem): void
    {
        abort_if($problem !== null, 422, (string) $problem);
    }

    private function view(Request $r, string $type, string $id): array
    {
        $d = $r->validate(['only' => 'nullable|uuid', 'show' => 'nullable|integer|min:1|max:'.OutsideMoney::SHOW_MOST]);

        return (array) $this->money->view($r->user(), $type, $id, $d['only'] ?? null, (int) ($d['show'] ?? OutsideMoney::SHOW));
    }
}
