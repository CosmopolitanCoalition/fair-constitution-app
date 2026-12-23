<?php

namespace Tests\Feature;

use App\Services\Backup\BackupStore;
use App\Services\Media\FolderCopy;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1054: the copy of a whole media folder in pieces, between two test folders. A small program
 * stands in for rsync: it writes down its arguments and copies the files of the list it is given.
 */
class FolderCopyTest extends TestCase
{
    private string $tmp;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/fcp-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp.'/old/2024/07 summer', 0700, true);
        mkdir($this->tmp.'/bin');
        for ($i = 1; $i <= 12; $i++) {
            file_put_contents($this->tmp."/old/2024/picture-$i.jpg", random_bytes(1000 * $i));
        }
        file_put_contents($this->tmp.'/old/film.mp4', random_bytes(60000));
        file_put_contents($this->tmp."/old/2024/07 summer/été \"one\".txt", 'a name with spaces and marks');
        file_put_contents($this->tmp.'/old/empty', '');
        file_put_contents($this->tmp.'/bin/rsync', <<<SH
            #!/bin/bash
            echo "\$*" >> $this->tmp/calls
            for a; do src=\$dst; dst=\$a; case "\$a" in --files-from=*) list=\${a#*=};; esac; done
            if [ -f $this->tmp/stop-after ] && [ "\$(wc -l < $this->tmp/calls)" -gt "\$(cat $this->tmp/stop-after)" ]; then echo "the line broke" >&2; exit 12; fi
            while IFS= read -r -d '' f; do mkdir -p "\$dst\$(dirname "\$f")"; cp -p "\$src\$f" "\$dst\$f"; done < "\$list"
            SH);
        chmod($this->tmp.'/bin/rsync', 0755);
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->tmp.'/bin:'.$this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        (new BackupStore)->remove($this->tmp);
        parent::tearDown();
    }

    /** @return array<string, string> path => hash of every file in a folder */
    private function hashes(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[substr($f->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $f->getPathname()).' '.$f->getMTime();
        }
        ksort($out);

        return $out;
    }

    private function run1(array $options = [], ?callable $progress = null): array
    {
        return app(FolderCopy::class)->run($this->tmp.'/old', $this->tmp.'/new', $options + ['state' => $this->tmp.'/state', 'lanes' => 1, 'piece_bytes' => 20000], $progress);
    }

    public function test_the_folder_arrives_in_pieces_with_a_progress_line_and_equal_counts_and_the_source_is_not_changed(): void
    {
        $before = $this->hashes($this->tmp.'/old');
        $lines = [];
        $r = $this->run1(['lanes' => 3], function (string $line) use (&$lines) {
            $lines[] = $line;
        });
        $this->assertTrue($r['ok'], implode("\n", $lines));
        $this->assertSame($before, $this->hashes($this->tmp.'/new'));
        $this->assertSame($before, $this->hashes($this->tmp.'/old'));
        $this->assertSame(['files' => 15, 'bytes' => 78000 + 60000 + strlen('a name with spaces and marks')], $r['source']);
        $this->assertSame($r['source'], $r['here']);
        $this->assertGreaterThan(4, $r['pieces']);
        $this->assertSame($r['pieces'], $r['copied']);
        $this->assertNotEmpty(preg_grep('/^piece \d+ done, \d+ of \d+, \d+ of \d+ bytes, [\d.]+s, about \d+s left$/', $lines));
        // No option that deletes or moves a file at the source or here.
        $calls = (string) file_get_contents($this->tmp.'/calls');
        $this->assertDoesNotMatchRegularExpression('/--(del|remove|move|backup)/', $calls);
        // A killed rsync leaves a hidden part file unless it writes in place (seen in the run of 2026-12-23).
        $this->assertStringContainsString('--inplace', $calls);

        // A file added to the source later comes with the next run, alone.
        file_put_contents($this->tmp.'/old/late.txt', 'late');
        $r = $this->run1();
        $this->assertSame([1, 1, true], [$r['pieces'], $r['copied'], $r['ok']]);
        // A file here that the source does not have is counted and stays.
        file_put_contents($this->tmp.'/new/own.txt', 'own');
        $r = $this->run1(['check_only' => true]);
        $this->assertSame([1, true], [$r['extra'], $r['ok']]);
        $this->assertFileExists($this->tmp.'/new/own.txt');
    }

    public function test_a_stop_in_the_middle_costs_one_piece(): void
    {
        $done = 0;
        try {
            $this->run1([], function (string $line) use (&$done) {
                if (str_starts_with($line, 'piece ') && ++$done === 3) {
                    // The stop comes while the next piece is on its way: its files are not marked.
                    throw new \RuntimeException('stopped');
                }
            });
            $this->fail('The run did not stop.');
        } catch (\RuntimeException $e) {
            $this->assertSame('stopped', $e->getMessage());
        }
        $marks = count(glob($this->tmp.'/state/pieces/*.done') ?: []);
        $this->assertSame(3, $marks);
        $calls = count(file($this->tmp.'/calls'));
        $r = $this->run1();
        $this->assertTrue($r['ok']);
        $this->assertSame(3, $r['done_before']);
        $this->assertSame($r['pieces'] - 3, $r['copied']);
        $this->assertSame($r['pieces'] - 3, count(file($this->tmp.'/calls')) - $calls);
        $this->assertSame($this->hashes($this->tmp.'/old'), $this->hashes($this->tmp.'/new'));
    }

    public function test_a_broken_line_is_reported_with_the_missing_files_and_the_next_run_finishes(): void
    {
        file_put_contents($this->tmp.'/stop-after', '2');
        $r = $this->run1();
        $this->assertFalse($r['ok']);
        $this->assertGreaterThan(0, $r['missing']);
        $this->assertNotSame([], $r['failed']);
        $this->assertStringStartsWith('missing: ', $r['examples'][0]);
        $this->assertCount($r['missing'], file($this->tmp.'/state/differences.txt'));
        unlink($this->tmp.'/stop-after');
        $r = $this->run1();
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['done_before']);
    }

    /** A changed file can have the size of the old one. Then only the answer of rsync says that it did not arrive. */
    public function test_a_failed_piece_is_not_marked_when_an_older_file_of_the_same_size_is_here(): void
    {
        $this->assertTrue($this->run1()['ok']);
        file_put_contents($this->tmp.'/old/film.mp4', random_bytes(60000));
        touch($this->tmp.'/old/film.mp4', time() + 60);
        file_put_contents($this->tmp.'/stop-after', '0');
        $r = $this->run1();
        $this->assertSame([false, [1], 0], [$r['ok'], $r['failed'], $r['copied']]);
        unlink($this->tmp.'/stop-after');
        $this->assertTrue($this->run1()['ok']);
        $this->assertFileEquals($this->tmp.'/old/film.mp4', $this->tmp.'/new/film.mp4');
    }

    public function test_the_command_says_what_is_wrong_and_refuses_a_folder_inside_the_source(): void
    {
        $this->artisan('media:copy-folder')->assertFailed();
        $this->artisan('media:copy-folder', ['--from' => $this->tmp.'/old', '--into' => $this->tmp.'/old/inside'])->expectsOutputToContain('apart from the source')->assertFailed();
        $this->artisan('media:copy-folder', ['--from' => 'user@host:/a;rm -r b', '--into' => $this->tmp.'/new'])->expectsOutputToContain('user@host:/folder')->assertFailed();
        $copy = app(FolderCopy::class);
        $this->assertGreaterThanOrEqual(16 * 1048576, $copy->pieceBytes($this->tmp));
        $this->assertContains($copy->lanes(), [1, 2, 3, 4]);
    }
}
