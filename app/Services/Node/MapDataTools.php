<?php

namespace App\Services\Node;

use App\Services\Flows\Box\BackupGuide;

/**
 * W-0779, W-0793 - the map data and the communities of Earth by voice or by typing: the state in
 * words (everyone), and the request or the stop of a download (the owner of the box, after the
 * approval card). The same calls as the card on the page Tools to add.
 */
final class MapDataTools
{
    public const TOOLS = ['mbd_status', 'mbd_get', 'mbd_stop'];

    public function __construct(private readonly MapFilesKeeper $keeper, private readonly BaselineFetch $fetch) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId): array
    {
        if ($toolId === 'mbd_status') {
            return ['text' => $this->keeper->words(), 'data' => []];
        }
        $owner = BackupGuide::owns($userId);
        if ($toolId === 'mbd_stop') {
            if (! $owner) {
                return ['text' => (string) MapFilesKeeper::refusal('not_operator'), 'data' => []];
            }
            $ran = $this->fetch->running() !== null;
            $this->fetch->stop(null);

            return ['text' => $ran ? __('The download has stopped. The part that is here stays.') : __('No download of the map data runs now.'), 'data' => []];
        }
        $why = $this->keeper->ask($owner);

        return ['text' => $why === null ? __('This box looks for a box that has the files, and downloads them in the background. You can go on.') : (string) MapFilesKeeper::refusal($why), 'data' => []];
    }
}
