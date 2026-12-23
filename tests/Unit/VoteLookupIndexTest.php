<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * W-1024, found by the tour on the screen of a box with ten million votes: the guide "Propose a bill" looked a vote
 * up by its subject id alone. The index is on (votable_type, votable_id), so the box read the whole table (283 s).
 * Each lookup of a chamber vote by its subject names the kind of the subject too.
 */
class VoteLookupIndexTest extends TestCase
{
    public function test_a_vote_is_never_looked_up_by_its_subject_id_alone(): void
    {
        $bare = [];
        $seen = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if (! preg_match("/where(In)?\\('(\\w+\\.)?votable_id'/", $line)) {
                    continue;
                }
                $seen++;
                if (! str_contains(implode('', array_slice($lines, max(0, $i - 3), 7)), 'votable_type')) {
                    $bare[] = $file->getFilename().':'.($i + 1);
                }
            }
        }
        $this->assertGreaterThan(5, $seen);
        $this->assertSame([], $bare);
    }

    /** The same fault in the guide of a board election: organizations has no index on board_id. A board names its organization. */
    public function test_an_organization_is_never_looked_up_by_its_board_alone(): void
    {
        $bare = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if (preg_match("/organizations'\\)->where\\('board_id'|join\\('organizations as o', 'o\\.board_id'/", $line)
                    && ! preg_match("/boardable_id|where\\('o\\.id'/", implode('', array_slice($lines, $i, 5)))) {
                    $bare[] = $file->getFilename().':'.($i + 1);
                }
            }
        }
        $this->assertSame([], $bare);
    }
}
