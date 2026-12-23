<?php

namespace App\Http\Controllers\Broadcast;

use App\Http\Controllers\Controller;
use App\Services\Broadcast\BroadcastScenes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * The signed-in person's broadcast scenes and overlay picture. Every route here reads and writes
 * only the caller's own record; no route takes another person's id.
 */
class BroadcastScenesController extends Controller
{
    public function __construct(private readonly BroadcastScenes $scenes) {}

    /** The person's scenes, the scene that is on, the overlay picture and the upload limits. */
    public function show(Request $r)
    {
        return response()->json($this->view($this->scenes->read((string) $r->user()->id)));
    }

    /** Save the whole list of scenes and which one is on. */
    public function save(Request $r)
    {
        abort_unless(BroadcastScenes::ready(), 503, __('Scenes cannot be saved on this box yet.'));
        $d = $r->validate([
            'scenes' => ['present', 'array', 'max:'.BroadcastScenes::MAX_SCENES],
            'scenes.*.id' => ['required', 'string', 'regex:/^[a-z0-9-]{1,40}$/', 'distinct'],
            'scenes.*.name' => ['required', 'string', 'max:40'],
            'scenes.*.layout' => ['required', Rule::in(BroadcastScenes::LAYOUTS)],
            'scenes.*.title' => ['nullable', 'string', 'max:80'],
            'scenes.*.lower_name' => ['nullable', 'string', 'max:60'],
            'scenes.*.lower_note' => ['nullable', 'string', 'max:80'],
            'scenes.*.picture' => ['nullable', 'boolean'],
            'scenes.*.picture_corner' => ['nullable', Rule::in(BroadcastScenes::CORNERS)],
            'scenes.*.picture_size' => ['nullable', Rule::in(BroadcastScenes::SIZES)],
            'active' => ['nullable', 'string', 'max:40'],
        ]);

        return response()->json($this->view($this->scenes->save((string) $r->user()->id, array_values($d['scenes']), $d['active'] ?? null)));
    }

    /** Take a new overlay picture. It replaces the one the person had. */
    public function upload(Request $r)
    {
        abort_unless(BroadcastScenes::ready(), 503, __('Scenes cannot be saved on this box yet.'));
        $r->validate(['picture' => ['required', 'file', 'max:'.BroadcastScenes::PICTURE_MAX_KB, 'mimetypes:'.implode(',', array_keys(BroadcastScenes::PICTURE_TYPES))]]);
        $picture = $this->scenes->storePicture((string) $r->user()->id, $r->file('picture'));
        if (! $picture) {
            return response()->json(['message' => __('This file is not a picture that can be used. Use a PNG, JPEG or WebP picture.')], 422);
        }

        return response()->json(['picture' => BroadcastScenes::pictureView($picture)]);
    }

    /** The person's own overlay picture, read from the private disk. */
    public function picture(Request $r)
    {
        $picture = $this->scenes->read((string) $r->user()->id)['picture'];
        $disk = Storage::disk(BroadcastScenes::DISK);
        // The stored path must be inside the caller's own folder.
        abort_unless($picture && str_starts_with($picture['path'], BroadcastScenes::folder((string) $r->user()->id).'/') && $disk->exists($picture['path']), 404);

        return response($disk->get($picture['path']), 200, [
            'Content-Type' => isset(BroadcastScenes::PICTURE_TYPES[$picture['mime'] ?? '']) ? $picture['mime'] : 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Remove the overlay picture. */
    public function removePicture(Request $r)
    {
        abort_unless(BroadcastScenes::ready(), 503, __('Scenes cannot be saved on this box yet.'));
        $this->scenes->removePicture((string) $r->user()->id);

        return response()->json(['picture' => null]);
    }

    /**
     * @param  array{scenes: list<array<string, mixed>>, active: string|null, picture: array<string, mixed>|null}  $state
     * @return array<string, mixed>
     */
    private function view(array $state): array
    {
        return [
            'scenes' => $state['scenes'],
            'active' => $state['active'],
            'picture' => BroadcastScenes::pictureView($state['picture']),
            'limits' => ['scenes' => BroadcastScenes::MAX_SCENES, 'picture_kb' => BroadcastScenes::PICTURE_MAX_KB, 'picture_types' => array_keys(BroadcastScenes::PICTURE_TYPES)],
        ];
    }
}
