<?php

namespace App\Console\Commands;

use App\Services\OpenSocial\SocialSender;
use Illuminate\Console\Command;

/**
 * W-1114. open-social:send brings new, changed and deleted public posts to the servers of outside followers,
 * for a bounded time. The scheduler runs it each minute while something is due. --sweep is the daily tidy.
 */
class OpenSocialSendCommand extends Command
{
    protected $signature = 'open-social:send {--sweep : Remove what is no longer needed}';

    protected $description = 'Bring the public posts of the open profiles to the servers of their followers.';

    public function handle(SocialSender $sender): int
    {
        $seconds = max(1, (int) config('open_social.run_seconds', 50));
        if ($this->option('sweep')) {
            $this->info('Rows removed: '.$sender->sweep($seconds));

            return self::SUCCESS;
        }
        $n = $sender->run($seconds);
        $this->info("Posts looked at: {$n['posts']}. Followers: {$n['spread']}. Delivered: {$n['sent']}. Not taken: {$n['failed']}.");

        return self::SUCCESS;
    }
}
