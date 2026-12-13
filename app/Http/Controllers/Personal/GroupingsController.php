<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Personal\Groupings;
use Illuminate\Http\Request;

/**
 * W-0605: the signed-in person's note folders, contact books and media libraries.
 * Each act names the person in the query, so a grouping of another person is answered as not found.
 */
class GroupingsController extends Controller
{
    public function index(Request $r, Groupings $g, string $kind)
    {
        return ['data' => $g->all((string) $r->user()->id, $kind)];
    }

    public function store(Request $r, Groupings $g, string $kind)
    {
        $d = $r->validate(['name' => 'required|string|max:200']);

        return response()->json(['data' => $g->create((string) $r->user()->id, $kind, $d['name'])], 201);
    }

    public function update(Request $r, Groupings $g, string $kind, string $id)
    {
        $d = $r->validate(['name' => 'required|string|max:200']);

        return ['data' => $g->rename((string) $r->user()->id, $kind, $id, $d['name'])];
    }

    public function destroy(Request $r, Groupings $g, string $kind, string $id)
    {
        $g->delete((string) $r->user()->id, $kind, $id);

        return response()->noContent();
    }

    /** Moves one item to a grouping. No grouping in the request means the default one. */
    public function move(Request $r, Groupings $g, string $kind)
    {
        $d = $r->validate(['item' => 'required|string|max:1100', 'grouping' => 'nullable|uuid']);
        $g->move((string) $r->user()->id, $kind, $d['item'], $d['grouping'] ?? null);

        return ['moved' => true];
    }
}
