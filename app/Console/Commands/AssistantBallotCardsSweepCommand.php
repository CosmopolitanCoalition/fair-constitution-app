<?php

namespace App\Console\Commands;

use App\Services\Assistant\BallotSeal;
use Illuminate\Console\Command;

/**
 * W-0602 - destroys the sealed choices of every ballot card that is past its time or already
 * decided. The scheduler runs it each minute. It touches only approval rows that still carry a
 * seal, which is a handful on any node.
 */
class AssistantBallotCardsSweepCommand extends Command
{
    protected $signature = 'assistant:ballot-cards-sweep';

    protected $description = 'Destroy the sealed choices of ballot cards that are past their time or decided.';

    public function handle(): int
    {
        $this->line('Seals destroyed: '.BallotSeal::sweep());

        return self::SUCCESS;
    }
}
