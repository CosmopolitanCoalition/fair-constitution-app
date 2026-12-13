<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Pins the order of the documents folder (operator ruling of 2026-12-13).
 * docs/README.md is the one entry point. An old document lives in
 * docs/archive/<year-month>/ and starts with a line that says it is history.
 * docs/plans holds only the rubric tools and the lesson source files that code reads.
 * This test reads files only. It needs no database.
 */
class DocumentsInOrderTest extends TestCase
{
    /** Returns the repository root as a path with forward slashes. */
    private function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 2));
    }

    /**
     * Lists every markdown file under a folder, as paths relative to the repository root.
     *
     * @return list<string>
     */
    private function markdownUnder(string $folder): array
    {
        $base = $this->root() . '/' . $folder;
        if (! is_dir($base)) {
            return [];
        }
        $found = [];
        $walker = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($walker as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with(strtolower($path), '.md')) {
                $found[] = substr($path, strlen($this->root()) + 1);
            }
        }
        sort($found);

        return $found;
    }

    public function test_the_entry_point_exists_and_names_the_current_documents(): void
    {
        $path = $this->root() . '/docs/README.md';
        $this->assertFileExists($path);
        $text = (string) file_get_contents($path);
        foreach ([
            'architecture/NODE_PARADIGM.md',
            'architecture/PACKAGES_AND_CREDENTIALS.md',
            'plans/ui/tools/work.json',
            'Archive, in date order',
        ] as $needle) {
            $this->assertStringContainsString($needle, $text, "docs/README.md must name $needle");
        }
    }

    public function test_every_archived_document_says_it_is_history_and_sits_in_a_month_folder(): void
    {
        $files = $this->markdownUnder('docs/archive');
        $this->assertNotEmpty($files, 'The archive holds the old planning documents.');
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression(
                '#^docs/archive/\d{4}-\d{2}/#',
                $file,
                "$file must sit in a year-month folder"
            );
            $handle = fopen($this->root() . '/' . $file, 'r');
            $first = (string) fgets($handle);
            fclose($handle);
            $this->assertStringStartsWith('> **History.**', $first, "$file must start with the history line");
            $this->assertStringContainsString('docs/README.md', $first, "$file must point to the index");
        }
    }

    public function test_the_plans_folder_holds_only_the_work_list_and_the_lesson_sources(): void
    {
        foreach ($this->markdownUnder('docs/plans') as $file) {
            $allowed = str_starts_with($file, 'docs/plans/ui/tools/')
                || preg_match('#^docs/plans/education/K2_(CONTENT_[^/]*|ACHIEVEMENT_LIBRARY|ACHIEVEMENT_WIRING)\.md$#', $file) === 1;
            $this->assertTrue($allowed, "$file is a planning document. Move it to docs/archive/<year-month>/.");
        }
    }

    public function test_the_index_lists_every_archived_document(): void
    {
        $text = (string) file_get_contents($this->root() . '/docs/README.md');
        foreach ($this->markdownUnder('docs/archive') as $file) {
            $link = substr($file, strlen('docs/'));
            $this->assertStringContainsString('(' . $link . ')', $text, "docs/README.md must list $file");
        }
    }
}
