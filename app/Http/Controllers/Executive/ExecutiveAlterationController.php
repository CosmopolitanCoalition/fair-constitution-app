<?php

namespace App\Http\Controllers\Executive;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Executive;
use App\Models\Legislature;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lane exec-articles (W-0686): a serving member of the office's legislature
 * proposes an alteration of the elected executive office. The filing is
 * F-LEG-015 action `alter`; it opens the constituent vote (kind
 * exec_office_alter). The office page shows the alteration, its vote and the
 * election that applies it.
 */
final class ExecutiveAlterationController extends Controller
{
    public function __construct(private readonly ConstitutionalEngine $engine) {}

    public function store(Request $request, Executive $executive): RedirectResponse
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::in([Executive::TYPE_COMMITTEE, Executive::TYPE_INDIVIDUAL])],
            'member_count' => ['nullable', 'integer', 'min:1', 'max:999'],
        ]);

        $legislature = $executive->source_legislature_id !== null
            ? Legislature::query()->find((string) $executive->source_legislature_id)
            : Legislature::query()->where('jurisdiction_id', (string) $executive->jurisdiction_id)->where('status', '!=', 'dissolved')->first();
        abort_if($legislature === null, 404);

        $changes = ['target_type' => $data['target_type']];
        if (($data['member_count'] ?? null) !== null) {
            $changes['member_count'] = (int) $data['member_count'];
        }

        $this->engine->file('F-LEG-015', $request->user(), [
            'action' => 'alter',
            'changes' => $changes,
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ]);

        return redirect('/executives/'.$executive->id)
            ->with('status', __('Alteration proposed. The constituent legislatures now decide.'));
    }
}
