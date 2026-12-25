<?php

namespace App\Services\Flows\Box;

use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceChoice;
use App\Services\Flows\FlowHolder;

/**
 * Lane GF11: the services of the voice-setup guide (resources/flows/voice-setup.json).
 *
 *   voice.voices  (read) the voices the box offers (SpeechStyle::VOICES), each with its plain words,
 *                 and the person's own voice when they chose one. The screen plays each one through
 *                 the "Hear it" call of the Voice sounds page (/settings/voice-sounds/hear).
 *   voice.save    saves how the assistant answers (VoiceChoice, the call of the Voice page) and the
 *                 voice (SpeechStyle::savePerson, the call of the Voice sounds page).
 *   voice.wake    (read) how a person starts the assistant on this box, in words.
 */
final class VoiceGuide
{
    /** The plain words of each voice, by its "about" key (the same words as c_personal.vsn_voice_<about>). */
    private const ABOUT = [
        'us_woman_clear' => 'American English, voice of a woman, very clear', 'us_man_clear' => 'American English, voice of a man, very clear',
        'us_woman_reader' => 'American English, voice of a woman, calm, for reading', 'gb_woman_clear' => 'British English, voice of a woman, very clear',
        'us_woman' => 'American English, voice of a woman', 'us_man' => 'American English, voice of a man', 'gb_man' => 'British English, voice of a man', 'gb_woman' => 'British English, voice of a woman',
    ];

    public function __construct(private readonly VoiceChoice $choice, private readonly SpeechStyle $style) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'voice.voices' => $this->voices($holder),
            'voice.save' => $this->save($holder, $payload),
            'voice.wake' => $this->wake(),
        };
    }

    private function voices(FlowHolder $holder): array
    {
        $mine = $this->style->person((string) $holder->userId())['voice'];
        $items = [];
        foreach (SpeechStyle::VOICES as $v) {
            $items[] = ['id' => $v['name'], 'name' => isset(self::ABOUT[$v['about']]) ? __(self::ABOUT[$v['about']]) : $v['name'], 'about' => $v['about'], 'mine' => $v['name'] === $mine];
        }

        return ['status' => 'read', 'items' => $items, 'mine' => $mine];
    }

    private function save(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $voice = is_string($p['voice'] ?? null) && in_array($p['voice'], SpeechStyle::voiceNames(), true) ? $p['voice'] : null;
        $this->choice->set($uid, ($p['length'] ?? 'short') === 'short', ($p['how'] ?? 'voice') === 'voice');
        if ($voice !== null) {
            $now = $this->style->person($uid);
            $this->style->savePerson($uid, $now['speed'], $now['volume'], $voice);
        }

        return ['status' => 'accepted', 'words' => ($p['how'] ?? 'voice') === 'voice' ? __('Saved. The assistant answers out loud.') : __('Saved. The assistant answers in words on the screen.')];
    }

    private function wake(): array
    {
        return ['status' => 'read', 'words' => __('On a speaker of this box, say the wake word first. It is "computer" on a box that holds the model for that word. "hey jarvis" also works, unless the owner changed it. Settings, Voice sounds, lists the words of each box. On a screen or a phone, press the Speak button of the assistant instead.')];
    }
}
