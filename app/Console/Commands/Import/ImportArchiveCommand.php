<?php

namespace App\Console\Commands\Import;

use App\Models\User;
use App\Services\Import\LocalSource;
use App\Services\OutsideArchive\ArchiveFiles;
use App\Services\OutsideArchive\ArchiveReader;
use App\Services\OutsideArchive\ArchiveText;
use App\Services\OutsideArchive\ExportReaders;
use App\Services\OutsideArchive\ExportRefused;
use App\Services\OutsideArchive\OutsideArchive;
use App\Support\ReaderLanguage;
use App\Support\RealPeople;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1114. import:archive: own posts, pictures and videos from the export file of another platform.
 *
 *   php artisan import:archive person@example.test /path/on/this/box/export.zip --dry-run
 *   php artisan import:archive person@example.test /path/on/this/box/export.zip
 *
 * The source is the zip the platform gave, or the folder it was unpacked to. It is only read, never
 * changed or removed. Private messages and texts of other people come in only with --messages and
 * --others. Only the owner reads what comes in. Makes no network call. The same line goes on after a
 * stop, and a second run writes nothing new.
 */
class ImportArchiveCommand extends Command
{
    protected $signature = 'import:archive
        {email : The email address of the person the import is for}
        {source : The export file or its unpacked folder, on this box}
        {--platform= : facebook, instagram, tiktok, youtube, linkedin, x or discord (without it, the files show it)}
        {--organization= : The id of an organization the person publishes for, when the posts are its own}
        {--messages : Bring private messages in too}
        {--others : Bring in what other people wrote too}
        {--dry-run : Count what would come in and write nothing}';

    protected $description = 'Bring a person\'s own posts, pictures and videos in from the export file of another platform.';

    public function handle(OutsideArchive $archive, ArchiveReader $reader): int
    {
        $row = RealPeople::byEmail((string) $this->argument('email'));
        $user = $row !== null ? User::query()->find($row->id) : null;
        if ($user === null) {
            return $this->refuse(__('No account on this node has that email address.'));
        }
        $platform = $this->option('platform') ?: null;
        if ($platform !== null && ! in_array($platform, ExportReaders::platforms(), true)) {
            return $this->refuse(__('That platform is not known. Choose one of: :platforms.', ['platforms' => ReaderLanguage::list(ExportReaders::platforms())]));
        }
        if (! $archive->ready()) {
            return $this->refuse(__('This box needs a database update before it can import. Run: php artisan migrate'));
        }
        $who = $archive->managed($user, $this->option('organization') ?: 'me');
        if ($who === null) {
            return $this->refuse(__('This person does not publish for that organization.'));
        }
        $checked = LocalSource::check((string) $this->argument('source'));
        if (! $checked['ok']) {
            return $this->refuse($checked['error']);
        }
        $path = $checked['path'];
        $messages = (bool) $this->option('messages');
        $others = (bool) $this->option('others');

        if ($this->option('dry-run')) {
            try {
                $counts = $reader->look($path, $platform, $who[1], $messages, $others);
            } catch (ExportRefused $e) {
                return $this->refuse((string) ArchiveText::reason($e->getMessage()));
            }
            $this->line(__('Platform: :platform.', ['platform' => $counts['platform']]));
            $this->say($counts);
            $this->info(__('Dry run: nothing was written.'));

            return self::SUCCESS;
        }

        $id = $this->rowFor($user, $who, $path, $platform, $messages, $others);
        $began = microtime(true);
        do {
            $state = $reader->work($id, 3600.0, function (array $counts) use ($began): void {
                $this->say($counts, microtime(true) - $began);
            });
        } while ($state === 'reading');
        $end = DB::table(ArchiveFiles::TABLE)->where('id', $id)->first();
        foreach (json_decode((string) $end->problems, true) ?: [] as [$code, $where]) {
            $this->warn('  '.ArchiveText::problem($code, $where));
        }
        if ($state !== 'done') {
            return $this->refuse($state === 'busy' ? __('Another run reads this export now.') : (string) (ArchiveText::reason($end->reason) ?? __('The read was cancelled.')));
        }
        $this->say(json_decode((string) $end->counts, true) ?: []);
        $this->info(__('Done. Only the owner reads the posts.'));

        return self::SUCCESS;
    }

    /** The row of this source: the one of a run that stopped, or a new one. A source that changed since starts from its first post. */
    private function rowFor(User $user, array $who, string $path, ?string $platform, bool $messages, bool $others): string
    {
        $bytes = is_file($path) ? (int) filesize($path) : 0;
        $old = DB::table(ArchiveFiles::TABLE)->where('owner_type', $who[0])->where('owner_id', $who[1])->where('origin', 'box')->where('path', $path)
            ->whereIn('state', ArchiveFiles::OPEN)->orderByDesc('created_at')->first();
        $choices = ['include_messages' => $messages, 'include_others' => $others, 'total_bytes' => $bytes, 'received_bytes' => $bytes, 'updated_at' => now()]
            + ($platform !== null ? ['platform' => $platform] : []);
        if ($old !== null) {
            $same = is_file($path) && (int) $old->total_bytes === $bytes && (int) filemtime($path) < strtotime((string) $old->created_at)
                && (bool) $old->include_messages === $messages && (bool) $old->include_others === $others && ($platform === null || $platform === $old->platform);
            DB::table(ArchiveFiles::TABLE)->where('id', $old->id)->whereIn('state', ['waiting', 'stopped', 'failed', 'reading'])
                ->update($choices + ['state' => 'waiting', 'reason' => null, 'lease_until' => null] + ($same ? [] : ['resume' => null, 'counts' => null, 'problems' => null]));

            return (string) $old->id;
        }
        $id = (string) Str::uuid();
        DB::table(ArchiveFiles::TABLE)->insert($choices + [
            'id' => $id, 'owner_type' => $who[0], 'owner_id' => $who[1], 'created_by' => (string) $user->getKey(), 'origin' => 'box', 'name' => mb_substr(basename($path), 0, 250),
            'path' => $path, 'state' => 'waiting', 'created_at' => now(),
        ]);

        return $id;
    }

    /** One line with the counts so far, and the time. */
    private function say(array $counts, ?float $seconds = null): void
    {
        $counts += ArchiveReader::COUNTS;
        $this->line(__('Posts new :new, in before :known, refused :refused. Files new :files, not in this export :missing. Left out: :messages messages, :message_files message files, :others texts of other people.', [
            'new' => $counts['new'], 'known' => $counts['known'], 'refused' => $counts['refused'], 'files' => $counts['files_new'], 'missing' => $counts['files_missing'],
            'messages' => $counts['messages_left'], 'message_files' => $counts['message_files'], 'others' => $counts['others_left'],
        ]).($seconds !== null ? ' '.sprintf('%.1f s', $seconds) : ''));
    }

    private function refuse(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
