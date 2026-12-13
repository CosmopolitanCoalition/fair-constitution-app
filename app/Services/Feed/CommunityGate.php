<?php

namespace App\Services\Feed;

use App\Models\User;

/**
 * The door a post passes when its audience is a community. A community post is public speech in
 * that community, so it is filed the same way as any post in the public square.
 *
 * SquareGate is the door on this box. A post to any other audience never calls this.
 */
interface CommunityGate
{
    /**
     * Files the post in the community's public square. $threadId is set for a reply.
     * Throws App\Domain\Engine\ConstitutionalViolation when the filing is refused.
     *
     * @return array{thread_id: ?string, post_id: ?string, author_display: ?string}
     */
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array;
}
