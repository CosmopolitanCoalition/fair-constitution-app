<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Labels\Labels;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Labels, tags and projects (W-0604): the page that lists them, the acts that make and change
 * them, the acts that put one on an item and take it off, and the page of one project.
 * The Labels class decides who reads and who changes. Every route needs a signed-in session.
 */
class LabelsController extends Controller
{
    public function __construct(private readonly Labels $labels) {}

    /** The page of the person's labels, tags and projects. */
    public function page()
    {
        return Inertia::render('Personal/Labels');
    }

    /** The labels the person reads, and the owners they can make one for. */
    public function index(Request $r)
    {
        $d = $r->validate(['kind' => 'nullable|in:'.implode(',', Labels::KINDS)]);
        $uid = (string) $r->user()->id;

        return ['data' => $this->labels->list($uid, $d['kind'] ?? null), 'owners' => $this->labels->owners($uid)];
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'kind' => 'required|in:'.implode(',', Labels::KINDS),
            'name' => 'required|string|max:80',
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'description' => 'nullable|string|max:4000',
            'starts_on' => 'nullable|date_format:Y-m-d',
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'owner_type' => 'nullable|in:user,organization',
            'owner_id' => 'nullable|uuid',
        ]);
        $uid = (string) $r->user()->id;
        $made = $this->labels->create($uid, $d);
        abort_if(is_string($made), 422, is_string($made) ? $made : '');

        return response()->json(['data' => $this->labels->shape($made, $uid)], 201);
    }

    public function update(Request $r, string $id)
    {
        $d = $r->validate([
            'name' => 'sometimes|required|string|max:80',
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'description' => 'sometimes|nullable|string|max:4000',
            'starts_on' => 'sometimes|nullable|date_format:Y-m-d',
            'ends_on' => 'sometimes|nullable|date_format:Y-m-d',
            'status' => 'sometimes|required|in:active,archived',
        ]);
        $uid = (string) $r->user()->id;
        $row = $this->labels->update($uid, $id, $d);
        abort_if($row === null, 404, __('That label was not found.'));
        abort_if(is_string($row), 422, is_string($row) ? $row : '');

        return ['data' => $this->labels->shape($row, $uid)];
    }

    public function destroy(Request $r, string $id)
    {
        $done = $this->labels->remove((string) $r->user()->id, $id);
        abort_if($done === null, 404, __('That label was not found.'));
        abort_if(is_string($done), 422, is_string($done) ? $done : '');

        return response()->noContent();
    }

    /** Puts a label on one item. The key is the id of the item, or the path of a media file. */
    public function attach(Request $r, string $id)
    {
        $d = $this->itemRules($r);
        $done = $this->labels->attach((string) $r->user()->id, $id, $d['kind'], $d['key']);
        abort_if($done === null, 404, __('That label or that item was not found.'));
        abort_if(is_string($done), 422, is_string($done) ? $done : '');

        return ['ok' => true];
    }

    /** Takes a label off one item. */
    public function detach(Request $r, string $id)
    {
        $d = $this->itemRules($r);
        $done = $this->labels->detach((string) $r->user()->id, $id, $d['kind'], $d['key']);
        abort_if($done === null, 404, __('That label is not on that item.'));

        return ['ok' => true];
    }

    /** The labels on each item of one list. The list sends its item keys in one call. */
    public function lookup(Request $r)
    {
        $d = $r->validate([
            'kind' => 'required|in:'.implode(',', Labels::ITEM_KINDS),
            'keys' => 'present|array|max:'.Labels::MAX_KEYS,
            'keys.*' => 'string|max:1000',
        ]);

        // An empty answer is sent as an object, so the page always reads a map.
        return ['data' => (object) $this->labels->lookup((string) $r->user()->id, $d['kind'], $d['keys'])];
    }

    /** The page of one project. It also opens for a label or a tag. */
    public function project(Request $r, string $id)
    {
        $uid = (string) $r->user()->id;
        $label = $this->labels->find($uid, $id);
        abort_if($label === null, 404, __('That project was not found.'));

        return Inertia::render('Personal/Project', ['label' => $this->labels->shape($label, $uid)]);
    }

    /** The notes, tasks, contacts, mail and media under one project. A bounded read for each kind. */
    public function projectItems(Request $r, string $id)
    {
        $uid = (string) $r->user()->id;
        $label = $this->labels->find($uid, $id);
        abort_if($label === null, 404, __('That project was not found.'));

        return ['label' => $this->labels->shape($label, $uid), 'items' => $this->labels->items($uid, $label), 'page' => Labels::PAGE];
    }

    private function itemRules(Request $r): array
    {
        return $r->validate([
            'kind' => 'required|in:'.implode(',', Labels::ITEM_KINDS),
            'key' => 'required|string|max:1000',
        ]);
    }
}
