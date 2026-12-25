<?php

namespace App\Console\Commands;

use App\Services\Assistant\Sessions\AssistantBook;
use Illuminate\Console\Command;

/**
 * W-1113 - deletes the throwaway assistants that nobody used for seven days, with their
 * conversations. The scheduler runs it once a day. A kept assistant is never touched.
 */
class AssistantThrowawaySweepCommand extends Command
{
    protected $signature = 'assistant:throwaway-sweep';

    protected $description = 'Delete throwaway assistants with no use for seven days.';

    public function handle(AssistantBook $book): int
    {
        $this->line('Throwaway assistants deleted: '.$book->sweep());

        return self::SUCCESS;
    }
}
