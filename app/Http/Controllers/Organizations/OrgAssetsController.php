<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\Organizations\OrgAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * W-0603 - what an organization owns: calendars, task lists, notes, files and media libraries.
 *
 * A person who belongs to the organization reads the list and opens a file. An officer adds and
 * removes. Everybody else is refused, and the refusal is decided at the moment of each request.
 */
class OrgAssetsController extends Controller
{
    public function __construct(private readonly OrgAssets $assets) {}

    /** The person's organizations by name, with the files and media libraries they own. */
    public function mine(Request $r)
    {
        return response()->json($this->assets->mine((string) $r->user()->id));
    }

    /** Everything one organization owns. */
    public function index(Request $r, string $organization)
    {
        return response()->json($this->state($r, $organization));
    }

    /** An officer makes a calendar, a task list, a note, a file or a media library. */
    public function store(Request $r, string $organization)
    {
        $this->state($r, $organization);
        $d = $r->validate($this->fileRules() + [
            'kind' => ['required', 'string', 'in:'.implode(',', OrgAssets::KINDS)],
            'name' => ['nullable', 'string', 'max:180'],
            'title' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:20000'],
        ], $this->fileMessages());

        return $this->done($r, $organization, $this->assets->add($r->user(), $organization, $d['kind'], $d, $d['file'] ?? null));
    }

    /** An officer adds an event to a calendar, a task to a task list, or a sound or video file to a media library. */
    public function storeItem(Request $r, string $organization, string $kind, string $id)
    {
        $this->state($r, $organization);
        $d = $r->validate($this->fileRules() + [
            'name' => ['nullable', 'string', 'max:180'],
            'title' => ['nullable', 'string', 'max:240'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:200'],
        ], $this->fileMessages());

        return $this->done($r, $organization, $this->assets->addItem($r->user(), $organization, $kind, $id, $d, $d['file'] ?? null));
    }

    /** An officer removes an asset, or an event, a task or a file inside one. */
    public function destroy(Request $r, string $organization, string $kind, string $id)
    {
        $this->state($r, $organization);

        return $this->done($r, $organization, $this->assets->remove($r->user(), $organization, $kind, $id));
    }

    /**
     * Send one file. A file of a media library plays in the page when the address asks for it.
     * Every other file is saved by the browser and never opens inside this site.
     */
    public function file(Request $r, string $organization, string $file)
    {
        $this->state($r, $organization);
        $row = $this->assets->file($organization, $file);
        $disk = Storage::disk($this->assets->disk());
        abort_unless($row && $disk->exists((string) $row->path), 404);
        $headers = ['Content-Type' => (string) $row->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        $name = HouseholdFiles::safeName((string) $row->name);
        $plays = $row->library_id !== null && $r->boolean('play') && preg_match('#^(audio|video)/#', (string) $row->mime) === 1;

        return $plays ? $disk->response((string) $row->path, $name, $headers) : $disk->download((string) $row->path, $name, $headers);
    }

    /** What the organization owns, for a person who belongs to it now. Anybody else is refused. */
    private function state(Request $r, string $organization): array
    {
        $view = $this->assets->view($r->user(), $organization);
        abort_if($view === null, 403, __('Only the members of this organization see what it owns.'));

        return $view;
    }

    private function done(Request $r, string $organization, ?string $problem)
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], str_starts_with($problem, 'Only an officer') ? 403 : 422);
        }

        return response()->json($this->state($r, $organization));
    }

    /** @return array<string, list<string>> */
    private function fileRules(): array
    {
        return ['file' => ['nullable', 'file', 'max:'.(((int) config('household.files.max_mb', 25)) * 1024)]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        $max = (int) config('household.files.max_mb', 25);

        return ['file.max' => __('This file is too large. The limit is :max MB.', ['max' => $max]), 'file.uploaded' => __('This file is too large. The limit is :max MB.', ['max' => $max])];
    }
}
