"""Settings for the room voice loop. Every value can be set by an environment variable.
Nothing here is a secret. The API key is read from a key file that only this account can read."""
import json
import os

HOME = os.path.expanduser("~")
HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)

CONF_DIR = os.environ.get("STATECRAFT_VOICE_DIR") or os.path.join(os.environ.get("XDG_CONFIG_HOME") or HOME + "/.config", "statecraft-voice")
STATE_DIR = os.environ.get("STATECRAFT_VOICE_STATE") or os.path.join(os.environ.get("XDG_CACHE_HOME") or HOME + "/.cache", "statecraft-voice")
KEY_FILE = os.environ.get("STATECRAFT_VOICE_KEY_FILE") or os.path.join(CONF_DIR, "api_key")
SETTINGS_FILE = os.path.join(CONF_DIR, "settings.json")

DEFAULTS = {
    "api_url": "http://127.0.0.1:8080/api/v1/assistant/voice",
    "whisper_host": "127.0.0.1", "whisper_port": 10300,
    "piper_host": "127.0.0.1", "piper_port": 10200,
    "live_port": 10301,          # streaming speech to text for the words on screen; 0 turns it off
    "dictate_max_s": 600,        # longest dictation
    "wake_words": ["hey_jarvis"],  # older setting: its names count as aliases (wakewords.py)
    # Lane voice-sounds (W-0743): the word of this box, and more words that also wake it. Order of
    # 2026-12-20: the word is "computer", with no name for the assistant; "hey_jarvis" stays as an alias.
    # A person changes the word of a box on the node (Settings, Voice sounds); the loop writes it here.
    "wake_model": "computer",
    "wake_aliases": ["hey_jarvis"],
    "wake_check_s": 60,          # seconds between two questions to the node for a new word of this box
    "wake_cutoff": 0.8,          # probability needed to wake
    "wake_cutoff_speaking": 0.8,  # same while the assistant speaks: its own voice is echo cancelled
    "silence_ms": 1400,          # quiet that ends a request
    "mid_sentence_ms": 2600,     # quiet that ends a request when the words so far stop mid sentence ("and", "the", a comma)
    "listen_max_s": 60,          # longest single request
    "no_mic_s": 6,               # seconds with no sound data before the loop logs a microphone gap
    # Seconds with no sound data before the loop says the microphone is not working. It is longer than the
    # longest loop stall measured on Voyager under load (45 to 70 s, 2026-12-16), so load alone is not said.
    "no_mic_say_s": 90.0,
    # Seconds the loop may fall behind the microphone. Older sound is dropped and a wake word in it is ignored.
    # 0 derives it: the wake window (wait_s) and one chunk of sound (loop.stale_bound).
    "stale_s": 0.0,
    "log_level": "info",         # "debug" adds one timing line for each step of a request
    # The language sent to speech to text when the node named no language of the person, or one the engine
    # does not hear. The language of the person comes from the node with the spoken words (flows.speech_language).
    "language": "en",
    "live_language": "",         # the one language the streaming engine (live_port) hears; empty: the "language" above. Another language uses the larger engine
    "stt_warm_up": 1,            # 1 sends one second of quiet to speech to text at start, so the model loads before the first request
    # Seconds one answer of the speech output may take. A timeout is tried once more with twice this time.
    "piper_timeout_s": 30.0,
    # Lane voice-quality: how the speech of the assistant is played (speechout.py). A choice of the person or the
    # room, sent by the node with each answer, wins over the two values of this box.
    "speech_speed": "normal",    # slower, normal, quicker or quick
    "speech_volume": 100,        # percent, 50 to 150; separate from the volume of music
    "speech_level": 1,           # 1 raises quiet speech to the level of the box's own sounds; 0 plays it as it is made
    "speech_target_dbfs": 0.0,   # the level speech is raised to, in dB under full scale; 0 reads it from sounds/acknowledge.wav
    "speech_boost_max_db": 12.0,  # the most speech is raised
    # The rate the speech service of this box was started with (VOICE_PIPER_LENGTH_SCALE in .env). 0 takes the
    # number the node sends, which is right when the loop and the node share one speech service.
    "piper_length_scale": 0.0,
    "voice_fetch_timeout_s": 600.0,  # seconds the speech service may take to get a voice it does not have yet
    "followup_s": 6,             # listen without the wake word after a question
    "max_followups": 3,
    # Lane F29-W1: the guided flows by voice (flows.py).
    "flow_wait_s": 20.0,         # inside a guided flow: wait this long for the answer of a step before the microphone closes
    "flow_idle_s": 900.0,        # a spoken flow with no words for this long ends on this box; the place stays on the node
    "flow_timeout_s": 45.0,      # seconds one call to the flow address of the node may take
    "flow_names_ttl_s": 600.0,   # seconds the names of the guides read from the node are kept ("how do I pair a screen")
    "flow_names_timeout_s": 5.0, # seconds the read of those names may take
    # Work row W-0629: during a live workout "done", "next" and "pause" need no wake word (workout.py).
    "workout_words": True,       # False: the workout words need the wake word like every other word
    "workout_poll_s": 5,         # seconds between two asks of the node whether a workout is live; 0 turns the asking off
    "workout_max_s": 3.0,        # a longer run of sound is talk or music, not a workout word
    "workout_gap_s": 1.0,        # the shortest wait between two runs of sound that are written down
    "wait_s": 6.0,               # wait for the first word after the wake word
    "mic": "",                   # PipeWire source name; empty = echo_cancel.source if present, else default
    "sink": "",                  # PipeWire sink name; empty = echo_cancel.sink if present, else default
    "miss_say": True,
    "speaker_wait_s": 8.0,       # wait for a tap on the screen when the speaker match is weak (W-0538); 0 does not wait
    "rooms": True,               # room-behaviour lane: ask the node which microphone answers and lower the room's sound
    "voices_report_s": 3600,     # brain-voices lane: how often the installed voices are sent to the node; 0 = only at start
    # Lane assistant-modes (W-0733): the mode of the display. The primed words of the mode go to speech to text as a hint.
    "prime_stt": True,           # give the speech recognition the primed words of the mode
    "prime_chars": 200,          # longest hint; Whisper reads about 220 tokens of hint at most
    "dictate_wait_s": 12.0,      # in a dictation mode: wait this long for the next phrase before the microphone closes
    # Lane voice-satellite (W-0726): "full" runs speech to text and text to speech on this box.
    # "satellite" runs only the wake word and sends the request to the node as audio (satellite.py).
    "mode": "full",
    "room": "",                  # the room this box was paired for; the node refuses another room. Empty sends none.
    "sat_chunk_bytes": 32000,    # bytes of audio in each piece sent to the node (one second at 16 kHz)
    "sat_tries": 3,              # tries to send the audio before the box says it cannot reach the node
    "sat_retry_s": 0.5,          # the first wait before a try again; each wait doubles
    "sat_backoff_max_s": 60.0,   # the longest wait between two checks while the node is away
    "sat_timeout_s": 60.0,       # seconds one call to the node may take
}


def settings():
    d = dict(DEFAULTS)
    try:
        with open(SETTINGS_FILE) as f:
            d.update(json.load(f))
    except (OSError, ValueError):
        pass
    for k, v in DEFAULTS.items():
        e = os.environ.get("STATECRAFT_VOICE_" + k.upper())
        if e is not None and not isinstance(v, (list, bool)):
            d[k] = type(v)(e)
    return d


def api_key():
    with open(KEY_FILE) as f:
        return f.read().strip()


def asset(*parts):
    return os.path.join(ROOT, *parts)
