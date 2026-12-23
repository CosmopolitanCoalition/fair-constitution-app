<?php

namespace App\Console\Commands;

use App\Services\Elections\PublishedCount;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * W-0760: recounts a race from the published count record, the file of the results page. It reads
 * that file alone: no database and no key. Anybody with a copy of this code can run it.
 *
 *   php artisan elections:recount count-record.json
 */
class ElectionsRecountCommand extends Command
{
    protected $signature = 'elections:recount {file : the published count record (JSON) from the results page}';

    protected $description = 'Recount a race from its published count record alone';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        $record = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($record)) {
            $this->error('This file cannot be read as a published count record.');

            return self::FAILURE;
        }
        try {
            $result = PublishedCount::recount($record);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $names = array_column($record['candidacies'] ?? [], 'name', 'id');
        $this->line("Ballots counted: {$result->totalValid}. Seats: {$result->seats}. Quota: {$result->quota}. Rounds: ".count($result->rounds).'.');
        foreach ($result->elected as $e) {
            $this->line("Elected in round {$e['round']}: ".($names[$e['candidacy_id']] ?? $e['candidacy_id']));
        }
        $this->line('Record hash of this recount: '.$result->recordHash());
        if (! hash_equals((string) ($record['result']['record_hash'] ?? ''), $result->recordHash())) {
            $this->error('The recount does not give the published result.');

            return self::FAILURE;
        }
        $this->info('The recount gives the published result.');

        return self::SUCCESS;
    }
}
