<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Import\ImportTools;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane import-tools (W-0665). The page "Bring your data in" (/settings/import).
 *
 * It lists the import commands in plain words with the exact line to run on the box, and the last
 * runs with their counts. It starts nothing: an import runs only on the box, by the line shown.
 * Anyone signed in reads the page and their own runs. The owner of the node also sees the runs of
 * every person on the node.
 */
class ImportToolsController extends Controller
{
    public function __construct(private readonly ImportTools $tools) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Personal/ImportTools', ['initial' => $this->tools->view($r->user(), DisplaySession::operator($r))]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->tools->view($r->user(), DisplaySession::operator($r)));
    }
}
