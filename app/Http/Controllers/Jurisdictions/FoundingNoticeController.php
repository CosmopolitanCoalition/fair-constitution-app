<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Http\Controllers\Controller;
use App\Services\Activation\FoundingNotices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * W-1094: the answer of a place to a founding notice. The place accepts the suggested founding
 * map, or says it makes its own map through its election board. Who may answer is decided in
 * FoundingNotices::mayDecide.
 */
class FoundingNoticeController extends Controller
{
    public function __construct(private readonly FoundingNotices $notices) {}

    public function accept(Request $request, string $place, string $notice): JsonResponse
    {
        $this->ofPlace($place, $notice);
        $row = $this->notices->accept($notice, $request->user());

        return response()->json(['status' => (string) $row->status, 'message' => __('The place accepted the suggested founding map.')]);
    }

    public function ownMap(Request $request, string $place, string $notice): JsonResponse
    {
        $this->ofPlace($place, $notice);
        $row = $this->notices->ownMap($notice, $request->user());

        return response()->json([
            'status' => (string) $row->status,
            'message' => __('The place makes its own map through its election board.'),
            'href' => $row->legislature_id !== null ? '/legislatures/'.$row->legislature_id.'/districts' : null,
        ]);
    }

    /** The notice must belong to the place named in the address. */
    private function ofPlace(string $place, string $notice): void
    {
        abort_unless(DB::table(FoundingNotices::TABLE)->where('id', $notice)->where('jurisdiction_id', $place)->exists(), 404);
    }
}
