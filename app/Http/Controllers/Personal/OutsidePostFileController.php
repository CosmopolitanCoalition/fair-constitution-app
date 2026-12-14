<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Publishing\OutsidePosts;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostFiles;
use Illuminate\Support\Facades\Schema;

/**
 * Lane platform-posts (W-0643). Gives one file of an outside post to the platform that fetches it.
 *
 * Instagram and Threads fetch the files of a post from a web address. The route is signed and
 * short-lived (PostFileLinks), so only the link the sender made opens it. The file is given only
 * while its post is being sent. A post in any other state, a wrong number or a file that is gone
 * answers "not found". No session is needed: the platform's servers have none.
 */
class OutsidePostFileController extends Controller
{
    public function __construct(private readonly OutsidePosts $posts, private readonly PostFiles $files) {}

    public function show(string $id, int $n)
    {
        if (! Schema::hasTable(OutsidePosts::TABLE)) {
            abort(404);
        }
        $row = $this->posts->find($id);
        if ($row === null || (string) $row->state !== 'sending' || ($row->deleted_at ?? null) !== null) {
            abort(404);
        }
        $draft = PostDraft::fromRow($row);
        $file = $draft->attachments[$n] ?? null;
        $path = is_array($file) ? $this->files->fullPath($draft->ownerType, $draft->ownerId, $file) : null;
        if ($path === null) {
            abort(404);
        }

        return response()->file($path, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
