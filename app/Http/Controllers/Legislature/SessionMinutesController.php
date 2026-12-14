<?php

namespace App\Http\Controllers\Legislature;

use App\Http\Controllers\Controller;
use App\Jobs\Legislature\BuildSessionMinutesDraft;
use App\Models\LegislatureSession;
use App\Services\Legislature\MinutesDraftBuilder;
use App\Services\Legislature\RecordCompleteness;
use Illuminate\Http\JsonResponse;

/**
 * W-0692 (lane minutes-rooms): the draft minutes and the record check of one session.
 *
 * Both are open to read, like the session itself. While the session is still open the draft
 * is built again from the record (the adjourn form opens with it). After the session closed
 * the kept draft is returned.
 */
class SessionMinutesController extends Controller
{
    public function draft(LegislatureSession $session, MinutesDraftBuilder $builder): JsonResponse
    {
        $live = in_array($session->status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true);
        if ($live || $builder->stored((string) $session->id) === null) {
            BuildSessionMinutesDraft::dispatchSync((string) $session->id);
        }

        return response()->json(['draft' => $builder->stored((string) $session->id) ?? $builder->build((string) $session->id)]);
    }

    public function check(LegislatureSession $session, RecordCompleteness $check): JsonResponse
    {
        return response()->json(['check' => $check->forSession((string) $session->id)]);
    }
}
