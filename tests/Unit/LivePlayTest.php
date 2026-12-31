<?php

namespace Tests\Unit;

use App\Services\Media\Play\LivePlay;
use PHPUnit\Framework\TestCase;

/** A film the browser cannot decode is changed while it plays. What the browser can decode is taken over as it is. */
class LivePlayTest extends TestCase
{
    private function probe(string $box, string $video, ?string $audio, string $pix = 'yuv420p', int $width = 1920): string
    {
        return (string) json_encode(['format' => ['format_name' => $box, 'duration' => '5400.5'], 'streams' => array_values(array_filter([
            ['codec_type' => 'video', 'codec_name' => $video, 'pix_fmt' => $pix, 'width' => $width],
            $audio === null ? null : ['codec_type' => 'audio', 'codec_name' => $audio],
        ]))]);
    }

    public function test_only_the_part_the_browser_cannot_decode_is_changed(): void
    {
        $ok = LivePlay::fromProbe($this->probe('mov,mp4,m4a', 'h264', 'aac'), false);
        $this->assertTrue($ok['direct']);
        $this->assertSame(5400.5, $ok['seconds']);

        $sound = LivePlay::fromProbe($this->probe('matroska,webm', 'h264', 'ac3'), false);
        $this->assertSame([false, true, false], [$sound['direct'], $sound['copy_video'], $sound['copy_audio']]);

        $picture = LivePlay::fromProbe($this->probe('matroska,webm', 'hevc', 'aac'), false);
        $this->assertSame([false, false, true], [$picture['direct'], $picture['copy_video'], $picture['copy_audio']]);

        // 10 bits of colour: H.264 by name, and still not for a browser.
        $deep = LivePlay::fromProbe($this->probe('mov,mp4,m4a', 'h264', 'aac', 'yuv420p10le'), false);
        $this->assertSame([false, false], [$deep['direct'], $deep['copy_video']]);

        $this->assertNull(LivePlay::fromProbe('not json', false));

        // A box with 1 GB of memory gets a wide film made smaller. A film that fits is taken over as it is.
        $wide = LivePlay::fromProbe($this->probe('mov,mp4,m4a', 'h264', 'aac', 'yuv420p', 1920), false);
        $this->assertTrue($wide['direct']);
        $this->assertSame($wide, LivePlay::within($wide, null));
        $small = LivePlay::within($wide, LivePlay::boxWidth("MemTotal:         926716 kB\n"));
        $this->assertFalse($small['direct']);
        $this->assertFalse($small['copy_video']);
        $this->assertStringContainsString('scale=1280:-2', implode(' ', LivePlay::command('/m/a.mp4', $small, 0, 8)));
        $this->assertNull(LivePlay::boxWidth("MemTotal:        8000000 kB\n"));
    }

    public function test_a_large_film_needs_more_memory(): void
    {
        $need = fn (string $video, int $width) => LivePlay::needsMb(LivePlay::fromProbe($this->probe('matroska,webm', $video, 'ac3', 'yuv420p', $width), false));
        $this->assertSame([40, 180, 360], [$need('h264', 3840), $need('hevc', 1920), $need('hevc', 3840)]);
    }

    public function test_the_command_starts_at_the_asked_point_and_keeps_the_pace_of_a_small_box(): void
    {
        $sound = LivePlay::fromProbe($this->probe('matroska,webm', 'h264', 'ac3'), false);
        $line = implode(' ', LivePlay::command('/m/a.mkv', $sound, 61.0, 4));
        $this->assertStringContainsString('-noaccurate_seek -ss 61.00 -threads 2 -i /m/a.mkv', $line);
        $this->assertStringContainsString('-c:v copy', $line);
        $this->assertStringContainsString('-c:a aac', $line);
        $this->assertStringNotContainsString('scale=', $line);

        $picture = LivePlay::fromProbe($this->probe('matroska,webm', 'hevc', 'aac'), false);
        $line = implode(' ', LivePlay::command('/m/b.mkv', $picture, 0, 4));
        $this->assertStringNotContainsString('-ss', $line);
        $this->assertStringContainsString('libx264 -threads 3', $line);
        $this->assertStringContainsString('scale=1280:-2', $line);
        $this->assertStringContainsString('-c:a copy', $line);
        $this->assertStringNotContainsString('scale=', implode(' ', LivePlay::command('/m/b.mkv', $picture, 0, 8)));
    }
}
