<?php

namespace App\Http\Controllers\PublicFinance;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Services\PublicFinance\PublicFinanceEvents;
use App\Services\PublicFinance\PublicFinancePage;
use App\Services\PublicFinance\TaxReturns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane public-finance (W-0703): the public finance page of a place and its forms.
 *
 *   GET  /public-finance/{place}                       the page. Public, visitors included.
 *   POST /public-finance/{place}/acts                  F-TRE-005 revenue or borrowing act schedule
 *   POST /public-finance/{place}/returns               F-IND-018 file or amend a tax return
 *   POST /public-finance/returns/{filing}/settle       F-IND-018 pay what a return still owes
 *   POST /public-finance/borrowings/{id}/{action}      F-TRE-006 lend, draw or repay
 *   POST /public-finance/budget-lines/{id}/programmes  F-TRE-008 open a grant programme
 *   POST /public-finance/programmes/{id}/close         F-TRE-008 close a grant programme
 *   POST /public-finance/programmes/{id}/applications  F-TRE-007 apply for a grant
 *   POST /public-finance/applications/{id}/{action}    F-TRE-008 award, decline or pay
 *
 * Every write files a form through the ConstitutionalEngine, which records it in the audit
 * chain. This controller holds no finance rule. It shapes the payload, files it, writes the
 * audit number onto the money movements the filing made, and returns the page again.
 */
class PublicFinanceController extends Controller
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly PublicFinancePage $page,
        private readonly PublicFinanceEvents $events,
    ) {}

    public function show(Request $request, string $jurisdiction): Response|JsonResponse
    {
        $place = $this->place($jurisdiction);
        $finance = $this->page->build($place, $request->user());

        if ($request->wantsJson()) {
            return response()->json($finance);
        }

        return Inertia::render('PublicFinance/Show', ['finance' => $finance]);
    }

    public function act(Request $request, string $jurisdiction): JsonResponse
    {
        $place = $this->place($jurisdiction);
        $data = $request->validate([
            'legislature_id' => ['required', 'uuid'],
            'kind'           => ['required', 'in:revenue,borrowing'],
            'schedule'       => ['required', 'array'],
        ]);

        return $this->file($request, $place, 'F-TRE-005', [
            'legislature_id'  => $data['legislature_id'],
            'jurisdiction_id' => (string) $place->id,
            'kind'            => $data['kind'],
            'schedule'        => $this->scalars($data['schedule']),
        ]);
    }

    public function fileReturn(Request $request, string $jurisdiction): JsonResponse
    {
        $place = $this->place($jurisdiction);
        $data = $request->validate([
            'levy_id'         => ['required', 'uuid'],
            'period'          => ['required', 'string', 'max:16'],
            'declared'        => ['nullable', 'string', 'max:32'],
            'organization_id' => ['nullable', 'uuid'],
            'amend'           => ['nullable', 'boolean'],
        ]);

        // The declared base is sealed before it reaches the engine, so the audit chain never
        // holds a return's figures in clear.
        return $this->file($request, $place, 'F-IND-018', [
            'action'          => 'file',
            'jurisdiction_id' => (string) $place->id,
            'levy_id'         => $data['levy_id'],
            'period'          => trim($data['period']),
            'declared_sealed' => TaxReturns::seal(trim((string) ($data['declared'] ?? '0')) ?: '0'),
            'organization_id' => $data['organization_id'] ?? null,
            'amend'           => (bool) ($data['amend'] ?? false),
        ]);
    }

    public function settleReturn(Request $request, string $filing): JsonResponse
    {
        $row = DB::table('tax_filings')->where('id', $filing)->first(['id', 'jurisdiction_id']);
        abort_if($row === null, 404);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-IND-018', [
            'action' => 'settle', 'jurisdiction_id' => (string) $row->jurisdiction_id, 'filing_id' => (string) $row->id,
        ]);
    }

    public function borrowing(Request $request, string $borrowing, string $action): JsonResponse
    {
        $row = DB::table('borrowings')->where('id', $borrowing)->first(['id', 'jurisdiction_id']);
        abort_if($row === null, 404);
        $data = $request->validate(['amount' => ['required', 'string', 'max:32'], 'organization_id' => ['nullable', 'uuid']]);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-TRE-006', [
            'action'          => $action,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'borrowing_id'    => (string) $row->id,
            'amount'          => trim($data['amount']),
            'organization_id' => $data['organization_id'] ?? null,
        ]);
    }

    public function openProgramme(Request $request, string $appropriation): JsonResponse
    {
        $row = DB::table('appropriations')->where('id', $appropriation)->first(['id', 'jurisdiction_id']);
        abort_if($row === null, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000']]);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-TRE-008', [
            'action'           => 'open_programme',
            'jurisdiction_id'  => (string) $row->jurisdiction_id,
            'appropriation_id' => (string) $row->id,
            'name'             => $data['name'],
            'description'      => $data['description'] ?? null,
        ]);
    }

    public function closeProgramme(Request $request, string $programme): JsonResponse
    {
        $row = DB::table('grant_programmes')->where('id', $programme)->first(['id', 'jurisdiction_id']);
        abort_if($row === null, 404);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-TRE-008', [
            'action' => 'close_programme', 'jurisdiction_id' => (string) $row->jurisdiction_id, 'programme_id' => (string) $row->id,
        ]);
    }

    public function apply(Request $request, string $programme): JsonResponse
    {
        $row = DB::table('grant_programmes')->where('id', $programme)->first(['id', 'jurisdiction_id']);
        abort_if($row === null, 404);
        $data = $request->validate([
            'amount'          => ['required', 'string', 'max:32'],
            'purpose'         => ['required', 'string', 'max:2000'],
            'organization_id' => ['nullable', 'uuid'],
        ]);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-TRE-007', [
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'programme_id'    => (string) $row->id,
            'amount'          => trim($data['amount']),
            'purpose'         => $data['purpose'],
            'organization_id' => $data['organization_id'] ?? null,
        ]);
    }

    public function decide(Request $request, string $application, string $action): JsonResponse
    {
        $row = DB::table('grant_applications as g')->join('appropriations as a', 'a.id', '=', 'g.appropriation_id')
            ->where('g.id', $application)->first(['g.id', 'a.jurisdiction_id']);
        abort_if($row === null, 404);
        $data = $request->validate(['amount' => ['nullable', 'string', 'max:32'], 'reason' => ['nullable', 'string', 'max:2000']]);

        return $this->file($request, $this->place((string) $row->jurisdiction_id), 'F-TRE-008', [
            'action'          => $action,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'application_id'  => (string) $row->id,
            'amount'          => trim((string) ($data['amount'] ?? '')),
            'reason'          => (string) ($data['reason'] ?? ''),
        ]);
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** File one form and answer with the page as it now stands, or with the refusal. */
    private function file(Request $request, object $place, string $formId, array $payload): JsonResponse
    {
        try {
            $result = $this->engine->file($formId, $request->user(), $payload);
        } catch (ConstitutionalViolation $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 422);
        } catch (\InvalidArgumentException $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 422);
        }

        $this->events->stamp($result);

        return response()->json([
            'ok'        => true,
            'recorded'  => $result->recorded['action'] ?? null,
            'audit_seq' => $result->entry->seq ?? null,
            'finance'   => $this->page->build($place, $request->user()),
        ]);
    }

    /** A place by id or by its unique short name. */
    private function place(string $key): object
    {
        $place = DB::table('jurisdictions')
            ->where(Str::isUuid($key) ? 'id' : 'slug', $key)
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'slug']);
        abort_if($place === null, 404);

        return $place;
    }

    /** Keep only flat text values of a schedule. Nested input is dropped. */
    private function scalars(array $schedule): array
    {
        return array_filter($schedule, fn ($v) => is_scalar($v) || $v === null);
    }
}
