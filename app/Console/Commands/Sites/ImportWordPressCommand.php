<?php

namespace App\Console\Commands\Sites;

use App\Models\User;
use App\Services\Sites\Import\WordPressImport;
use App\Services\Sites\SiteRefused;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * W-1034: sites:import-wordpress brings a WordPress export and its media folder into a draft site.
 *
 *   php artisan sites:import-wordpress export.xml --media=wp-content/uploads --by=owner@example.org
 *   php artisan sites:import-wordpress export.xml --media=uploads --by=<user id> --owner-type=organization --owner-id=<org id>
 *
 * One line per item with the count, the time spent and the time left. A stopped run goes on from
 * the next item when the same command runs again with the same file. Nothing is published.
 */
class ImportWordPressCommand extends Command
{
    protected $signature = 'sites:import-wordpress
        {file : the WordPress export file (Tools > Export, all content)}
        {--media= : the media folder (wp-content/uploads)}
        {--by= : the person who imports: an email address or a user id}
        {--owner-type=user : user, household, organization or community}
        {--owner-id= : the owner of the site; the person when left out}
        {--slug= : the name of a new site in its address}
        {--report= : write the report as JSON to this file}';

    protected $description = 'Bring a WordPress export and its media folder into a draft node site (W-1034)';

    public function handle(WordPressImport $import): int
    {
        $by = $this->person((string) $this->option('by'));
        if ($by === null) {
            $this->error('Name the person who imports with --by (an email address or a user id).');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        $ownerType = (string) $this->option('owner-type');
        $ownerId = strtolower((string) ($this->option('owner-id') ?: $by->getKey()));
        $start = microtime(true);
        try {
            $id = $import->start($by, $ownerType, $ownerId, $file, basename($file));
            $this->line('import '.$id);
            $report = $import->run($id, $by, $file, $this->option('media') ?: null, $this->option('slug') ?: null,
                function (int $done, int $total, string $what) use ($start) {
                    $spent = microtime(true) - $start;
                    $left = $done > 0 ? $spent / $done * max(0, $total - $done) : 0;
                    $this->line(sprintf('%d/%d  %s  spent %ds  left about %ds', $done, $total, mb_substr($what, 0, 80), (int) $spent, (int) $left));
                });
        } catch (SiteRefused|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $pages = count(array_filter($report['items'], fn ($i) => $i['as'] === 'page'));
        $articles = count(array_filter($report['items'], fn ($i) => $i['as'] === 'article'));
        $this->line(sprintf('done: %d pages, %d article drafts, %d pictures, %d pictures not mapped. Nothing is published.',
            $pages, $articles, count($report['media']), count($report['media_not_mapped'])));
        foreach ($report['items'] as $i) {
            $this->line(sprintf('  %s "%s" -> %s %s  mapped: %s  not mapped: %s', $i['type'], $i['title'], $i['as'], (string) $i['new'],
                json_encode($i['mapped']), $i['not_mapped'] === [] ? 'nothing' : implode('; ', $i['not_mapped'])));
        }
        if ($this->option('report')) {
            file_put_contents((string) $this->option('report'), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }

    private function person(string $who): ?User
    {
        if ($who === '') {
            return null;
        }

        return Str::isUuid($who) ? User::query()->find(strtolower($who)) : User::query()->where('email', $who)->first();
    }
}
