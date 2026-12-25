<?php

namespace Tests\Feature;

use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\PostDraft;
use App\Support\StoredText;
use Tests\Support\MadeUpLanguage;
use Tests\TestCase;

/**
 * Wave R: the words inside a translated sentence are in the language of the reader too. English stays
 * as it was. The scan for all sentences is ServerFixedTextTest (server_text_values.php).
 */
class SentenceValuesTest extends TestCase
{
    use MadeUpLanguage;

    /**
     * @param  array<string, int>  $sizes  the size limits in megabytes, by kind of file
     * @return list<string>
     */
    private function problems(array $sizes): array
    {
        $draft = new PostDraft(id: null, ownerType: 'person', ownerId: 'p', platform: 'x', text: 'Hello', fields: [], publishAt: null, attachments: [
            ['name' => 'long.mp4', 'kind' => 'video', 'ext' => 'mp4', 'bytes' => 5 * 1048576, 'seconds' => 3661],
            ['name' => 'big.png', 'kind' => 'image', 'ext' => 'png', 'bytes' => 3 * 1048576],
        ]);

        return app(PlatformRules::class)->check($draft, ['name' => 'Pond', 'video_max_seconds' => 120, 'max_mb' => $sizes, 'kinds' => ['image', 'video'], 'kind_max' => ['image' => 0], 'one_kind' => true]);
    }

    public function test_the_english_sentences_are_as_before(): void
    {
        $said = implode("\n", $this->problems(['image' => 1]));
        $this->assertStringContainsString('The video long.mp4 is 1 hour 1 minute 1 second long. Pond takes at most 2 minutes.', $said);
        $this->assertStringContainsString('Pond takes at most 1 MB for a photo.', $said);
        $this->assertStringContainsString('Pond takes at most 0 photos in one post.', $said);
        $this->assertStringContainsString('This post mixes videos and photos.', $said);
        $this->assertSame('0 seconds', PlatformRules::duration(0));
        $this->assertSame('2 hours 5 seconds', PlatformRules::duration(7205));
    }

    public function test_each_value_is_in_the_language_of_the_reader(): void
    {
        // No size limit here: a number needs a real language for its format.
        $this->inXx(['{1} :count minute|[2,*] :count minutes' => '{1} :count xx-min|[2,*] :count xx-mins', '{1} :count hour|[2,*] :count hours' => '{1} :count xx-h|[2,*] :count xx-hs', '{1} :count second|[0,*] :count seconds' => '{1} :count xx-s|[0,*] :count xx-ss']);
        $said = implode("\n", $this->problems([]));
        $this->assertStringContainsString('1 xx-h 1 xx-min 1 xx-s long. Pond takes at most 2 xx-mins.', $said);
        $this->assertStringContainsString('This post mixes xx videos, xx photos.', $said, 'the list has the rule of the language; xx is no real language, so it has only the comma');
        // A step of the change lab is stored as its sentence and read in the language of the reader.
        $this->assertSame('xx base abc, database backed up first', StoredText::read(StoredText::of('base :commit, database backed up first', ['commit' => 'abc'])));
    }
}
