<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Links\JoinApproval;
use App\Services\Links\JoinLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0615 - the page "Who may join". Any signed-in person reads it. It lists the places this
 * person owns (themselves, their households, the organizations they act for, and the community
 * of this node for an operator), how each one takes new members, and who changed that and when.
 * The service checks that only an owner changes the setting.
 */
class JoinApprovalController extends Controller
{
    public function __construct(private readonly JoinApproval $approval) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/JoinApproval', ['initial' => $this->approval->view($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->approval->view($r->user()));
    }

    /** An owner sets a place to wait for approval or to accept new members at once. */
    public function save(Request $r): JsonResponse
    {
        $data = $r->validate([
            'kind' => ['required', Rule::in(JoinLinks::KINDS)],
            'target_id' => ['nullable', 'uuid'],
            'mode' => ['required', Rule::in(JoinApproval::MODES)],
        ]);
        $error = $this->approval->setMode($r->user(), $data['kind'], $data['target_id'] ?? null, $data['mode']);

        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->approval->view($r->user()));
    }
}
