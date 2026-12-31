<?php

namespace Tests\Feature;

use App\Services\Media\StillPicture;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The small still pictures of the media library (operator, 2026-12-31). */
class StillPictureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'still-'.bin2hex(random_bytes(5));
        mkdir($this->dir.'/storage/app', 0777, true);
        $this->app->useStoragePath($this->dir.'/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_large_picture_and_a_gif_become_one_small_still_picture_and_are_made_one_time(): void
    {
        $still = $this->app->make(StillPicture::class);
        foreach (['big.jpg' => 'imagejpeg', 'moves.gif' => 'imagegif', 'small.png' => 'imagepng'] as $name => $write) {
            $img = imagecreatetruecolor($name === 'small.png' ? 90 : 1600, $name === 'small.png' ? 60 : 900);
            imagefill($img, 0, 0, imagecolorallocate($img, 200, 40, 40));
            $write($img, $this->dir.'/'.$name);
            $out = $still->of($this->dir.'/'.$name);
            $this->assertNotNull($out, $name);
            [$w, $h, $type] = getimagesize($out);
            $this->assertSame([$name === 'small.png' ? 90 : 480, $name === 'small.png' ? 60 : 270, IMAGETYPE_JPEG], [$w, $h, $type], $name);
            $made = filemtime($out);
            touch($out, $made - 50);
            clearstatcache();
            $this->assertSame($out, $still->of($this->dir.'/'.$name));
            $this->assertSame($made - 50, filemtime($out), 'it is not made again');
        }
    }

    public function test_a_broken_file_is_tried_one_time_and_another_kind_of_file_never(): void
    {
        file_put_contents($this->dir.'/bad.jpg', 'no picture');
        file_put_contents($this->dir.'/film.mp4', 'x');
        $still = $this->app->make(StillPicture::class);
        $this->assertNull($still->of($this->dir.'/bad.jpg'));
        $this->assertCount(1, glob(StillPicture::folder().'/*.jpg'));
        $this->assertNull($still->of($this->dir.'/bad.jpg'));
        $this->assertNull($still->of($this->dir.'/film.mp4'));
    }

    public function test_a_photo_that_lies_on_its_side_is_put_upright_and_the_oldest_pictures_go_first(): void
    {
        $this->assertNull(StillPicture::filterOf(1));
        $this->assertSame('transpose=1', StillPicture::filterOf(6));
        $this->assertContains('transpose=1,scale=min(480\,iw):-2', StillPicture::command('a.jpg', 'b.jpg', 'transpose=1'));
        mkdir(StillPicture::folder());
        foreach ([1, 2, 3] as $n) {
            file_put_contents(StillPicture::folder()."/$n.jpg", 'x');
            touch(StillPicture::folder()."/$n.jpg", time() - 100 + $n);
        }
        $this->assertSame(1, StillPicture::trim(2));
        $this->assertFileDoesNotExist(StillPicture::folder().'/1.jpg');
    }
}
