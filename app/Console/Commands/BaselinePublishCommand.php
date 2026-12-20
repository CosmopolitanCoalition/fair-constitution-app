<?php

namespace App\Console\Commands;

use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineBundle;
use Illuminate\Console\Command;

/**
 * W-0779 - `php artisan baseline:publish` publishes the community data of this box as a bundle.
 * It checks every file of the served baseline folder against the manifest, measures the bytes on
 * disk and writes BUNDLE.json beside them. The person then copies the folder to a web host that
 * answers byte ranges, and sets that address as CGA_BASELINE_BUNDLE_URL on the fresh boxes.
 * Nothing leaves this box here.
 */
class BaselinePublishCommand extends Command
{
    protected $signature = 'baseline:publish';

    protected $description = 'Check and measure the community data files of this box and write BUNDLE.json for a published bundle';

    public function handle(BaselineBundle $bundle): int
    {
        $result = $bundle->publish();
        if (! $result['ok']) {
            $this->error(match ($result['reason']) {
                'no_baseline' => __('This box holds no complete community data files. Export them first (scripts/baseline/export_baseline.sh).'),
                'no_spec' => __('The folder of the community data has no spec file.'),
                'size' => __('A file has another size than its manifest line: :file', ['file' => (string) $result['file']]),
                'checksum' => __('A file has another sha256 than its manifest line: :file', ['file' => (string) $result['file']]),
                default => __('The bundle was not written.'),
            });

            return self::FAILURE;
        }
        $b = $result['bundle'];
        $this->line(__('Bundle written: :files files, :bytes bytes (:gb GB), manifest sha256 :sha.', [
            'files' => $b['files'], 'bytes' => $b['bytes'], 'gb' => number_format($b['bytes'] / 1073741824, 2), 'sha' => $b['manifest_sha256'],
        ]));
        $this->line(__('Copy the folder :dir to a web host that answers byte ranges. Set its address as CGA_BASELINE_BUNDLE_URL on the boxes that download it.', [
            'dir' => BaselineFiles::outDir(),
        ]));

        return self::SUCCESS;
    }
}
