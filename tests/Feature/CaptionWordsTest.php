<?php

namespace Tests\Feature;

use App\Services\Assistant\Voice\PersonalRoomVoice;
use App\Services\Assistant\Voice\RoomVoice;
use PHPUnit\Framework\TestCase;

/**
 * Work row W-0935: the words that turn live captions on and off in a room. Both room voices read
 * the same words. The room page presses its own caption button (RoomCaptions.vue).
 */
class CaptionWordsTest extends TestCase
{
    public function test_the_caption_words_name_the_caption_acts_in_both_room_voices(): void
    {
        $on = ['Turn on captions.', 'turn on the captions', 'show captions', 'captions on', 'turn captions on', 'Please turn on live captions', 'show subtitles', 'start captions'];
        $off = ['Turn off captions.', 'hide the captions', 'captions off', 'turn the captions off', 'stop captions please', 'switch off subtitles'];
        foreach ($on as $words) {
            $this->assertSame('captions_on', RoomVoice::phrase($words), $words);
            $this->assertSame('captions_on', PersonalRoomVoice::phrase($words), $words);
        }
        foreach ($off as $words) {
            $this->assertSame('captions_off', RoomVoice::phrase($words), $words);
            $this->assertSame('captions_off', PersonalRoomVoice::phrase($words), $words);
        }
    }

    public function test_other_words_are_no_caption_act(): void
    {
        foreach (['what are captions', 'caption this photo', 'turn on the lights', 'mute me', 'turn on my camera', 'captions'] as $words) {
            $this->assertNotContains(RoomVoice::phrase($words), ['captions_on', 'captions_off'], $words);
            $this->assertNotContains(PersonalRoomVoice::phrase($words), ['captions_on', 'captions_off'], $words);
        }
    }

    public function test_each_caption_act_has_words_to_say_back_in_the_english_catalogue(): void
    {
        $flow = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/js/i18n/locales/en/c_flow.json'), true);
        foreach (['captions_on', 'captions_off'] as $act) {
            $this->assertSame(RoomVoice::ACTS[$act][1], PersonalRoomVoice::ACTS[$act][1]);
            $this->assertNotSame('', (string) ($flow[RoomVoice::ACTS[$act][1]] ?? ''));
        }
    }
}
