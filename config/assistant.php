<?php

/**
 * W-0523 - where the assistant's model runs. All values come from the environment.
 * With no endpoint set, the assistant answers from its phrase router and tools only.
 * The endpoint must speak the OpenAI chat-completions format (a self-hosted server,
 * a community model engine, or a cloud account).
 */
return [
    'endpoint' => env('ASSISTANT_ENDPOINT'),
    'api_key' => env('ASSISTANT_API_KEY'),
    'model' => env('ASSISTANT_MODEL'),
    'timeout' => (int) env('ASSISTANT_TIMEOUT', 60),
    'max_tool_rounds' => 4,
    'history_turns' => 12,
    // Lane wb-agent - the owner's agent program on the host. When the app runs in a container and the box
    // service is set (services.device), the program runs on the host through that service. "auto" reads the
    // container fact; "off" keeps the program inside the app's own process.
    'program' => [
        'bridge' => env('ASSISTANT_AGENT_BRIDGE', 'auto'),
        // A plain question waits at most this long. A spoken turn has about a minute before the voice gives up.
        'question_seconds' => (int) env('ASSISTANT_PROGRAM_QUESTION_SECONDS', 45),
        'question_kb' => (int) env('ASSISTANT_PROGRAM_QUESTION_KB', 16),
    ],
    // True when the node-wide model takes pictures. A person's own model carries its own answer.
    'vision' => filter_var(env('ASSISTANT_VISION', false), FILTER_VALIDATE_BOOL),
    // A picture of the screen the person shares with one request (W-0566).
    'picture' => [
        // The largest picture the node accepts, in kilobytes, after the browser scaled it.
        'max_kb' => (int) env('ASSISTANT_PICTURE_MAX_KB', 1536),
        // The longest side the node accepts, in pixels.
        'max_edge' => (int) env('ASSISTANT_PICTURE_MAX_EDGE', 2048),
        // How many pictures one person may send in a minute.
        'per_minute' => (int) env('ASSISTANT_PICTURES_PER_MINUTE', 6),
        // How many kept pictures one person may hold.
        'keep_max' => (int) env('ASSISTANT_PICTURES_KEEP_MAX', 200),
        // The private disk kept pictures live on, under people/<person id>/screens/.
        'disk' => env('ASSISTANT_PICTURES_DISK', 'local'),
    ],
    // Lane convo-upkeep (W-0631): how a long drawer conversation is kept usable.
    'upkeep' => [
        // The context size of the node's model, in tokens. A person's own model may carry its own size as "context".
        'context_tokens' => (int) env('ASSISTANT_CONTEXT_TOKENS', 8192),
        // The share of the context size the conversation may fill before older turns are folded. A person may set their own.
        'fold_fraction' => (float) env('ASSISTANT_FOLD_FRACTION', 0.5),
        // After a fold, the newest turns kept whole fill at most this share of the limit.
        'keep_fraction' => (float) env('ASSISTANT_FOLD_KEEP_FRACTION', 0.5),
        // After a failed fold, the next fold starts on its own only after this many minutes. The fold button does not wait.
        'retry_minutes' => (int) env('ASSISTANT_FOLD_RETRY_MINUTES', 10),
        // The longest guide note marked always-first that is sent, in characters.
        'first_note_chars' => (int) env('ASSISTANT_FIRST_NOTE_CHARS', 1200),
    ],
    // Lane voice-loop (W-0551): the room voice loop as the node sees it.
    'voice' => [
        // Seconds a person has to say yes or no, without the wake word, after an approval question ends.
        'approval_window_s' => (int) env('VOICE_APPROVAL_WINDOW_S', 8),
        // Lane sec-injection (W-0657): seconds after an answer is said in which a yes that repeats its words is the assistant's own voice.
        'own_speech_margin_s' => (int) env('VOICE_OWN_SPEECH_MARGIN_S', 4),
        // Rulings of 2026-12-19: seconds a spoken yes counts after the read-back of a high risk request (Voice\SpokenConfirmation).
        'read_back_s' => (int) env('VOICE_READ_BACK_S', 600),
        // The local speech services the accuracy measure uses. In the voice compose file they are "whisper" and "piper".
        'whisper_host' => env('VOICE_WHISPER_HOST', 'whisper'),
        'whisper_port' => (int) env('VOICE_WHISPER_CONTAINER_PORT', 10300),
        // Work row W-0935: the streaming speech to text of the same file ("whisper-live"), used for live captions. Port 0 turns it off.
        'live_host' => env('VOICE_LIVE_HOST', 'whisper-live'),
        'live_port' => (int) env('VOICE_LIVE_CONTAINER_PORT', 10300),
        'piper_host' => env('VOICE_PIPER_HOST', 'piper'),
        'piper_port' => (int) env('VOICE_PIPER_CONTAINER_PORT', 10200),
        // Seconds to wait for a connection to a speech service.
        'connect_s' => (float) env('VOICE_CONNECT_S', 3),
        // Minutes after the first failed connection in which the service counts as still starting (SpeechNotListening).
        'starting_minutes' => (int) env('VOICE_STARTING_MINUTES', 10),
        'language' => env('VOICE_LANGUAGE', 'en'),
        // Lane voice-quality: the voice and the speaking rate the speech service was started with. The compose
        // file reads the same two keys (docker-compose.voice-assistant.yml), so the node and the service agree.
        'piper_voice' => env('VOICE_PIPER_VOICE', 'en_US-ljspeech-medium'),
        'piper_length_scale' => (float) env('VOICE_PIPER_LENGTH_SCALE', 1.0),
        // W-0839: the languages other than English the box voice speaks (App\Services\Assistant\Voice\LanguageVoices).
        // A comma list of language codes; empty means every language of that list.
        'languages' => env('VOICE_LANGUAGES', ''),
        // The folder of the test phrases. Empty means voice-assistant/testphrases in the repository.
        'phrases_dir' => env('VOICE_PHRASES_DIR'),
    ],
    // Lane brain-voices (W-0732, W-0744): the brief a carry switch passes on, and keeping the local model loaded.
    'brain_voices' => [
        // The longest brief, in characters.
        'brief_chars' => (int) env('ASSISTANT_BRIEF_CHARS', 1500),
        // The unload time of a local model server before the server reported its own. Ollama's own default is five minutes.
        'local_unload_s' => (int) env('ASSISTANT_LOCAL_UNLOAD_S', 300),
        // The share of the unload time between two keep-loaded calls, when the person set no interval.
        'keep_share' => (float) env('ASSISTANT_LOCAL_KEEP_SHARE', 0.8),
        // The shortest interval a person may set, in seconds.
        'keep_min_s' => (int) env('ASSISTANT_LOCAL_KEEP_MIN_S', 30),
        // A voice display that reported within this many minutes is active.
        'active_minutes' => (int) env('ASSISTANT_VOICE_ACTIVE_MINUTES', 10),
    ],
    // Lane sec-injection (W-0657): text on the screen (a page, a post, a message) counts as outside text. A model call that changes
    // something in such a turn waits for the person's card. False lets the model act on the screen's words with no card.
    'screen_text_is_outside' => (bool) env('ASSISTANT_SCREEN_TEXT_IS_OUTSIDE', true),
    // Lane voice-satellite (W-0726): the bounds of the audio a voice satellite sends to the node and asks back.
    'satellite' => [
        // The largest piece of request audio in one call, in bytes.
        'chunk_max_bytes' => (int) env('VOICE_SAT_CHUNK_MAX_BYTES', 65536),
        // The longest request, in seconds of audio.
        'max_seconds' => (int) env('VOICE_SAT_MAX_SECONDS', 60),
        // The sample rates the node takes, comma separated. The audio is mono 16-bit.
        'rates' => (string) env('VOICE_SAT_RATES', '16000'),
        // Seconds the node holds the pieces of one request before the request is sent. Unsent pieces are dropped after this.
        'chunk_keep_s' => (int) env('VOICE_SAT_CHUNK_KEEP_S', 60),
        // The longest text the node turns into speech for a satellite, in characters.
        'speak_max_chars' => (int) env('VOICE_SAT_SPEAK_MAX_CHARS', 1200),
        // The largest speech reply, in bytes.
        'reply_max_bytes' => (int) env('VOICE_SAT_REPLY_MAX_BYTES', 8388608),
    ],
];
