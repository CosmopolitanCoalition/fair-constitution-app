<?php

namespace App\Console\Commands;

use App\Services\Judiciary\FilingAttachments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0936. Each hour: remove from the disk the files of docket attachments that left with
 * a demo session, and the waiting files no filing took. A bounded batch. Nothing to remove means
 * one small query and one short folder read.
 */
class CasesPurgeAttachmentsCommand extends Command
{
    protected $signature = 'cases:purge-attachments {--limit=200 : The most files of one run}';

    protected $description = 'Remove the files of docket attachments that left with a demo session';

    public function handle(FilingAttachments $attachments): int
    {
        if (! Schema::hasTable('case_filing_attachments')) {
            return self::SUCCESS;
        }
        $done = $attachments->purge(max(1, (int) $this->option('limit')));
        $this->info('Files removed: '.$done['files'].'. Waiting files removed: '.$done['held'].'.');

        return self::SUCCESS;
    }
}
