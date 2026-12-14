<?php

namespace Tests\Unit;

use App\Support\BindMountCheck;
use PHPUnit\Framework\TestCase;

/**
 * The Setup archive bind check (WoS demo box 2026-09-17): an archive on its
 * own data disk has a mountinfo field 4 BELOW that disk's mount point, so the
 * old equality test reported "apply pending" on an applied bind. Pure text,
 * no host, no database.
 */
class BindMountCheckTest extends TestCase
{
    private const APP = '101 90 8:1 /home/wos/fair-constitution-app /var/www/html rw,relatime - ext4 /dev/sda1 rw';

    public function test_a_folder_on_the_root_disk_matches_by_equality(): void
    {
        $info = [self::APP, '102 90 8:1 /srv/archive /archive rw,relatime - ext4 /dev/sda1 rw'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/srv/archive'));
        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/srv/archive/'), 'a trailing slash in .env is the same folder');
    }

    public function test_a_folder_on_a_separate_disk_matches_below_the_disk_mount_point(): void
    {
        // The data disk is mounted at /mnt/data on the host; .env names the host path.
        $info = [self::APP, '103 90 8:33 /archive /archive rw,relatime - ext4 /dev/sdc1 rw'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/mnt/data/archive'));
    }

    public function test_a_half_applied_change_still_answers_false(): void
    {
        // .env was changed, the containers were not recreated: the default folder is still bound.
        $info = [self::APP, '104 90 8:1 /home/wos/fair-constitution-app/data/archive /archive rw,relatime - ext4 /dev/sda1 rw'];

        $this->assertFalse(BindMountCheck::applied($info, '/archive', '/mnt/data/archive'));
    }

    public function test_a_suffix_match_lands_on_a_path_boundary(): void
    {
        $info = [self::APP, '105 90 8:33 /archive /archive rw,relatime - ext4 /dev/sdc1 rw'];

        $this->assertFalse(BindMountCheck::applied($info, '/archive', '/mnt/data/old-archive'));
    }

    public function test_a_whole_disk_bind_is_applied_when_its_device_differs_from_the_application(): void
    {
        $other = [self::APP, '106 90 8:33 / /archive rw,relatime - ext4 /dev/sdc1 rw'];
        $same = [self::APP, '107 90 8:1 / /archive rw,relatime - ext4 /dev/sda1 rw'];

        $this->assertTrue(BindMountCheck::applied($other, '/archive', '/mnt/data'));
        $this->assertNull(BindMountCheck::applied($same, '/archive', '/mnt/data'), 'the same device cannot tell');
    }

    public function test_docker_desktop_and_a_missing_mount_answer_null(): void
    {
        $desktop = [self::APP, '108 90 0:50 /run/desktop/mnt/host/e/archive /archive rw - 9p drvfs rw'];
        $hostMnt = [self::APP, '109 90 0:50 /host_mnt/e/archive /archive rw - fakeowner grpcfuse rw'];

        $this->assertNull(BindMountCheck::applied($desktop, '/archive', '/e/archive'));
        $this->assertNull(BindMountCheck::applied($hostMnt, '/archive', '/e/archive'));
        $this->assertNull(BindMountCheck::applied([self::APP], '/archive', '/srv/archive'));
    }

    public function test_an_escaped_space_in_the_path_is_read_back(): void
    {
        $info = [self::APP, '110 90 8:33 /map\\040data /archive rw,relatime - ext4 /dev/sdc1 rw'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/mnt/disk/map data'));
    }

    public function test_a_later_mount_over_the_same_point_wins(): void
    {
        $info = [
            self::APP,
            '111 90 8:1 /home/wos/fair-constitution-app/data/archive /archive rw - ext4 /dev/sda1 rw',
            '112 111 8:33 /archive /archive rw - ext4 /dev/sdc1 rw',
        ];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/mnt/data/archive'));
    }

    public function test_a_btrfs_subvolume_is_removed_from_the_root_before_the_match(): void
    {
        // The root disk is btrfs with the subvolume /@. Field 4 starts with the subvolume.
        $app = '120 90 0:31 /@/home/wos/fair-constitution-app /var/www/html rw,relatime - btrfs /dev/sda2 rw,space_cache=v2,subvolid=256,subvol=/@';
        $same = [$app, '121 90 0:31 /@/srv/archive /archive ro,relatime - btrfs /dev/sda2 rw,space_cache=v2,subvolid=256,subvol=/@'];
        // A data disk mounted at /mnt/data from its subvolume /@data.
        $data = [$app, '122 90 0:44 /@data/archive /archive ro,relatime master:1 - btrfs /dev/sdc1 rw,subvolid=257,subvol=/@data'];
        // .env was changed, the containers were not recreated: the default folder is still bound.
        $old = [$app, '123 90 0:31 /@/home/wos/fair-constitution-app/data/archive /archive ro - btrfs /dev/sda2 rw,subvolid=256,subvol=/@'];

        $this->assertTrue(BindMountCheck::applied($same, '/archive', '/srv/archive'));
        $this->assertTrue(BindMountCheck::applied($data, '/archive', '/mnt/data/archive'));
        $this->assertFalse(BindMountCheck::applied($old, '/archive', '/mnt/data/archive'));
    }

    public function test_a_whole_subvolume_bind_follows_the_whole_disk_rule(): void
    {
        $app = '130 90 0:31 /@/home/wos/fair-constitution-app /var/www/html rw - btrfs /dev/sda2 rw,subvolid=256,subvol=/@';
        $info = [$app, '131 90 0:44 /@data /archive ro - btrfs /dev/sdc1 rw,subvolid=257,subvol=/@data'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/mnt/data'));
    }

    // W-0453 (light-install lane): the recorded identity decides, never the presence of data.

    public function test_an_archive_on_its_own_disk_is_applied_and_not_pending_before_any_data_lands(): void
    {
        // The installer measured /mnt/data/archive on the host: disk 8:33, folder /archive inside it.
        $expect = BindMountCheck::identity('8:33|/archive|/mnt/data/archive', '/mnt/data/archive/');
        $info = [self::APP, '150 90 8:33 /archive /archive ro,relatime - ext4 /dev/sdc1 rw'];

        $this->assertSame(['device' => '8:33', 'root' => '/archive'], $expect);
        $ok = BindMountCheck::applied($info, '/archive', '/mnt/data/archive', '/var/www/html', $expect);
        $this->assertTrue($ok);
        $this->assertFalse(BindMountCheck::pending($ok, false, false), 'an empty folder that is bound is not pending');
    }

    public function test_a_half_applied_change_still_reports_pending_even_when_the_old_folder_holds_data(): void
    {
        // The old bind is /archive on the root disk. Its root ends the new path, so the suffix
        // rule alone would say applied. The recorded identity names disk 8:33, so it is not.
        $expect = BindMountCheck::identity('8:33|/archive|/mnt/data/archive', '/mnt/data/archive');
        $info = [self::APP, '151 90 8:1 /archive /archive ro,relatime - ext4 /dev/sda1 rw'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/mnt/data/archive'), 'the suffix rule is fooled');
        $ok = BindMountCheck::applied($info, '/archive', '/mnt/data/archive', '/var/www/html', $expect);
        $this->assertFalse($ok);
        $this->assertTrue(BindMountCheck::pending($ok, false, true), 'data in the old folder does not hide the pending change');

        // An identity recorded for an older path is not used: the suffix rule decides again.
        $this->assertNull(BindMountCheck::identity('8:33|/archive|/mnt/old/archive', '/mnt/data/archive'));
        $this->assertNull(BindMountCheck::identity('not an identity', '/mnt/data/archive'));
    }

    public function test_a_desktop_container_host_still_answers_null_with_a_recorded_identity(): void
    {
        $expect = BindMountCheck::identity('0:50|/e/archive|/e/archive', '/e/archive');
        $desktop = [self::APP, '152 90 0:50 /run/desktop/mnt/host/e/archive /archive rw - 9p drvfs rw'];

        $ok = BindMountCheck::applied($desktop, '/archive', '/e/archive', '/var/www/html', $expect);
        $this->assertNull($ok);
        // When the check cannot tell, the datasets stand in as before.
        $this->assertTrue(BindMountCheck::pending($ok, false, false));
        $this->assertFalse(BindMountCheck::pending($ok, false, true));
        $this->assertFalse(BindMountCheck::pending(null, true, false), 'the default folder is never pending');
    }

    public function test_a_btrfs_identity_carries_the_subvolume_in_its_root(): void
    {
        $expect = BindMountCheck::identity('0:31|/@/srv/archive|/srv/archive', '/srv/archive');
        $info = ['160 90 0:31 /@/home/wos/app /var/www/html rw - btrfs /dev/sda2 rw,subvol=/@', '161 90 0:31 /@/srv/archive /archive ro - btrfs /dev/sda2 rw,subvol=/@'];

        $this->assertTrue(BindMountCheck::applied($info, '/archive', '/srv/archive', '/var/www/html', $expect));
    }

    public function test_the_mount_table_is_read_from_a_file_and_a_missing_file_is_empty(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mnt');
        file_put_contents($file, self::APP."\n\n".'140 90 8:33 /archive /archive ro,relatime - ext4 /dev/sdc1 rw'."\n");

        $table = BindMountCheck::table($file);
        @unlink($file);

        $this->assertCount(2, $table);
        $this->assertTrue(BindMountCheck::applied($table, '/archive', '/mnt/data/archive'));
        $this->assertSame([], BindMountCheck::table($file.'.gone'));
    }
}
