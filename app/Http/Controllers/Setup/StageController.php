<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Setup flow wave V1: 'Run this stage again' (W-0775), GET /setup/stage/{id}.
 * Stub of the foundation: it sends the person home. The progress lane replaces it.
 */
class StageController extends Controller
{
    public function page(Request $request, string $id): RedirectResponse
    {
        return redirect('/workspace');
    }
}
