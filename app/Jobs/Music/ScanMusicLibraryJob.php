<?php

namespace App\Jobs\Music;

use App\Services\Music\MusicLibrary;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * W-0621 - reads the tags of one bounded chunk of a person's media folder, commits it, and
 * queues the next chunk while files remain. A worker that stops loses one chunk at most: the
 * place in the folder is kept in music_scans after every chunk.
 */
class ScanMusicLibraryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(public string $userId) {}

    public function handle(MusicLibrary $library): void
    {
        if ($library->scanChunk($this->userId, MusicLibrary::chunkSize())) {
            self::dispatch($this->userId);
        }
    }
}
