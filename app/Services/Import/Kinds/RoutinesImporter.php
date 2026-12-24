<?php

namespace App\Services\Import\Kinds;

use App\Models\User;
use App\Services\Import\FileImporter;
use App\Services\Import\ImportContext;
use App\Services\Import\LocalSource;
use App\Services\Routines\Pack\PackImporter;
use Illuminate\Support\Facades\Schema;

/**
 * Lane import-tools (W-0665). Routine files (feature packages, .json) through the routine pack
 * importer (App\Services\Routines\Pack\PackImporter). Each file is read whole by that importer:
 * its flows become routines of the person, switched off, with every personal value as a
 * placeholder to fill. The importer's own checks and report apply. Nothing in the file runs.
 */
class RoutinesImporter implements FileImporter
{
    public function __construct(private readonly PackImporter $packs) {}

    public function kind(): string
    {
        return 'routines';
    }

    public function endings(): array
    {
        return ['json'];
    }

    public function maxBytes(): int
    {
        return PackImporter::MAX_FILE_BYTES;
    }

    public function read(User $user, string $root, string $rel, string $text, ImportContext $ctx): ?string
    {
        if (! Schema::hasTable('routines')) {
            return __('this box has no routines yet. Run: php artisan migrate');
        }
        // The outer shape is checked first, so a dry run says when a file is not a routine file.
        $shape = PackImporter::parse($text);
        if (is_string($shape)) {
            return lcfirst($shape);
        }
        $ctx->item(LocalSource::key($rel, $text), $rel, function () use ($user, $text, $rel, $ctx) {
            $report = $this->packs->import((string) $user->getKey(), $text);
            if (is_string($report)) {
                return $report;
            }
            foreach ($report['flows'] as $flow) {
                if (($flow['problem'] ?? null) !== null) {
                    $ctx->problem($rel.': '.($flow['name'] ?? 'a flow').': '.$flow['problem']);
                }
            }
            if ($report['made'] === 0) {
                return __('No flow of the file could be brought in.');
            }
            $first = collect($report['flows'])->firstWhere('routine_id', '!=', null);

            return ['id' => $first['routine_id'] ?? null];
        });

        return null;
    }
}
