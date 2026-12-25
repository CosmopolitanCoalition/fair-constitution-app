<?php

namespace App\Console\Commands;

use App\Models\MatrixIdentity;
use App\Services\Matrix\Bridges\BridgeIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * W-1118 - reads the bridged chats again from the chat server: after a backup was put back, or after the box
 * was off for long. The queue does the reading. A message that is here already is not stored again.
 */
class MatrixReadBridgesCommand extends Command
{
    protected $signature = 'matrix:read-bridges {--person= : the id of one person; without it, every person who has a bridged chat here}';

    protected $description = 'Read the bridged chats (WhatsApp, Signal, Telegram, Discord) again from the chat server';

    public function handle(BridgeIntake $intake): int
    {
        if (! $intake->ready()) {
            $this->error('This box needs its database update first.');

            return self::FAILURE;
        }
        $person = $this->option('person');
        $people = MatrixIdentity::query()->when($person !== null, fn ($q) => $q->where('user_id', $person),
            fn ($q) => $q->whereIn('user_id', DB::table('bridge_chats')->select('user_id')));
        $rooms = 0;
        $people->chunkById(100, function ($some) use ($intake, &$rooms) {
            foreach ($some as $one) {
                try {
                    $rooms += $intake->readAll((string) $one->matrix_user_id);
                } catch (\Throwable $e) {
                    report($e);
                    $this->warn('The chat server did not answer for one person. Run this again when it runs.');
                }
            }
        });
        $this->info("The queue reads {$rooms} rooms.");

        return self::SUCCESS;
    }
}
