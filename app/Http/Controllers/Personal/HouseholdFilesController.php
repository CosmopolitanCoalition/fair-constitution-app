<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\Households;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Files a household shares: list, add, download, rename, delete.
 * A person who is not an active member gets "not found" for every address here.
 */
class HouseholdFilesController extends Controller
{
    public function __construct(private readonly Households $households, private readonly HouseholdFiles $files) {}

    public function index(Request $r, string $id)
    {
        $me = $this->member($r, $id);

        return response()->json($this->state($r, $id, $me));
    }

    public function store(Request $r, string $id)
    {
        $me = $this->member($r, $id);
        if ($me->role === 'guest') {
            return response()->json(['message' => __('Guests read the files. They do not add files.')], 403);
        }
        $max = (int) config('household.files.max_mb', 25);
        $d = $r->validate(
            ['file' => ['required', 'file', 'max:'.($max * 1024)], 'name' => ['nullable', 'string', 'max:180']],
            ['file.max' => __('This file is too large. The limit is :max MB.', ['max' => $max]), 'file.uploaded' => __('This file is too large. The limit is :max MB.', ['max' => $max])],
        );

        return $this->done($r, $id, $me, $this->files->add((string) $r->user()->id, $id, $d['file'], $d['name'] ?? null));
    }

    /** Send the file as a download. The browser saves it; it never opens inside this site. */
    public function download(Request $r, string $id, string $file)
    {
        $this->member($r, $id);
        // Lane audience-rings: the audience class (W-0504) decides who reads one file.
        abort_unless(app(\App\Services\Sharing\Audience::class)->may((string) $r->user()->id, 'file', $file), 404);
        $row = $this->files->find($id, $file);
        $disk = Storage::disk($this->files->disk());
        abort_unless($row && $disk->exists((string) $row->path), 404);

        return $disk->download((string) $row->path, HouseholdFiles::safeName((string) $row->name), [
            'Content-Type' => (string) $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function rename(Request $r, string $id, string $file)
    {
        $me = $this->member($r, $id);
        abort_unless($this->files->find($id, $file), 404);
        $d = $r->validate(['name' => ['required', 'string', 'max:180']]);

        return $this->done($r, $id, $me, $this->files->rename((string) $r->user()->id, $id, $file, $d['name']), 403);
    }

    public function destroy(Request $r, string $id, string $file)
    {
        $me = $this->member($r, $id);
        abort_unless($this->files->find($id, $file), 404);

        return $this->done($r, $id, $me, $this->files->delete((string) $r->user()->id, $id, $file), 403);
    }

    /** The person's active membership, or "not found". */
    private function member(Request $r, string $id): object
    {
        $me = $this->households->membership((string) $r->user()->id, $id);
        abort_unless($me, 404);

        return $me;
    }

    private function done(Request $r, string $id, object $me, ?string $problem, int $status = 422)
    {
        return $problem === null ? response()->json($this->state($r, $id, $me)) : response()->json(['message' => $problem], $status);
    }

    private function state(Request $r, string $id, object $me): array
    {
        return [
            'data' => $this->files->list((string) $r->user()->id, $id),
            'can_add' => $me->role !== 'guest',
            'max_mb' => (int) config('household.files.max_mb', 25),
            'types' => array_keys((array) config('household.files.types', [])),
        ];
    }
}
