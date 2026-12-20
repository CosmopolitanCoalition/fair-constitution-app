<?php

namespace App\Console\Commands\Sites;

use App\Models\User;
use App\Services\Sites\Import\LifterLmsImport;
use App\Services\Sites\SiteRefused;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * W-1047: sites:import-lifterlms brings a LifterLMS course export (JSON) and its media folder in
 * as a draft learning track.
 *
 *   php artisan sites:import-lifterlms course.json --media=wp-content/uploads --by=owner@example.org
 *
 * One line per lesson with the count, the time spent and the time left. A stopped run goes on
 * from the next lesson when the same command runs again with the same file. Nothing is published.
 */
class ImportLifterLmsCommand extends Command
{
    protected $signature = 'sites:import-lifterlms
        {file : the LifterLMS course export (JSON)}
        {--media= : the media folder (wp-content/uploads)}
        {--by= : the person who imports: an email address or a user id}
        {--owner-type=user : user, household, organization or community}
        {--owner-id= : the owner of the track; the person when left out}
        {--report= : write the report as JSON to this file}';

    protected $description = 'Bring a LifterLMS course export in as a draft learning track (W-1047)';

    public function handle(LifterLmsImport $import): int
    {
        $who = (string) $this->option('by');
        $by = $who === '' ? null : (Str::isUuid($who) ? User::query()->find(strtolower($who)) : User::query()->where('email', $who)->first());
        if ($by === null) {
            $this->error('Name the person who imports with --by (an email address or a user id).');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        $start = microtime(true);
        try {
            $id = $import->start($by, (string) $this->option('owner-type'), strtolower((string) ($this->option('owner-id') ?: $by->getKey())), $file, basename($file));
            $this->line('import '.$id);
            $report = $import->run($id, $by, $file, $this->option('media') ?: null, function (int $done, int $total, string $what) use ($start) {
                $spent = microtime(true) - $start;
                $left = $done > 0 ? $spent / $done * max(0, $total - $done) : 0;
                $this->line(sprintf('%d/%d  %s  spent %ds  left about %ds', $done, $total, mb_substr($what, 0, 80), (int) $spent, (int) $left));
            });
        } catch (SiteRefused|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($report['items'] as $i) {
            $this->line(sprintf('  %s "%s" -> %s  mapped: %s  not mapped: %s', $i['type'], $i['title'], (string) $i['new'],
                json_encode($i['mapped']), $i['not_mapped'] === [] ? 'nothing' : implode('; ', $i['not_mapped'])));
        }
        foreach ($report['media_not_mapped'] as $m) {
            $this->line(sprintf('  picture "%s" not mapped: %s', $m['name'], $m['why']));
        }
        $this->line('Done. The track is a draft. Nothing is published.');
        if ($this->option('report')) {
            file_put_contents((string) $this->option('report'), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
