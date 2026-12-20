<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\ToolDrafts;
use Illuminate\Http\Request;

/**
 * Work row W-0525 - the tool registry, read by an automation workflow with a key of one person.
 * The list is ToolCatalog, the one owner of the assistant's tools: the same rows the tools page
 * shows, with the same switch state for the owner of the key. No secret and no personal record
 * is in the answer. A workflow may draft a tool. A drafted tool is inactive until the owner
 * approves the request on their own screen.
 */
class ToolCatalogApiController extends Controller
{
    public function index(Request $r, ToolCatalog $catalog, ToolDrafts $drafts)
    {
        $uid = (string) $r->user()->id;
        $listing = $catalog->listing($uid);
        $tools = array_map(fn ($t) => [
            'id' => $t['id'], 'name' => $t['name'], 'toolkit' => $t['toolkit'], 'does' => $t['does'], 'reads' => $t['reads'], 'writes' => $t['writes'],
            'class' => $t['class'], 'needs_approval' => $t['needs_approval'], 'min_surface' => $t['min_surface'], 'phrases' => $t['phrases'],
            'status' => $t['status'], 'on' => (bool) $t['on'],
        ], $listing['tools']);

        return ['data' => [
            'tools' => $tools,
            'toolkits' => array_map(fn ($k) => ['id' => $k['id'], 'name' => $k['name'], 'note' => $k['note']], $listing['toolkits']),
            'drafts' => array_map(fn ($d) => ['id' => $d['id'], 'name' => $d['name'], 'does' => $d['does'], 'phrases' => $d['phrases'], 'state' => $d['state'], 'active' => $d['active']],
                rescue(fn () => $drafts->list($uid), [], false)),
        ]];
    }

    /** Drafts a tool for the owner of the key and files the request to publish it. Nothing is active before the owner's yes. */
    public function draft(Request $r, ToolDrafts $drafts)
    {
        $d = $r->validate(['name' => 'required|string|max:60', 'does' => 'required|string|max:200', 'routine_id' => 'required|uuid',
            'phrases' => 'required|array|min:1|max:'.ToolDrafts::MAX_PHRASES, 'phrases.*' => 'required|string|max:80']);
        $uid = (string) $r->user()->id;
        $made = $drafts->draft($uid, $d, 'automation');
        if (is_string($made)) {
            abort(422, $made);
        }
        $keyId = $r->attributes->get('api_key_id');
        $card = $drafts->askPublish($uid, $made['id'], is_string($keyId) ? $keyId : null);

        return response()->json(['data' => ['id' => $made['id'], 'state' => 'waiting', 'active' => false, 'approval_id' => $card]], 201);
    }
}
