<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\HomeCutover\HomeCutover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0667: the home cut-over list at /household/cutover. Every member of a household reads its
 * list. The head and the adults change it. Each change answers with the whole page data again, or
 * with one plain sentence and status 422.
 */
class HomeCutoverController extends Controller
{
    public function __construct(private readonly HomeCutover $cutover) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/HomeCutover', ['view' => $this->cutover->view((string) $r->user()->id)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->cutover->view((string) $r->user()->id));
    }

    public function store(Request $r): JsonResponse
    {
        $d = $r->validate(['household_id' => 'required|uuid', 'name' => 'required|string|max:80', 'old_system' => 'nullable|string|max:80', 'connection' => 'nullable|string|max:24']);

        return $this->answer($r, $this->cutover->add((string) $r->user()->id, $d['household_id'], $d['name'], $d['old_system'] ?? null, $d['connection'] ?? null));
    }

    public function seen(Request $r, string $device): JsonResponse
    {
        $d = $r->validate(['day' => 'nullable|string|max:10', 'clear' => 'nullable|boolean']);
        $uid = (string) $r->user()->id;

        return $this->answer($r, ($d['clear'] ?? false) ? $this->cutover->clearSeen($uid, $device) : $this->cutover->markSeen($uid, $device, $d['day'] ?? null));
    }

    public function check(Request $r, string $device): JsonResponse
    {
        [$refused, $said] = $this->cutover->check((string) $r->user()->id, $device);

        return $this->answer($r, $refused, $said !== null ? ['checked' => $said] : []);
    }

    public function moved(Request $r, string $device): JsonResponse
    {
        $d = $r->validate(['day' => 'nullable|string|max:10', 'clear' => 'nullable|boolean']);
        $uid = (string) $r->user()->id;

        return $this->answer($r, ($d['clear'] ?? false) ? $this->cutover->clearMoved($uid, $device) : $this->cutover->markMoved($uid, $device, $d['day'] ?? null));
    }

    public function destroy(Request $r, string $device): JsonResponse
    {
        return $this->answer($r, $this->cutover->remove((string) $r->user()->id, $device));
    }

    private function answer(Request $r, ?string $refused, array $extra = []): JsonResponse
    {
        $view = $this->cutover->view((string) $r->user()->id);

        return $refused === null ? response()->json($extra + $view) : response()->json(['message' => $refused, 'state' => $view], 422);
    }
}
