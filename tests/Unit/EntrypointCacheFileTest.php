<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * W-0794: a power cut left an empty config cache, and no page and no command of the box worked again.
 * The start program of the container removes a cache file that gives no list, and keeps a good one.
 */
class EntrypointCacheFileTest extends TestCase
{
    public function test_a_broken_cache_file_is_removed_and_a_good_one_stays(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../../docker/php/entrypoint.sh');
        $this->assertSame(1, preg_match('/# ── Broken framework cache files.*?# ── end of broken cache files/s', $script, $m));
        $dir = sys_get_temp_dir().'/entry-'.bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            file_put_contents($dir.'/config.php', '');
            file_put_contents($dir.'/packages.php', '<?php return ["a" => [');
            file_put_contents($dir.'/services.php', '<?php return ["providers" => []];');
            file_put_contents($dir.'/run.sh', "set -e\n".$m[0]."\necho END\n");
            exec('CGA_BOOT_CACHE='.escapeshellarg($dir).' bash '.escapeshellarg($dir.'/run.sh').' 2>&1', $out, $code);
            $text = implode("\n", $out);
            $this->assertSame(0, $code, $text);
            $this->assertStringContainsString('END', $text);
            $this->assertStringContainsString('removed a broken cache file: '.$dir.'/config.php', $text);
            $this->assertFileDoesNotExist($dir.'/config.php');
            $this->assertFileDoesNotExist($dir.'/packages.php');
            $this->assertFileExists($dir.'/services.php');
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }
}
