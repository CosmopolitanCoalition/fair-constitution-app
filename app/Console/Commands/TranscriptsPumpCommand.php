<?php

namespace App\Console\Commands;

use App\Services\Transcripts\MeetingTranscripts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0967. Each minute: queue again the pieces of meeting audio whose message was lost,
 * and close the transcripts whose meeting ended. Both are bounded batches. Nothing waiting means
 * two small queries.
 */
class TranscriptsPumpCommand extends Command
{
    protected $signature = 'transcripts:pump';

    protected $description = 'Queue again the waiting pieces of meeting audio and close the transcripts of ended meetings';

    public function handle(MeetingTranscripts $transcripts): int
    {
        if (! Schema::hasTable('meeting_transcripts')) {
            return self::SUCCESS;
        }
        $this->info('Pieces queued again: '.$transcripts->requeue());
        $this->info('Transcripts closed: '.$transcripts->closeEnded());

        return self::SUCCESS;
    }
}
