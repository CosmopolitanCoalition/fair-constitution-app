<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Console\Command;

/**
 * W-1045: organizations:import-members reads a member list (CSV, the export of Paid Memberships
 * Pro included) and makes one offer of membership per line. Nobody becomes a member until they
 * accept. Lines are committed in groups; a second run of the same file makes no second offer.
 */
class OrgImportMembersCommand extends Command
{
    protected $signature = 'organizations:import-members {organization : id of the organization} {file : the CSV file} {--by= : id of the officer who imports}';

    protected $description = 'Import a member list from a CSV file as offers of membership (W-1045)';

    public function handle(OrgMemberLevels $levels): int
    {
        $by = User::query()->find((string) $this->option('by'));
        if ($by === null) {
            $this->error('Name the officer with --by=<user id>.');

            return self::FAILURE;
        }
        $start = microtime(true);
        try {
            $out = $levels->importCsv($by, (string) $this->argument('organization'), (string) $this->argument('file'),
                fn (int $n, string $what) => $this->line(sprintf('%d %s, spent %ds', $n, $what, (int) (microtime(true) - $start))));
        } catch (SiteRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line(json_encode($out, JSON_UNESCAPED_SLASHES));
        $this->line('Nobody is a member until they accept the offer.');

        return self::SUCCESS;
    }
}
