<?php

namespace App\Services\Publishing;

/**
 * Lane post-queue (W-0642, W-0644). The one door to an outside platform for the queue of outside posts.
 *
 * A platform lane writes one class that implements this interface, usually by extending
 * RuleCheckedAdapter, and adds one line to config/outside_posts.php under "adapters":
 * the platform key and the class. The rule set of the platform lives under "platforms" in the same file.
 *
 * An adapter never decides who may send. PostSender calls send() only for a post that has its own
 * approval, after it checked the approval, the content and the rules again. An adapter never writes a
 * key, a token or an account name to a log line, to a failure sentence or to a logged address.
 */
interface PlatformAdapter
{
    /** The platform key, the same key as in config/outside_posts.php, for example "mastodon". */
    public function name(): string;

    /**
     * The kinds of file the platform takes: image, video, audio, document.
     *
     * @return list<string>
     */
    public function kinds(): array;

    /**
     * The rule set in force for this platform: the values of config/outside_posts.php with the node
     * operator's changes on top.
     *
     * @return array<string, mixed>
     */
    public function rules(): array;

    /**
     * Every problem that stops this post, each as one plain sentence. Empty when the post may go.
     *
     * @return list<string>
     */
    public function check(PostDraft $draft): array;

    /** Sends the post with the owner's credential. Returns the outside id, or a plain failure sentence. */
    public function send(PostDraft $draft, PostCredential $credential): PostResult;
}
