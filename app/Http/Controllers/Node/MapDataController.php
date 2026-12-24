<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BaselineBundle;
use App\Services\Node\BaselineFetch;
use App\Services\Node\MapBundleSettings;
use App\Services\Node\MapBundleShare;
use App\Services\Node\MapFilesKeeper;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0779, W-0793 - the card "Map data and communities of Earth" on the page Tools to add. Every
 * signed-in person reads the state. Only the owner of the box changes something.
 */
class MapDataController extends Controller
{
    public function __construct(private readonly MapFilesKeeper $keeper) {}

    public function data(Request $request): JsonResponse
    {
        return response()->json($this->keeper->state(DisplaySession::operator($request)));
    }

    /** Saves the address and the switches. An address that does not answer is saved, and the answer says so. */
    public function save(Request $request, MapBundleShare $share): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'url' => ['sometimes', 'nullable', 'string', 'max:300'],
            'sha256' => ['sometimes', 'nullable', 'string', 'regex:/^\s*[0-9a-fA-F]{64}\s*$/'],
            'auto' => ['sometimes', 'boolean'],
            'keep_files' => ['sometimes', 'boolean'],
            'share' => ['sometimes', 'boolean'],
        ], ['sha256.regex' => __('The check number has 64 characters: digits and the letters a to f.')]);
        abort_unless(MapBundleSettings::available(), 503, __('This box needs a database update first.'));

        $answers = null;
        if (array_key_exists('url', $data)) {
            $typed = trim((string) $data['url']);
            // An address copied from another box can end with the name of one file. The folder is meant.
            $typed = preg_replace('#/'.preg_quote(BaselineBundle::DESCRIPTOR, '#').'$#', '', $typed);
            $url = $typed === '' ? null : BaselineBundle::cleanUrl((string) $typed);
            if ($typed !== '' && $url === null) {
                return response()->json(['message' => __('Type an address that starts with https://.'), 'errors' => ['url' => [__('Type an address that starts with https://.')]]], 422);
            }
            MapBundleSettings::save(['bundle_url' => $url, 'manifest_sha256' => $url === null ? null : (strtolower(trim((string) ($data['sha256'] ?? ''))) ?: null)]);
            $answers = $url === null ? null : app(BaselineBundle::class)->describe(null, null, true) !== null;
        }
        if (array_key_exists('auto', $data)) {
            // Switched on: an earlier stop is taken back. Switched off: an earlier request ends too.
            MapBundleSettings::save(['auto_fetch' => $data['auto'], 'auto_since' => $data['auto'] ? now() : null]);
        }
        if (array_key_exists('keep_files', $data)) {
            MapBundleSettings::save(['keep_files' => $data['keep_files']]);
        }
        $why = array_key_exists('share', $data) ? $share->allow(true, (bool) $data['share']) : null;

        return response()->json($this->keeper->state(true) + ['answers' => $answers, 'message' => MapFilesKeeper::refusal($why)]);
    }

    /** Checks every file and writes the list for other boxes. Starting it again always works. */
    public function check(Request $request, MapBundleShare $share): JsonResponse
    {
        $this->owner($request);
        $why = $share->check();
        abort_if($why !== null, 422, (string) MapFilesKeeper::refusal($why));

        return response()->json($this->keeper->state(true));
    }

    /** The owner asks for the files now. The search for a box that has them runs on the queue. */
    public function get(Request $request): JsonResponse
    {
        $this->owner($request);
        $why = $this->keeper->ask(true);
        abort_if($why !== null, 422, (string) MapFilesKeeper::refusal($why));

        return response()->json($this->keeper->state(true));
    }

    /** Stops the download or the load. It works in every state. */
    public function stop(Request $request, BaselineFetch $fetch): JsonResponse
    {
        $this->owner($request);
        $fetch->stop($request->user());

        return response()->json($this->keeper->state(true));
    }

    private function owner(Request $request): void
    {
        abort_unless(DisplaySession::operator($request), 403, (string) MapFilesKeeper::refusal('not_operator'));
    }
}
