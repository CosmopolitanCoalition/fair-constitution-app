<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Services\Activation\BootFront;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane atlas-boot (W-0721) - the boot state of one place, for the light poll of its page.
 *
 * The page of a place that waits to boot shows "starting now" and asks here every few seconds
 * until the place is ready. This read changes nothing. Opening the page is what moves the boot
 * to the front (JurisdictionController::viewerProps calls BootFront::onOpen).
 */
class BootFrontController extends Controller
{
    public function __construct(private readonly BootFront $front) {}

    public function state(Request $r, string $place): JsonResponse
    {
        return response()->json($this->front->state($place));
    }

    /** The key of the per-person bound: the person, or the address of a visitor. */
    public static function actorKey(Request $r): string
    {
        $id = $r->user()?->id;

        return $id !== null ? 'user:'.$id : 'ip:'.(string) $r->ip();
    }
}
