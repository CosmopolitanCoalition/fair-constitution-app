<?php

namespace App\Services\Messages;

use App\Models\User;

/**
 * Another channel that has threads to show in the one list of conversations, for example email
 * or phone texts. A channel binds its class under the container tag "messages.thread_sources".
 * The list shows these rows. Opening one goes to the channel's own page.
 */
interface ThreadSource
{
    /**
     * The newest threads of this person on the channel.
     *
     * @return list<array{key: string, channel: string, title: string, preview: ?string, at_ms: int, unread: int, href: string}>
     */
    public function threads(User $for, int $limit): array;
}
