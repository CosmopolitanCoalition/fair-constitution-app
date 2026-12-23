<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Contacts\GroupContacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * W-0682 - the contact lists of a household and of an organization. GroupContacts decides who
 * reads and who changes. Each answer for a list or a contact the person does not read is a 404,
 * the same as for one that does not exist.
 */
class GroupContactsApiController extends Controller
{
    /**
     * A new GroupContacts for each request. The router keeps one controller object for each route,
     * and GroupContacts keeps the groups of a person for its own life. A fresh one here means the
     * groups are read again on every request, so a person who left a group loses sight at once.
     */
    private function groups(): GroupContacts
    {
        return app(GroupContacts::class);
    }

    /** The sources the contact pages show: the person's own list, each household and each organization. */
    public function sources(Request $r): array
    {
        return ['data' => $this->groups()->sources($r->user())];
    }

    /** The contacts of every source the person reads, or of one source, that match the words. */
    public function search(Request $r): array
    {
        $d = $r->validate(['q' => 'nullable|string|max:120', 'source' => 'nullable|string|max:60', 'limit' => 'nullable|integer|min:1|max:200']);

        return ['data' => $this->groups()->search($r->user(), (string) ($d['q'] ?? ''), $d['source'] ?? null, (int) ($d['limit'] ?? 50))];
    }

    /** One group contact. */
    public function show(Request $r, string $id): array
    {
        $row = $this->groups()->find((string) $r->user()->id, $id);
        abort_unless($row !== null, 404, __(GroupContacts::NOT_FOUND));

        return ['data' => $this->groups()->annotate($r->user(), [$row])[0]];
    }

    /** Adds a contact to the list of a household or an organization. */
    public function store(Request $r, string $type, string $group): JsonResponse
    {
        abort_unless(in_array($type, GroupContacts::TYPES, true), 404);
        $this->refuseKitOff($type);
        $out = $this->groups()->add($r->user(), $type, $group, $this->rules($r, true));

        return $this->answer($r, $out, 201);
    }

    /** Changes the fields of one group contact. */
    public function update(Request $r, string $id): JsonResponse
    {
        $no = $this->groups()->change($r->user(), $id, $this->rules($r, false));

        return $this->answer($r, $no ?? ['id' => $id]);
    }

    /** Takes one contact out of the list of a group. */
    public function destroy(Request $r, string $id): JsonResponse
    {
        $no = $this->groups()->remove($r->user(), $id);
        abort_if($no !== null, $no['status'] ?? 404, $no['message'] ?? __(GroupContacts::NOT_FOUND));

        return response()->json(['done' => true]);
    }

    /** Copies one group contact to the person's own list. */
    public function copy(Request $r, string $id): JsonResponse
    {
        $out = $this->groups()->copyToMine($r->user(), $id);
        if (isset($out['id'])) {
            // The person's other screens read the list again (ids only).
            app(\App\Services\Personal\ChangeFeed::class)->record((string) $r->user()->id, 'contact', $out['id'], 'added');

            return response()->json(['data' => DB::table('crm_contacts')->find($out['id'])], 201);
        }

        return $this->answer($r, $out);
    }

    /** Offers one of the person's own contacts to the list of a household or an organization. */
    public function offer(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['type' => 'required|string|in:'.implode(',', GroupContacts::TYPES), 'group' => 'required|uuid']);
        $this->refuseKitOff($d['type']);

        return $this->answer($r, $this->groups()->offer($r->user(), $id, $d['type'], $d['group']), 201);
    }

    /**
     * W-0533: a request that names a household or an organization gets a plain refusal when the
     * node operator switched that kit off. The same answer as the pages give (EnforceNodeKits).
     * The lists themselves are already empty then (GroupContacts::owners).
     */
    private function refuseKitOff(string $type): void
    {
        if (! app(\App\Services\Node\NodeKits::class)->on($type)) {
            abort(response()->json(['message' => __('This is switched off on this box.'), 'kit' => $type], 403));
        }
    }

    /**
     * The answer of a change: the row with its source on success, or the refusal.
     *
     * @param  array<string, mixed>  $out
     */
    private function answer(Request $r, array $out, int $status = 200): JsonResponse
    {
        if (isset($out['status'])) {
            abort((int) $out['status'], (string) ($out['message'] ?? __(GroupContacts::NOT_FOUND)));
        }
        $row = DB::table('crm_contacts')->where('id', (string) $out['id'])->first();

        return response()->json(['data' => $row !== null ? $this->groups()->annotate($r->user(), [$row])[0] : null], $status);
    }

    /** The same fields and rules as a personal contact. */
    private function rules(Request $r, bool $create): array
    {
        return $r->validate([
            'name' => ($create ? 'required' : 'sometimes').'|string|max:160', 'organization' => 'nullable|string|max:160',
            'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:40',
            'contact_class' => 'nullable|in:standard,vip,blocked', 'tags' => 'nullable|array|max:20', 'tags.*' => 'string|max:40',
        ]);
    }
}
