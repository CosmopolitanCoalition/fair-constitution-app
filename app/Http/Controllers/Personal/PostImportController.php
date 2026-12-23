<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Import\ImportContext;
use App\Services\Import\ImportLedger;
use App\Services\Import\Kinds\PostsImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0827. A person brings their own posts in from the export file of another platform, on the
 * posts page. Each post takes its original date.
 *
 * The person sends the outbox file of their account export and chooses who reads the posts: only
 * them, or everyone on this box. One request writes a bounded number of new posts. When the file
 * holds more, the answer says so and the person sends the same file again: the posts that came in
 * before are skipped. The run shows on the import page with its counts.
 */
class PostImportController extends Controller
{
    public function __construct(private readonly PostsImporter $importer, private readonly ImportLedger $ledger) {}

    public function store(Request $r): JsonResponse
    {
        $max = max(1, (int) config('posts.import.max_mb', 64));
        $d = $r->validate([
            'file' => ['required', 'file', 'max:'.($max * 1024)],
            'audience' => ['required', 'in:me,public'],
        ]);
        if (! $this->ledger->ready()) {
            return response()->json(['state' => 'not_ready'], 503);
        }
        $file = $r->file('file');
        $text = (string) file_get_contents($file->getRealPath());
        $name = mb_substr(basename((string) $file->getClientOriginalName()), 0, 200) ?: 'outbox.json';
        $user = $r->user();
        $runId = $this->ledger->start((string) $user->getKey(), $this->importer->kind(), 'upload: '.$name, false);
        $ctx = new ImportContext($user, $this->importer->kind(), $runId, false, $this->ledger);
        $ctx->memo = ['audience' => $d['audience'], 'max_new' => max(1, (int) config('posts.import.posts_per_request', 500))];

        $problem = $this->importer->read($user, '', $name, $text, $ctx);
        if ($problem !== null) {
            $this->ledger->finish($runId, 'failed', $name.': '.$problem);

            return response()->json(['state' => 'bad_file'], 422);
        }
        $more = (bool) ($ctx->memo['more'] ?? false);
        $this->ledger->count($runId, ['files_seen' => 1, 'written' => $ctx->written, 'skipped' => $ctx->skipped, 'refused' => $ctx->refused]);
        $this->ledger->finish($runId, $more ? 'stopped' : 'done', $more ? __('The file holds more posts. Send the same file again to go on.') : null);

        return response()->json([
            'state' => 'ok', 'written' => $ctx->written, 'skipped' => $ctx->skipped, 'refused' => $ctx->refused,
            'left_out' => (int) ($ctx->memo['left_out'] ?? 0), 'more' => $more, 'problems' => $ctx->problems,
        ]);
    }
}
