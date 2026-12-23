<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\Mesh\LinkedShareCopies;
use App\Services\Mesh\LinkedShareServe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane linked-shares (W-0617): a person shares one calendar, note or file with a person on a
 * linked node, and sees what linked nodes share with them.
 *
 * Any signed-in person reads their own lists. Sharing is checked in the consent ledger: only the
 * owner shares, and only under an approved link that covers the item. Ending a share uses the
 * sharing page (/settings/sharing), which owns withdrawal.
 */
class LinkedSharesController extends Controller
{
    public function __construct(
        private readonly LinkedShareServe $serve,
        private readonly LinkedShareCopies $copies,
    ) {}

    /** What this person can share, and with whom. */
    public function shareable(Request $r): JsonResponse
    {
        return response()->json($this->serve->shareable($r->user()));
    }

    /** Shares one item with the other side of a link, to read only. */
    public function share(Request $r): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['calendar', 'note', 'file'])],
            'item_id' => ['required', 'uuid'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $why = $this->serve->share($r->user(), $data['link_id'], $data['kind'], $data['item_id'], isset($data['days']) ? (int) $data['days'] : null);
        if ($why !== null) {
            return response()->json(['message' => $why], 422);
        }

        return response()->json($this->serve->shareable($r->user()));
    }

    /**
     * The items linked nodes share with this person, of the kinds asked for. A link that was not
     * read a short time ago is read first.
     */
    public function index(Request $r): JsonResponse
    {
        $kinds = $this->kinds($r);
        $read = $this->copies->refresh($r->user());

        return response()->json(['items' => $this->copies->copies($r->user(), $kinds), 'failed' => $read['failed']]);
    }

    /** Reads every linked node now. */
    public function refresh(Request $r): JsonResponse
    {
        $kinds = $this->kinds($r);
        $read = $this->copies->refresh($r->user(), true);

        return response()->json(['items' => $this->copies->copies($r->user(), $kinds), 'failed' => $read['failed']]);
    }

    /** Opens one shared file. The node that owns it checks the grant again now. */
    public function file(Request $r, string $id): Response
    {
        $file = $this->copies->openFile($r->user(), $id);
        abort_if($file === null, 404, __('This file is not shared with you now.'));

        return response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.HouseholdFiles::safeName($file['name']).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return list<string> */
    private function kinds(Request $r): array
    {
        $asked = $r->input('kinds', LinkedShareCopies::KINDS);
        $asked = is_string($asked) ? explode(',', $asked) : (is_array($asked) ? $asked : []);

        return array_values(array_intersect(LinkedShareCopies::KINDS, array_filter($asked, 'is_string')));
    }
}
