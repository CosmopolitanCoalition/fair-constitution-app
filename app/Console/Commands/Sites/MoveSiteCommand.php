<?php

namespace App\Console\Commands\Sites;

use App\Models\User;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1037: moves a site between two boxes from the command line, for a site too large for a browser.
 *
 *   php artisan sites:move out --site=garden-club --by=owner@example.org --file=/backup/garden.tar
 *   php artisan sites:move in --file=/backup/garden.tar --by=owner@example.org --owner-type=organization --owner-id=<org id>
 *   php artisan sites:move clean      removes the files whose days are over (the schedule runs it)
 *
 * One line per item with the count, the time spent and the time left. A stopped run goes on when the
 * same command runs again with --move=<id>. The file holds no key and no password.
 */
class MoveSiteCommand extends Command
{
    protected $signature = 'sites:move
        {action : out, in or clean}
        {--site= : the site to pack: its name in the address or its id}
        {--file= : the file to write (out) or to read (in)}
        {--by= : the person who moves it: an email address or a user id}
        {--owner-type=user : in: user, household, organization or community}
        {--owner-id= : in: the owner of the site; the person when left out}
        {--with-entries : out: take the answers people sent with the forms}
        {--move= : go on with this move}';

    protected $description = 'Move a site from one box to another in one file (W-1037)';

    public function handle(SiteMoves $moves, Sites $sites): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'clean') {
            $this->line('files removed: '.$moves->clean());

            return self::SUCCESS;
        }
        $who = (string) $this->option('by');
        $by = Str::isUuid($who) ? User::query()->find(strtolower($who)) : ($who === '' ? null : User::query()->where('email', $who)->first());
        $file = (string) $this->option('file');
        if ($by === null || $file === '' || ! in_array($action, ['out', 'in'], true)) {
            $this->error('Name the action (out or in), the person with --by and the file with --file.');

            return self::FAILURE;
        }
        // The work runs here and not on the queue.
        config(['queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null']]);
        try {
            $id = (string) $this->option('move');
            if ($id === '' && $action === 'out') {
                $name = (string) $this->option('site');
                $site = $sites->site($by, Str::isUuid($name) ? $name : (string) DB::table('sites')->where('slug', strtolower($name))->value('id'));
                $id = $moves->startOut($by, $site, (bool) $this->option('with-entries'));
            } elseif ($id === '') {
                if (! is_file($file)) {
                    $this->error('That file was not found.');

                    return self::FAILURE;
                }
                $id = $moves->startIn($by, (string) $this->option('owner-type'), strtolower((string) ($this->option('owner-id') ?: $by->getKey())), (int) filesize($file));
                if ($moves->piece($by, $id, 0, $file) !== (int) filesize($file)) {
                    $this->error('The file could not be copied.');

                    return self::FAILURE;
                }
            }
            $this->line('move '.$id);
            $moves->run($by, $id);
            $start = microtime(true);
            $first = null;
            $moves->work($id, null, function (int $done, int $total) use ($start, &$first) {
                $first ??= $done - 1;
                $spent = microtime(true) - $start;
                $this->line(sprintf('%d/%d  spent %ds  left about %ds', $done, $total, (int) $spent, (int) ($spent / max(1, $done - $first) * max(0, $total - $done))));
            });
            $view = $moves->view($by, $id);
        } catch (SiteRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($view['state'] !== 'done') {
            $this->error($view['message'] !== '' ? $view['message'] : 'Another run works on this move now.');
            $this->line('Go on with --move='.$id);

            return self::FAILURE;
        }
        if ($action === 'out' && ! copy(SiteMoves::path($id), $file)) {
            $this->error('The file could not be written.');

            return self::FAILURE;
        }
        $this->line('done: '.json_encode($view['report']['counts'] ?? []));
        foreach ($view['report']['left']['keys'] ?? [] as $k) {
            $this->line('  connect again on the new box: '.trim($k['code'].' '.$k['name']));
        }
        foreach (['files_left', 'pages_left', 'hosts_left'] as $list) {
            foreach ($view['report'][$list] ?? [] as $l) {
                $this->line('  left out: '.implode(' | ', array_filter($l)));
            }
        }

        return self::SUCCESS;
    }
}
