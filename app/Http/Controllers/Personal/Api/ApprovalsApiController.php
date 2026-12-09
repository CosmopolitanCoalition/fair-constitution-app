<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Approvals;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** A build session or a tool asks for a yes here and polls for the decision. It can never decide. */
class ApprovalsApiController extends Controller
{
    public function store(Request $r, Approvals $approvals)
    {
        $d = $r->validate([
            'title' => 'required|string|max:200', 'detail' => 'nullable|string|max:4000', 'kind' => 'nullable|string|max:24',
            'risk' => 'nullable|in:normal,high', 'minutes' => 'nullable|integer|min:1|max:240',
        ]);
        $a = $approvals->create((string) $r->user()->id, $d, $r->attributes->get('api_key_id'));

        return response()->json(['data' => $a], 201);
    }

    public function show(Request $r, Approvals $approvals, string $id)
    {
        abort_unless(Str::isUuid($id), 404);
        $a = $approvals->find((string) $r->user()->id, $id);
        abort_unless($a, 404);

        return ['data' => ['id' => $a->id, 'status' => $a->status, 'decided_at' => $a->decided_at]];
    }
}
