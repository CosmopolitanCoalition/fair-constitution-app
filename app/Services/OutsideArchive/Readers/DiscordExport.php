<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

/**
 * W-1114. The export "Request all of my data" of Discord.
 *
 * The folder messages holds one folder for each channel, with channel.json (its kind, its name and
 * its server) and messages.json or messages.csv (ID, Timestamp, Contents, Attachments). Discord puts
 * only the owner's own messages in it. A message of a server channel is a post there. A message of a
 * direct conversation is private. Attachments are named by their address, which Discord closes after
 * a time, so the address is kept as a link and no file is fetched.
 */
class DiscordExport extends ExportReader
{
    private ?ExportSource $source = null;

    /** @var array<string, array{private: bool, name: string}> */
    private array $channels = [];

    public function platform(): string
    {
        return 'discord';
    }

    public function prepare(ExportSource $source): void
    {
        $this->source = $source;
    }

    public function parts(ExportSource $source): array
    {
        $this->source = $source;

        return array_map(function (string $e) {
            return self::part($e, 'channel', [''], $this->channel($e)['private'] ? 'messages' : null, str_ends_with(strtolower($e), '.csv') ? 'csv' : 'json');
        }, $source->matching('#(^|/)c?\d{5,}/messages\.(json|csv)$#i'));
    }

    /**
     * The channel of a message file. A channel with no channel.json counts as private.
     *
     * @return array{private: bool, name: string}
     */
    private function channel(string $entry): array
    {
        $dir = dirname($entry);
        if (! isset($this->channels[$dir])) {
            $j = json_decode((string) $this->source?->text($dir.'/channel.json'), true);
            $server = self::text($j['guild']['name'] ?? null);
            $name = self::text($j['name'] ?? null);
            $this->channels[$dir] = [
                'private' => ! is_array($j) || ! isset($j['guild']) || in_array((string) ($j['type'] ?? ''), ['1', '3', 'DM', 'GROUP_DM'], true),
                'name' => mb_substr(trim($server.($server !== '' && $name !== '' ? ' / ' : '').$name), 0, 200),
            ];
        }

        return $this->channels[$dir];
    }

    public function read(array $part, array $item, ?string $key): array
    {
        $item = array_change_key_case($item);
        $id = self::text($item['id'] ?? null);
        if ($id === '') {
            return [];
        }
        $channel = $this->channel($part['entry']);
        $files = [];
        foreach (preg_split('/\s+/', self::text($item['attachments'] ?? null), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $address) {
            if (self::link($address) !== null) {
                $files[] = ['link' => $address];
            }
        }

        return [new ArchivedPost(
            basis: 'message'."\0".$id, at: self::date($item['timestamp'] ?? null), text: self::text($item['contents'] ?? null), kind: $channel['private'] ? 'message' : 'post',
            media: $files, outsideId: $id, place: $channel['name'] !== '' ? $channel['name'] : null,
        )];
    }
}
