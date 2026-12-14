<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Replication\CopyRestore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-0505, lane copies-restore - reading a copy back into the tables, and the key file. Any
 * signed-in person reads their own list. Each action is checked in the service: only the owner
 * of the data previews, confirms, or takes a key file.
 */
class CopyRestoreController extends Controller
{
    public function __construct(private readonly CopyRestore $restore) {}

    /** The restores and key files of this person, newest first. */
    public function list(Request $r): JsonResponse
    {
        return response()->json(['ready' => $this->restore->ready(), 'restores' => $this->restore->history($r->user())]);
    }

    /** Reads the copy back and shows what a restore would add and change. Writes nothing to the tables. */
    public function preview(Request $r, string $id): JsonResponse
    {
        $out = $this->restore->preview($r->user(), $id);

        return response()->json($out + ['restores' => $this->restore->history($r->user())], $out['error'] === null ? 200 : 422);
    }

    /** Writes the copy into the tables with the owner's choice for rows that differ. */
    public function confirm(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'choice' => ['required', Rule::in(CopyRestore::CHOICES)],
            'choices' => ['nullable', 'array', 'max:1000'],
            'choices.*' => [Rule::in(CopyRestore::CHOICES)],
        ]);
        $out = $this->restore->confirm($r->user(), $id, $data['choice'], (array) ($data['choices'] ?? []));

        return response()->json($out + ['restores' => $this->restore->history($r->user())], $out['error'] === null ? 200 : 422);
    }

    /** Makes the key file of a copy once. The answer is not kept by any cache. */
    public function exportKey(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['phrase' => ['required', 'string', 'max:200']]);
        $out = $this->restore->exportKey($r->user(), $id, $data['phrase']);
        if ($out['error'] !== null) {
            return response()->json(['message' => $out['error']], 422);
        }

        return response()->json(['file' => $out['file'], 'name' => $out['name']])
            ->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }

    /** Brings a copy to this box with its key file and the link to the box that holds it. */
    public function importKey(Request $r): JsonResponse
    {
        $data = $r->validate([
            'key_file' => ['required', 'string', 'max:'.CopyRestore::MAX_KEY_FILE],
            'phrase' => ['required', 'string', 'max:200'],
            'link_id' => ['required', 'uuid'],
        ]);
        $error = $this->restore->importKey($r->user(), $data['key_file'], $data['phrase'], $data['link_id']);

        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json(['restores' => $this->restore->history($r->user())]);
    }
}
