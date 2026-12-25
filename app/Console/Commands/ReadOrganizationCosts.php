<?php

namespace App\Console\Commands;

use App\Services\Organizations\Books\CostReader;
use App\Services\Organizations\Books\OpenBooks;
use Illuminate\Console\Command;

/** W-1120: reads the costs of the connected paid services into the open accounts of each organization. */
class ReadOrganizationCosts extends Command
{
    protected $signature = 'organizations:read-costs';

    protected $description = 'Read the costs of the connected paid services into the open accounts of each organization';

    public function handle(CostReader $reader, OpenBooks $books): int
    {
        $this->info($reader->daily($books).' organizations read.');

        return self::SUCCESS;
    }
}
