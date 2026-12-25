<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\Voice\CallWindowVoice;
use Tests\Support\SpokenCommandBox;
use Tests\TestCase;

/**
 * Work row W-1119: the running call and the stream that plays, by voice and typed, on any page.
 *
 *   - Each phrase names one act.
 *   - The display says what runs on it. The act goes to the display only when the thing it acts on
 *     runs there; else the words go on and nothing is sent.
 *   - The drawer sends what runs in its browser, and its answer carries the act (call_act).
 *
 * The page side is in tests/js/callFollows.test.mjs. Runs on the sqlite fixture connection.
 */
class CallWindowVoiceTest extends TestCase
{
    use SpokenCommandBox;

    private const PHRASES = [
        'share my screen' => 'share', 'start sharing' => 'share', 'change what I share' => 'share',
        'stop sharing my screen' => 'share_stop',
        'keep the call on top' => 'top', 'put this call in a small window' => 'top',
        'take the call off the top' => 'top_off', 'put the call back in the app' => 'top_off',
        'keep the stream on top' => 'stream_top', 'close the stream' => 'stream_close', 'stop watching' => 'stream_close',
        'mute me' => 'mute', 'unmute me' => 'unmute', 'turn on my camera' => 'camera_on', 'turn off my camera' => 'camera_off', 'leave the call' => 'leave',
        'turn on the transcript' => 'transcript_on', 'stop the transcript of this call' => 'transcript_off', 'turn on the speaker names' => 'speakers_on', 'tell the voices apart' => 'speakers_on', 'switch the speaker names off' => 'speakers_off', 'turn on captions' => 'captions_on', 'turn off captions' => 'captions_off',
        'broadcast this call' => 'broadcast_on', 'stop the broadcast' => 'broadcast_off', 'add a stream to this call' => 'streams_on', 'let the stream in' => 'streams_on', 'take the stream out of the call' => 'streams_off', 'mute the stream' => 'streams_mute', 'unmute the stream' => 'streams_unmute', 'what is on in this call' => 'meeting_state',
    ];

    private function display(User $u, array $live): void
    {
        $this->actingAs($u)->withSession(['kiosk' => true])
            ->postJson('/workspace/overlay/ui', ['path' => '/workspace/calendar', 'title' => 'Calendar', 'text' => 'My day', 'live' => $live])->assertNoContent();
    }

    private function act(User $u): ?array
    {
        return $this->actingAs($u)->withSession(['kiosk' => true])->getJson('/workspace/overlay')->assertOk()->json('act');
    }

    public function test_each_phrase_names_one_act(): void
    {
        foreach (self::PHRASES as $words => $act) {
            $this->assertSame($act, CallWindowVoice::phrase($words), $words);
        }
        foreach (['share my calendar with Ann', 'keep the lights on', 'stop the timer', 'close the door'] as $words) {
            $this->assertNull(CallWindowVoice::phrase($words), $words);
        }
    }

    public function test_a_spoken_act_reaches_the_display_that_has_the_call_on_any_page(): void
    {
        $ann = $this->person('ann@example.test');
        [$headers] = $this->voiceKey($ann);
        $this->display($ann, ['call', 'stream']);
        foreach (self::PHRASES as $words => $act) {
            $answer = json_encode($this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-one'], $headers)->assertOk()->json());
            $sent = $this->act($ann);
            $this->assertSame(['call_window', $act], [$sent['act'] ?? null, $sent['arg'] ?? null], $words);
            $this->assertStringNotContainsString('spoken_', $answer, $words);
        }
    }

    public function test_with_no_call_on_the_display_nothing_is_sent(): void
    {
        $ann = $this->person('ann@example.test');
        [$headers] = $this->voiceKey($ann);
        $this->display($ann, ['stream']);
        foreach (['mute me', 'share my screen', 'keep the call on top'] as $words) {
            $this->postJson('/api/v1/assistant/voice', ['message' => $words, 'session' => 'sess-one'], $headers)->assertOk();
            $this->assertNotSame('call_window', $this->act($ann)['act'] ?? null, $words);
        }
        $this->display($ann, ['call']);
        $this->assertNull(app(CallWindowVoice::class)->spoken((string) $ann->id, 'close the stream'));
        $this->actingAs($ann)->withSession(['kiosk' => true])->postJson('/workspace/overlay/ui', ['path' => '/', 'live' => ['oven']])->assertStatus(422);
    }

    public function test_the_drawer_answer_carries_the_act_only_when_its_browser_has_the_call(): void
    {
        $ann = $this->person('ann@example.test');
        $say = fn (string $words, ?array $live) => $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => $words, 'history' => [],
            'screen' => ['path' => '/workspace/calendar', 'title' => 'Calendar', 'text' => 'My day'] + ($live === null ? [] : ['live' => $live])])->assertOk()->json();
        $this->assertSame('share', $say('share my screen', ['call'])['call_act'] ?? null);
        $this->assertStringContainsString('Choose on the screen', $say('share my screen', ['call'])['text']);
        $this->assertArrayNotHasKey('call_act', $say('share my screen', null));
        $this->assertArrayNotHasKey('call_act', $say('keep the stream on top', ['call']));
        $this->assertSame('stream_top', $say('keep the stream on top', ['stream'])['call_act'] ?? null);
    }
}
