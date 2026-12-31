<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Play\LivePlay;
use App\Services\Media\Play\PlayCopies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lane player-gaps (W-0745). The player asks how one file of the person's media folder plays:
 * directly, from a ready copy, or after the media worker made a copy. The copy is served only to
 * the person who owns the file.
 */
class PlayCopyController extends Controller
{
    public function __construct(private readonly PlayCopies $copies) {}

    /** How one file plays. Opening a file that needs a copy starts one copy job, or reuses the one that runs. */
    public function open(Request $r): JsonResponse
    {
        $d = $r->validate(['path' => ['required', 'string', 'max:1000'], 'again' => ['nullable', 'boolean']]);
        $live = ($d['again'] ?? false) ? null : $this->live((string) $r->user()->id, (string) $d['path']);
        if ($live !== null) {
            return response()->json($live);
        }
        $out = $this->copies->open((string) $r->user()->id, (string) $d['path'], (bool) ($d['again'] ?? false));
        $status = match ($out['mode']) {
            'none' => 409,
            'missing' => 404,
            default => 200,
        };

        return response()->json($out, $status);
    }

    /**
     * The answer when the film plays while it is changed (LivePlay), or directly. Null when that way is not open.
     *
     * @return array<string, mixed>|null
     */
    private function live(string $userId, string $rel): ?array
    {
        $file = $this->file($userId, $rel);
        $plan = $file === null ? null : app(LivePlay::class)->plan($file);

        return match (true) {
            $plan === null => null,
            $plan['direct'] => ['mode' => 'direct'],
            default => ['mode' => 'live', 'src' => '/workspace/media/play/live?path='.rawurlencode(trim(str_replace('\\', '/', $rel), '/')), 'seconds' => $plan['seconds']],
        };
    }

    /**
     * The page tells which film the person stands on. The film is read once now, so it starts sooner when it is chosen.
     * Nothing is copied and nothing is kept but the answer of the probe program (LivePlay::plan).
     */
    public function look(Request $r): \Illuminate\Http\Response
    {
        $file = $this->file((string) $r->user()->id, (string) $r->query('path', ''));
        $file === null || app(LivePlay::class)->plan($file);

        return response()->noContent();
    }

    /** The real path of one file of the person. A file in a locked library is not found while the locked area is closed. */
    private function file(string $userId, string $rel): ?string
    {
        $folder = app(PersonalMediaFolder::class);
        $root = $folder->root($userId);
        $file = $root === null || trim($rel, '/') === '' ? null : $folder->resolve($root, $rel);

        return $file !== null && is_file($file) && ! app(\App\Services\Personal\Groupings::class)->mediaHidden($userId, trim(str_replace('\\', '/', $rel), '/')) ? $file : null;
    }

    /** The film from a point on, changed while it plays. */
    public function stream(Request $r): StreamedResponse
    {
        $file = $this->file((string) $r->user()->id, (string) $r->query('path', ''));
        $plan = $file === null ? null : app(LivePlay::class)->plan($file);
        abort_if($plan === null, 404, __('File not found.'));

        return app(LivePlay::class)->stream($file, $plan, (float) $r->query('at', 0));
    }

    /** The ready copy of one file. The framework answers range requests, so seeking works. */
    public function copy(Request $r, string $id): BinaryFileResponse
    {
        $file = $this->copies->copyFile((string) $r->user()->id, $id);
        abort_unless($file !== null, 404, __('File not found.'));

        return response()->file($file, ['Content-Type' => 'video/mp4']);
    }
}
