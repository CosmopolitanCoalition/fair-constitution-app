<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Controller;
use App\Support\MediaMeta;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * VideoLibraryController — the Learn · video library surface (the app port of
 * the operator's Coalition multi-track player; design contract
 * mockups/v3/shared/video-player.html).
 *
 * Public, read-only: the library is teaching content, browsable by anyone. The
 * catalog is resolved from MediaMeta (config/cga/media.php); the media host is
 * env-driven and passed to the client so the player renders the labelled poster
 * placeholder until a host is configured, then lights up with real playback.
 *
 * Registered surface metadata connects the library to its Learn guidance.
 */
class VideoLibraryController extends Controller
{
    /** The films on one page of the list. */
    public const PER_PAGE = 24;

    /**
     * The library page. The list is paged, and a list row holds only what the list shows.
     * The language tables of a film (about seventy audio and caption rows each) travel only for
     * the film the page opens on. The page asks details() for another film when the viewer picks it.
     */
    public function index(Request $request): Response
    {
        // LE-3: ?v=<id> preselects a film (the Learn flyout deep-links the
        // lesson's assigned video here). An unknown id is ignored — the page
        // opens on the first film, never errors.
        // W-0449: a film hidden in the video manager is left out of this list.
        $videos = MediaMeta::visible();
        $ids = array_column($videos, 'id');
        $requested = (string) $request->query('v', '');
        $preselect = in_array($requested, $ids, true) ? $requested : null;

        $total = count($videos);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = (int) $request->query('page', 0);
        if ($page < 1) {
            // With no page asked for, the list opens on the page that holds the chosen film.
            $page = $preselect !== null ? intdiv((int) array_search($preselect, $ids, true), self::PER_PAGE) + 1 : 1;
        }
        $page = min($page, $pages);
        $slice = array_slice($videos, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        // A chosen film that is not on this page is ignored. The page opens on its first film.
        if ($preselect !== null && ! in_array($preselect, array_column($slice, 'id'), true)) {
            $preselect = null;
        }
        $current = null;
        foreach ($slice as $video) {
            if ($preselect === null || $video['id'] === $preselect) {
                $current = $video;
                break;
            }
        }

        return Inertia::render('Learn/VideoLibrary', [
            'surface'   => SurfaceMeta::for('learn/video-library'),
            'videos'    => array_map([self::class, 'row'], $slice),
            'current'   => $current,
            'pager'     => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => self::PER_PAGE],
            'baseUrl'   => MediaMeta::baseUrl(),
            'preselect' => $preselect,
            // W-0432 — the signed-in viewer's saved player prefs + the PUT
            // endpoint. Null for a guest (localStorage-only).
            ...VideoPrefsController::pageProps($request),
        ]);
    }

    /**
     * GET /videos/{id}/details - one film with its audio and caption language tables, as JSON.
     * Public, like the library page. An unknown id answers 404.
     */
    public function details(string $id): JsonResponse
    {
        try {
            $video = MediaMeta::for($id);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return response()->json(['video' => $video])->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * One list row: what the list and the film selector show, and what the player needs to
     * start the picture. The track tables are replaced by their counts.
     *
     * @param  array<string, mixed>  $video
     * @return array<string, mixed>
     */
    public static function row(array $video): array
    {
        return [
            'id' => $video['id'],
            'subject' => $video['subject'] ?? null,
            'master' => $video['master'] ?? null,
            'title' => $video['title'] ?? null,
            'title_key' => $video['title_key'] ?? null,
            'poster' => $video['poster'] ?? 'learn',
            'seconds' => $video['seconds'] ?? null,
            'available' => (bool) ($video['available'] ?? false),
            'audio_count' => count($video['audio'] ?? []),
            'captions_count' => count($video['captions'] ?? []),
        ];
    }
}
