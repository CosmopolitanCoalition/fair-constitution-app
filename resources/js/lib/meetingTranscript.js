/**
 * Work row W-0967: the transcript of a meeting, on the device of a person in the room.
 *
 * The pure parts are at the top (tests/js/meetingTranscript.test.mjs): the audio of one piece
 * (to 16 kHz, one channel, 16 bit, in a WAV file), the test for speech in a piece, and the list of
 * caption lines with their corrections. The part that reads the microphone is at the end.
 *
 * While a transcript is on and the person's microphone is on in the call, the device sends its
 * own microphone audio to the box in bounded pieces (POST /rooms/transcript/audio). A piece with
 * no speech is not sent. Each piece is one line of one speaker, so the box knows who spoke.
 */
import { csrfHeaders } from './csrf.js';

/** The form of the audio the box takes: 16 kHz, one channel, 16 bit. */
export const RATE = 16000;

/** The most caption lines a room keeps on the screen. */
export const CAPTION_LINES = 40;

/** Samples at one rate to 16 kHz, by the mean of each group of samples. */
export function downsample(samples, fromRate, toRate = RATE) {
    if (!(fromRate > 0) || fromRate === toRate) return Float32Array.from(samples);
    if (fromRate < toRate) return Float32Array.from(samples); // never invent samples; the WAV header then names the real rate
    const ratio = fromRate / toRate;
    const out = new Float32Array(Math.floor(samples.length / ratio));
    for (let i = 0; i < out.length; i++) {
        const start = Math.floor(i * ratio);
        const end = Math.min(samples.length, Math.max(start + 1, Math.floor((i + 1) * ratio)));
        let sum = 0;
        for (let j = start; j < end; j++) sum += samples[j];
        out[i] = sum / (end - start);
    }
    return out;
}

/** The bytes of a plain PCM WAV file: one channel, 16 bit. */
export function encodeWav(samples, rate = RATE) {
    const view = new DataView(new ArrayBuffer(44 + samples.length * 2));
    const text = (at, s) => { for (let i = 0; i < s.length; i++) view.setUint8(at + i, s.charCodeAt(i)); };
    text(0, 'RIFF'); view.setUint32(4, 36 + samples.length * 2, true); text(8, 'WAVE');
    text(12, 'fmt '); view.setUint32(16, 16, true); view.setUint16(20, 1, true); view.setUint16(22, 1, true);
    view.setUint32(24, rate, true); view.setUint32(28, rate * 2, true); view.setUint16(32, 2, true); view.setUint16(34, 16, true);
    text(36, 'data'); view.setUint32(40, samples.length * 2, true);
    for (let i = 0; i < samples.length; i++) {
        const s = Math.max(-1, Math.min(1, samples[i]));
        view.setInt16(44 + i * 2, s < 0 ? s * 0x8000 : s * 0x7fff, true);
    }
    return new Uint8Array(view.buffer);
}

/** The loudness of a block of samples (root mean square, 0 to 1). */
export function loudness(samples) {
    if (!samples.length) return 0;
    let sum = 0;
    for (let i = 0; i < samples.length; i++) sum += samples[i] * samples[i];
    return Math.sqrt(sum / samples.length);
}

/**
 * True when a piece holds speech: enough of its blocks are louder than the quiet of the room.
 * `levels` is the loudness of each block of the piece.
 */
export function holdsSpeech(levels, { floor = 0.012, share = 0.08 } = {}) {
    if (!levels.length) return false;
    const loud = levels.filter((level) => level > floor).length;
    return loud / levels.length >= share;
}

/**
 * The caption lines after new lines came in. A correction replaces the text of the line it
 * corrects and marks it; the list keeps the last lines only.
 */
export function foldLines(lines, incoming, keep = CAPTION_LINES) {
    const out = lines.map((line) => ({ ...line }));
    for (const row of incoming) {
        if (row.corrects) {
            const target = out.find((line) => line.id === row.corrects);
            if (target) { target.text = row.text; target.original = row.original ?? row.text; target.corrected = true; target.translated = row.translated; }
            continue;
        }
        if (out.some((line) => line.id === row.id)) continue;
        // Work row W-1020: a translated line keeps its first language and its first text, so the reader can open them.
        out.push({ id: row.id, seq: row.seq, speaker: row.speaker, text: row.text, translated: !!row.translated, language: row.language ?? null, original: row.original ?? row.text, corrected: false, starts_at: row.starts_at });
    }
    return out.slice(-keep);
}

/** The text in force for a line of the transcript page: its last correction, or the line. */
export function inForce(line) {
    const fixes = line.corrections || [];
    return fixes.length ? fixes[fixes.length - 1] : null;
}

/**
 * Reads the microphone and sends pieces to the box. Returns { stop() }.
 *
 *   start({ kind, id, seconds, deviceId, onState })
 *
 * `seconds` is the piece length the box asked for (derived from the box). `onState` gets
 * 'sending', 'behind' (the box takes no audio now), or 'refused' (no microphone).
 */
export async function startCapture({ kind, id, seconds, deviceId = null, onState = () => {} }) {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!navigator.mediaDevices?.getUserMedia || !Ctx) { onState('refused'); return { stop() {} }; }
    let stream;
    try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: { deviceId: deviceId ? { ideal: deviceId } : undefined, channelCount: 1, echoCancellation: true, noiseSuppression: true } });
    } catch {
        onState('refused');
        return { stop() {} };
    }
    const context = new Ctx();
    const source = context.createMediaStreamSource(stream);
    const node = context.createScriptProcessor(4096, 1, 1);
    const quiet = context.createGain();
    quiet.gain.value = 0; // the node must be connected to run; nothing is played
    let blocks = [];
    let levels = [];
    let length = 0;
    let holdUntil = 0;
    let stopped = false;
    const pieceSamples = Math.max(3, seconds) * context.sampleRate;

    async function send() {
        const samples = new Float32Array(length);
        let at = 0;
        for (const block of blocks) { samples.set(block, at); at += block.length; }
        const speech = holdsSpeech(levels);
        blocks = []; levels = []; length = 0;
        if (!speech || Date.now() < holdUntil) return;
        const rate = context.sampleRate >= RATE ? RATE : context.sampleRate;
        const form = new FormData();
        form.append('kind', kind);
        form.append('id', id);
        form.append('audio', new Blob([encodeWav(downsample(samples, context.sampleRate, rate), rate)], { type: 'audio/wav' }), 'piece.wav');
        try {
            const response = await fetch('/rooms/transcript/audio', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', ...csrfHeaders() }, body: form });
            const json = await response.json().catch(() => ({}));
            if (response.ok && json.accepted === false && json.reason) {
                // The box is behind: no audio for a while. The box said so in plain words on the panel.
                holdUntil = Date.now() + 4 * seconds * 1000;
                onState('behind');
            } else if (response.ok) {
                onState('sending');
            } else if (response.status === 422 || response.status === 403) {
                holdUntil = Date.now() + 4 * seconds * 1000;
            }
        } catch { /* a lost piece is one line; the next piece is sent as usual */ }
    }

    node.onaudioprocess = (event) => {
        if (stopped) return;
        const block = new Float32Array(event.inputBuffer.getChannelData(0));
        blocks.push(block);
        levels.push(loudness(block));
        length += block.length;
        // A piece ends at its length, or sooner at a pause after speech, so a line is a sentence when it can be.
        const tail = levels.slice(-6);
        const paused = levels.length > 12 && tail.every((level) => level <= 0.012) && holdsSpeech(levels);
        if (length >= pieceSamples || (paused && length >= 2 * context.sampleRate)) void send();
    };
    source.connect(node);
    node.connect(quiet);
    quiet.connect(context.destination);
    onState('sending');

    return {
        stop() {
            if (stopped) return;
            stopped = true;
            if (length > context.sampleRate) void send();
            try { node.disconnect(); source.disconnect(); quiet.disconnect(); } catch { /* already closed */ }
            stream.getTracks().forEach((track) => track.stop());
            void context.close().catch(() => {});
        },
    };
}
