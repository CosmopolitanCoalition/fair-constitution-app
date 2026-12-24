<?php

namespace Tests\Unit;

use App\Support\PrivateFilesOwner;
use PHPUnit\Framework\TestCase;

/** A folder that a worker made as root goes back to the account of the website. */
class PrivateFilesOwnerTest extends TestCase
{
    public function test_a_folder_of_root_goes_back_and_a_link_is_not_followed(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Only root can change an owner.');
        }
        $base = sys_get_temp_dir().'/pfo-'.bin2hex(random_bytes(6));
        $top = $base.'/private';
        $out = $base.'/outside';
        mkdir($top.'/organizations/one/Projects', 0755, true);
        mkdir($out, 0755, true);
        symlink($out, $top.'/link');
        chown($top, 33);
        chgrp($top, 33);

        $this->assertSame(3, PrivateFilesOwner::giveBack($top));
        clearstatcache();
        foreach (['organizations', 'organizations/one', 'organizations/one/Projects'] as $dir) {
            $this->assertSame(33, fileowner($top.'/'.$dir), $dir);
            $this->assertSame(33, filegroup($top.'/'.$dir), $dir);
        }
        $this->assertSame(0, fileowner($out), 'A folder behind a link is not changed.');
        $this->assertSame(0, PrivateFilesOwner::giveBack($top), 'A second run changes nothing.');
        $this->assertSame(0, PrivateFilesOwner::giveBack($base.'/missing'));

        unlink($top.'/link');
        foreach (['private/organizations/one/Projects', 'private/organizations/one', 'private/organizations', 'private', 'outside', ''] as $dir) {
            rmdir($base.'/'.$dir);
        }
    }
}
