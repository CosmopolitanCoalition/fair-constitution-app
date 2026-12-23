<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Articles\ArticleFollowers;
use App\Services\Articles\ArticleMail;
use App\Services\Articles\ArticleRefused;
use App\Services\Articles\Articles;
use App\Services\Articles\CommunityArticles;
use App\Services\Feed\Posts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane long-posts (W-0749): the articles page at /settings/articles.
 *
 * Every signed-in person opens it. It lists the person's articles and those of the organizations
 * they write for, the writers the person follows and the newest articles of those writers. Each
 * write answers with the article's editor data, or with one plain sentence and status 422. An
 * article the person may not change answers "not found".
 */
class ArticlesController extends Controller
{
    public function __construct(
        private readonly Articles $articles,
        private readonly ArticleFollowers $followers,
        private readonly ArticleMail $mail,
        private readonly Posts $posts,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Personal/Articles', ['view' => $this->listView($request->user())]);
    }

    public function data(Request $request): JsonResponse
    {
        return response()->json($this->listView($request->user()));
    }

    public function create(Request $request): JsonResponse
    {
        $d = $request->validate(['writer_type' => 'required|string|in:'.implode(',', Articles::WRITER_TYPES), 'writer_id' => 'required|uuid', 'title' => 'required|string|max:400']);

        return $this->attempt(function () use ($request, $d) {
            $id = $this->articles->create($request->user(), $d['writer_type'], strtolower($d['writer_id']), $d['title']);

            return $this->articles->view($request->user(), $this->articles->find($request->user(), $id));
        });
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->attempt(fn () => $this->articles->view($request->user(), $this->articles->find($request->user(), $id)));
    }

    public function save(Request $request, string $id): JsonResponse
    {
        $d = $request->validate([
            'title' => 'sometimes|string|max:400', 'summary' => 'sometimes|nullable|string|max:2000',
            'cover_file_id' => 'sometimes|nullable|string|max:40', 'blocks' => 'sometimes|array|max:200',
            'scope' => 'sometimes|string|max:14', 'scope_ref' => 'sometimes|nullable|uuid',
        ]);

        return $this->attempt(function () use ($request, $id, $d) {
            $by = $request->user();
            $this->articles->save($by, $this->articles->find($by, $id), $request->only(array_keys($d)));

            return $this->articles->view($by, $this->articles->find($by, $id));
        });
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        // Lane age-and-article (ruling 2026-12-14): a publish to a community carries the person's
        // confirmation. scope=community also sends an article already published elsewhere.
        $d = $request->validate(['scope' => 'sometimes|nullable|string|in:community', 'scope_ref' => 'sometimes|nullable|uuid', 'confirm_fixed' => 'sometimes|boolean']);

        return $this->attempt(function () use ($request, $id, $d) {
            $by = $request->user();
            $found = $this->articles->find($by, $id);
            $row = ($d['scope'] ?? null) === CommunityArticles::SCOPE
                ? app(CommunityArticles::class)->publish($by, $found, $d['scope_ref'] ?? null, (bool) ($d['confirm_fixed'] ?? false))
                : $this->articles->publish($by, $found, (bool) ($d['confirm_fixed'] ?? false));
            $mailed = $this->mail->afterPublish($row);

            return $this->articles->view($by, $this->articles->find($by, $id)) + ['mail_queued' => $mailed];
        });
    }

    public function unpublish(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $by = $request->user();
            $this->articles->unpublish($by, $this->articles->find($by, $id));

            return $this->articles->view($by, $this->articles->find($by, $id));
        });
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $by = $request->user();
            $this->articles->remove($by, $this->articles->find($by, $id));

            return $this->listView($by);
        });
    }

    /** The followers of a writer the person writes for: the count, the names and the count of mail readers. */
    public function followers(Request $request): JsonResponse
    {
        $d = $request->validate(['writer_type' => 'required|string|in:'.implode(',', Articles::WRITER_TYPES), 'writer_id' => 'required|uuid']);
        $id = strtolower($d['writer_id']);
        if (! $this->articles->mayWrite($request->user(), $d['writer_type'], $id)) {
            return response()->json(['message' => __('That writer was not found.')], 404);
        }

        return response()->json([
            'count' => $this->followers->count($d['writer_type'], $id),
            'people' => $this->followers->list($d['writer_type'], $id),
            'mail_readers' => $this->mail->count($d['writer_type'], $id),
        ]);
    }

    /** The newest articles of the writers the person follows. */
    public function following(Request $request): JsonResponse
    {
        $d = $request->validate(['page' => 'nullable|integer|min:1|max:'.Articles::MAX_PAGES]);

        return response()->json($this->followers->feed($request->user(), (int) ($d['page'] ?? 1)));
    }

    public function follow(Request $request): JsonResponse
    {
        $d = $request->validate(['writer_type' => 'required|string|in:'.implode(',', Articles::WRITER_TYPES), 'writer_id' => 'required|uuid']);

        return $this->attempt(function () use ($request, $d) {
            $this->followers->follow($request->user(), $d['writer_type'], $d['writer_id']);

            return ['following' => $this->followers->following($request->user())];
        });
    }

    public function unfollow(Request $request): JsonResponse
    {
        $d = $request->validate(['writer_type' => 'required|string|in:'.implode(',', Articles::WRITER_TYPES), 'writer_id' => 'required|uuid']);

        return $this->attempt(function () use ($request, $d) {
            $this->followers->unfollow($request->user(), $d['writer_type'], $d['writer_id']);

            return ['following' => $this->followers->following($request->user())];
        });
    }

    private function listView(User $by): array
    {
        // Lane age-and-article: the communities the person belongs to are an audience of an article too.
        $audiences = $this->posts->audiences((string) $by->getKey());

        return [
            'ready' => $this->articles->ready(),
            'writers' => $this->articles->writers($by),
            'articles' => $this->articles->mine($by),
            'audiences' => $audiences,
            'following' => $this->followers->following($by),
            'mail_available' => $this->mail->available(),
        ];
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (ArticleRefused $e) {
            $missing = str_ends_with($e->getMessage(), 'was not found.');

            return response()->json(['message' => $e->getMessage()], $missing ? 404 : 422);
        }
    }
}
