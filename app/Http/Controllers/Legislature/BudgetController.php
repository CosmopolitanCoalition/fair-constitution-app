<?php

namespace App\Http\Controllers\Legislature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Domain\Engine\EngineResult;
use App\Models\Legislature;
use App\Services\PublicFinance\PublicFinancePage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/**
 * F-LEG-039 — the budget act doors. DELIBERATELY THIN, like the economy write
 * surfaces: validate shape, file the form, report. The engine and
 * BudgetService/ChamberActService hold every rule (draft validity, the enacting
 * vote, the appropriations). A ConstitutionalViolation renders app-wide as a
 * back-with-errors carrying its citation.
 *
 *   POST /legislatures/{legislature}/budgets            — draft a budget
 *   POST /legislatures/{legislature}/budgets/{budget}/enact — move it to enactment
 *
 * The enacted budget then appears on the treasury page (PublicFinanceDirectory
 * reads the budgets table for the place), and its lines stand as appropriations.
 *
 * Lane xf-gaps: the public finance page of the place posts to these two doors
 * (resources/js/Pages/PublicFinance/Show.vue). A caller that asks for JSON gets
 * the page as it now stands, like every other form of that page. A refusal is
 * the app-wide 422 with its reason. The guided flow `budget-act` files the same
 * form with the same payload (Flows\Civic\BudgetActGuide): one write path.
 */
class BudgetController extends Controller
{
    public function __construct(private ConstitutionalEngine $engine, private PublicFinancePage $finance) {}

    public function draft(Request $request, Legislature $legislature): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'fiscal_label'          => ['required', 'string', 'max:120'],
            'lines'                 => ['required', 'array', 'min:1'],
            'lines.*.line'          => ['required', 'string', 'max:200'],
            'lines.*.amount'        => ['required', 'string', 'regex:/^\d{1,18}(\.\d{1,6})?$/'],
            'lines.*.department_id' => ['nullable', 'uuid'],
            'currency_id'           => ['nullable', 'uuid'],
        ], [
            'lines.*.amount.regex' => __('An amount is a number, up to six decimal places.'),
        ]);

        $result = $this->engine->file('F-LEG-039', $request->user(), [
            'action'         => 'draft',
            'legislature_id' => (string) $legislature->id,
            'fiscal_label'   => $validated['fiscal_label'],
            'lines'          => $validated['lines'],
            'currency_id'    => $validated['currency_id'] ?? null,
        ]);

        if ($request->wantsJson()) {
            return $this->page($request, $legislature, $result);
        }

        return back()->with('status', __('Budget drafted. Move it to enactment for the chamber to vote.'));
    }

    public function enact(Request $request, Legislature $legislature, string $budget): RedirectResponse|JsonResponse
    {
        $result = $this->engine->file('F-LEG-039', $request->user(), [
            'action'         => 'enact',
            'legislature_id' => (string) $legislature->id,
            'budget_id'      => $budget,
        ]);

        if ($request->wantsJson()) {
            return $this->page($request, $legislature, $result);
        }

        return back()->with('status', __('Enactment moved. The chamber votes; on adoption the lines become appropriations.'));
    }

    /** The public finance page of the chamber's place after the filing, for a caller that asked for JSON. */
    private function page(Request $request, Legislature $legislature, EngineResult $result): JsonResponse
    {
        $place = DB::table('jurisdictions')->where('id', (string) $legislature->jurisdiction_id)->first(['id', 'name', 'slug']);
        abort_if($place === null, 404);

        return response()->json([
            'ok'        => true,
            'recorded'  => $result->recorded['action'] ?? null,
            'audit_seq' => $result->entry->seq ?? null,
            'finance'   => $this->finance->build($place, $request->user()),
        ]);
    }
}
