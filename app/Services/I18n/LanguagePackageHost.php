<?php

namespace App\Services\I18n;

use Symfony\Component\Process\ExecutableFinder;

/**
 * W-0446 (lane language-pack). What this box has for the language package
 * tools, for the card on the translations board.
 *
 * The queued jobs never need Python: LanguagePackageCatalog is the PHP reader
 * and writer of the package tree. The desk tools scripts/i18n/export_master.py
 * and import_translated.py read and write the same tree, and they need a
 * python3 on the PATH. This class only looks for that program on the PATH.
 * It runs nothing.
 */
class LanguagePackageHost
{
    /** @var bool|null  the answer, kept for the life of this object */
    private ?bool $python = null;

    public function __construct(private readonly ?ExecutableFinder $finder = null)
    {
    }

    /** True when a python3 program is on the PATH of this box. */
    public function pythonAvailable(): bool
    {
        if ($this->python === null) {
            $finder = $this->finder ?? new ExecutableFinder();
            $this->python = $finder->find('python3') !== null;
        }

        return $this->python;
    }

    /**
     * The card's line about the tools.
     *
     * @return array{python:bool}
     */
    public function status(): array
    {
        return ['python' => $this->pythonAvailable()];
    }
}
