<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\Details\MediaDetails;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lane media-details (W-0727): the details page of the media library, the lookup run, one item,
 * its art, the wrong-match action (another result, or clear), and the switch of the album and
 * artist source that needs no key.
 *
 * Every signed-in person reads the page. A person reads the details of their own items, and the
 * details of an album whose owner opened their music to them. Only the owner changes an item.
 * A shared display in guest mode changes nothing.
 */
class MediaDetailsController extends Controller
{
    public function __construct(private readonly MediaDetails $details) {}

    public function page()
    {
        return Inertia::render('Personal/MediaDetails');
    }

    /** The run, the counts, the key state, the attribution line and one page of the person's items. */
    public function state(Request $request): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $kind = $request->query('kind');

        return response()->json([
            'run' => $this->details->progress($uid),
            'list' => $this->details->items($uid, is_string($kind) ? $kind : null, max(0, (int) $request->query('offset', 0))),
            'can_change' => DisplaySession::mode($request) === null,
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $said = $this->details->start($uid);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['run' => $this->details->progress($uid)]);
    }

    /** The person turns a details source with no key on or off (the album and artist catalogue). */
    public function source(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $data = $request->validate(['id' => ['required', 'string', 'max:32'], 'on' => ['required', 'boolean']]);
        $said = $this->details->setSource($uid, $data['id'], (bool) $data['on']);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['run' => $this->details->progress($uid)]);
    }

    public function stop(Request $request): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $said = $this->details->stop($uid);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['run' => $this->details->progress($uid)]);
    }

    /** One item, for a person who may read it. Anybody else gets "not found". */
    public function show(Request $request, string $id): JsonResponse
    {
        $row = $this->details->readable((string) $request->user()->id, $id);
        abort_if($row === null, 404, __('Item not found.'));

        return response()->json(['item' => $this->details->present($row)]);
    }

    /** The poster or the backdrop of an item, read from the owner's folder. */
    public function art(Request $request, string $id, string $which): BinaryFileResponse
    {
        $file = $this->details->artFile((string) $request->user()->id, $id, $which);
        abort_if($file === null, 404, __('Picture not found.'));

        return response()->file($file, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Other results for the owner's item, for the wrong-match action. */
    public function candidates(Request $request, string $id): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $row = $this->details->own($uid, $id);
        abort_if($row === null, 404, __('Item not found.'));
        $data = $request->validate(['q' => ['nullable', 'string', 'max:200']]);
        $out = $this->details->candidates($uid, $row, $data['q'] ?? null);
        abort_if(is_string($out), 422, is_string($out) ? $out : '');

        return response()->json(['results' => $out]);
    }

    /** The owner picks another result for their item. */
    public function match(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $row = $this->details->own($uid, $id);
        abort_if($row === null, 404, __('Item not found.'));
        $data = $request->validate(['ref' => ['required', 'string', 'max:64']]);
        $said = $this->details->pick($uid, $row, $data['ref']);
        abort_if($said !== null, 422, (string) $said);

        return response()->json(['item' => $this->details->present($this->details->row($id))]);
    }

    /** The owner clears the details of their item. */
    public function clear(Request $request, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $uid = (string) $request->user()->id;
        $row = $this->details->own($uid, $id);
        abort_if($row === null, 404, __('Item not found.'));
        $this->details->clear($uid, $row);

        return response()->json(['item' => $this->details->present($this->details->row($id))]);
    }
}
