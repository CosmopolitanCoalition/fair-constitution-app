<?php

namespace App\Services\Feed;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The community door on this box. A community post is filed as form F-SOC-001 through the
 * constitutional engine, the same filing the public square page makes. The engine applies its own
 * checks, writes the audit record, and puts the post in the community's public square.
 *
 * A community that is not on this box is refused. Posting to a community that another box hosts
 * needs the copy of data between boxes, which is not part of this class.
 */
class SquareGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        $known = false;
        try {
            $known = Schema::hasTable('jurisdictions')
                && DB::table('jurisdictions')->where('id', $communityId)->whereNull('deleted_at')->exists();
        } catch (\Throwable) {
            $known = false;
        }
        if (! $known) {
            throw new ConstitutionalViolation(__('This community is not on this box.'), 'Art. I');
        }

        $payload = [
            'jurisdiction_id' => $communityId,
            'space_type' => 'public_square',
            'body' => $body,
        ];
        if ($threadId !== null) {
            $payload['thread_id'] = $threadId;
        } else {
            // A new thread needs a title. The first line of the post is the title.
            $first = trim((string) strtok($body, "\n"));
            $payload['title'] = mb_substr($first !== '' ? $first : $body, 0, 120);
        }

        $recorded = app(ConstitutionalEngine::class)->file('F-SOC-001', $actor, $payload)->recorded;

        return [
            'thread_id' => isset($recorded['thread_id']) ? (string) $recorded['thread_id'] : null,
            'post_id' => isset($recorded['post_id']) ? (string) $recorded['post_id'] : null,
            'author_display' => isset($recorded['author_display']) ? (string) $recorded['author_display'] : null,
        ];
    }
}
