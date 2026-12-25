/**
 * One room broadcast from this browser. It draws the people in the call onto one picture, mixes
 * their sound, records that, and posts the recording to the node in one-second pieces. The node's
 * stream server encodes it and sends it to the places the person chose.
 *
 * The state lives in this module, not in a component, so a broadcast continues when the page changes.
 *
 * Work row W-1119: the drawing and the mix are roomPicture(). The recording of a room (lib/callRecording.js) uses the
 * same picture, without the scene and the sound switch of the broadcast.
 */
import { reactive } from 'vue';
import { isStreamIdentity } from '../Components/Civic/Room/roomPresentation.js';
import { arrangement, fitText, insetBoxes, normalizeScene, pictureBox, stripBoxes } from './broadcastScenes.js';

export const broadcast = reactive({
    phase: 'idle', // idle | starting | live | stopping
    info: null, // what the server says about the broadcast
    error: null, // a sentence of the server
    errorKey: null, // or a line of c_zq_connect, for a fault this module found
    layout: 'grid', // grid | speaker | screen (the shared screen with one person in a corner)
    scene: null, // the scene on air: its title strip, name strip and picture choices (lib/broadcastScenes.js)
    muted: false, // sound off in the broadcast only; the call still hears the person
    seconds: 0,
});

/** A fault of this module: the page says it in the language of the person. */
const fault = (key) => Object.assign(new Error(key), { key });

let run = null; // everything that must be released at stop

const MIME = ['video/webm;codecs=h264,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

// The overlay picture of the scene on air. It is the person's own upload, read from this node.
let sceneImg = null;
let sceneImgUrl = null;

/**
 * Put a scene on air, or take the scene off with null. It works before and during a broadcast:
 * the next drawn frame uses it. pictureUrl is the person's overlay picture, or null when there is none.
 */
export function applyScene(scene, pictureUrl = null) {
    broadcast.scene = scene ? normalizeScene(scene) : null;
    if (broadcast.scene) broadcast.layout = broadcast.scene.layout;
    if (pictureUrl !== sceneImgUrl) {
        sceneImgUrl = pictureUrl;
        sceneImg = pictureUrl ? Object.assign(new Image(), { src: pictureUrl }) : null;
    }
}

/** A timer that keeps time in a hidden tab. Page timers slow to one a second there; a worker's do not. */
function ticker(ms, fn) {
    const src = `setInterval(() => postMessage(0), ${ms});`;
    const w = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
    w.onmessage = fn;
    return () => w.terminate();
}

/** Where each tile goes. Returns [{x, y, w, h}] for n tiles in a W by H picture. */
export function tiles(n, W, H, layout = 'grid', hasFeature = false) {
    if (n <= 0) return [];
    const gap = Math.round(Math.min(W, H) * 0.012);
    if ((layout === 'speaker' || hasFeature) && n > 1) {
        // One large tile and a strip of the others: along the bottom when wide, along the top when tall.
        const strip = Math.round((W >= H ? H : W) * 0.2);
        const big = { x: gap, y: W >= H ? gap : strip + gap * 2, w: W - gap * 2, h: H - strip - gap * 3 };
        const m = n - 1;
        const sw = Math.min(Math.round(strip * 16 / 9), Math.floor((W - gap * (m + 1)) / m));
        const y = W >= H ? H - strip - gap : gap;
        const left = Math.round((W - (sw * m + gap * (m - 1))) / 2);
        return [big, ...Array.from({ length: m }, (_, i) => ({ x: left + i * (sw + gap), y, w: sw, h: strip }))];
    }
    let cols = Math.ceil(Math.sqrt(n * (W / H) / (16 / 9)));
    cols = Math.max(1, Math.min(n, cols));
    const rows = Math.ceil(n / cols);
    const w = Math.floor((W - gap * (cols + 1)) / cols);
    const h = Math.floor((H - gap * (rows + 1)) / rows);
    return Array.from({ length: n }, (_, i) => {
        const r = Math.floor(i / cols);
        const inRow = r === rows - 1 ? n - cols * (rows - 1) : cols;
        const offset = Math.round((W - (inRow * w + (inRow + 1) * gap)) / 2);
        return { x: offset + gap + (i % cols) * (w + gap), y: gap + r * (h + gap), w, h };
    });
}

function drawFit(ctx, el, box, contain) {
    const vw = el.videoWidth, vh = el.videoHeight;
    if (!vw || !vh) return false;
    const scale = contain ? Math.min(box.w / vw, box.h / vh) : Math.max(box.w / vw, box.h / vh);
    const dw = vw * scale, dh = vh * scale;
    ctx.save();
    ctx.beginPath();
    ctx.rect(box.x, box.y, box.w, box.h);
    ctx.clip();
    ctx.drawImage(el, box.x + (box.w - dw) / 2, box.y + (box.h - dh) / 2, dw, dh);
    ctx.restore();
    return true;
}

async function post(url, body, json = true, method = 'POST') {
    const r = await fetch(url, {
        method, credentials: 'same-origin', body: json ? JSON.stringify(body ?? {}) : body,
        headers: { 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', ...(json ? { 'Content-Type': 'application/json' } : { 'Content-Type': 'application/octet-stream' }) },
    });
    if (!r.ok) {
        const e = new Error((await r.json().catch(() => ({}))).message || `HTTP ${r.status}`);
        e.status = r.status;
        throw e;
    }
    return r.status === 204 ? null : r.json();
}

/**
 * The picture and the sound of the room as one stream. close() releases it, after the recorder has stopped.
 * onAir: the arrangement, the scene and the sound switch of the broadcast apply. Without it everyone is in a grid.
 */
export function roomPicture({ W, H, participants, nameOf, screenWord = '', onAir = true, fps = 30 }) {
    const canvas = Object.assign(document.createElement('canvas'), { width: W, height: H });
    const ctx = canvas.getContext('2d', { alpha: false });
    const videos = new Map(); // MediaStreamTrack id -> <video>
    const videoFor = (track) => {
        const mst = track?.mediaStreamTrack;
        if (!mst) return null;
        if (!videos.has(mst.id)) {
            const el = Object.assign(document.createElement('video'), { muted: true, playsInline: true, srcObject: new MediaStream([mst]) });
            el.play().catch(() => {});
            videos.set(mst.id, el);
        }
        return videos.get(mst.id);
    };

    const audio = new (window.AudioContext || window.webkitAudioContext)();
    const mix = audio.createGain();
    const dest = audio.createMediaStreamDestination();
    mix.connect(dest);
    const hum = audio.createConstantSource(); // keeps the sound track running when nobody speaks
    const quiet = audio.createGain();
    quiet.gain.value = 0;
    hum.connect(quiet).connect(dest);
    hum.start();
    const wired = new Map(); // MediaStreamTrack id -> source node
    const syncAudio = (people) => {
        const want = new Map();
        for (const p of people) for (const t of [p.audioTrack, p.screenAudioTrack]) if (t?.mediaStreamTrack) want.set(t.mediaStreamTrack.id, t.mediaStreamTrack);
        for (const [id, mst] of want) if (!wired.has(id)) { const n = audio.createMediaStreamSource(new MediaStream([mst])); n.connect(mix); wired.set(id, n); }
        for (const [id, n] of wired) if (!want.has(id)) { n.disconnect(); wired.delete(id); }
    };

    const draw = () => {
        const people = participants() ?? [];
        syncAudio(people);
        if (onAir) mix.gain.value = broadcast.muted ? 0 : 1;
        // Work row W-1119: the screen of a person comes before a stream of another tool. A stream is no person with a tile.
        const isStream = (p) => isStreamIdentity(p.identity);
        const seated = people.filter((p) => !isStream(p));
        const screen = seated.find((p) => p.screenTrack) ?? people.find((p) => p.screenTrack);
        const items = [];
        if (screen) items.push({ el: videoFor(screen.screenTrack), contain: true, label: [nameOf(screen.identity, screen), isStream(screen) ? null : screenWord].filter(Boolean).join(' · ') });
        const speaking = seated.find((p) => p.isSpeaking);
        // The scene decides the arrangement. With a shared screen, the screen layout shows the screen and one person in a corner.
        const sc = onAir ? broadcast.scene : null;
        const strips = stripBoxes(sc, W, H);
        const top = strips.title ? strips.title.h : 0; // the people are drawn under the title strip
        const how = arrangement(onAir ? broadcast.layout : 'grid', Boolean(screen));
        const ordered = how === 'inset' ? [speaking ?? (isStream(screen) ? seated[0] : screen)].filter(Boolean)
            : how === 'speaker' && speaking && !screen ? [speaking, ...seated.filter((p) => p !== speaking)] : seated;
        for (const p of ordered) items.push({ el: videoFor(p.videoTrack), contain: false, label: nameOf(p.identity, p), speaking: p.isSpeaking });
        ctx.fillStyle = '#0b0f17';
        ctx.fillRect(0, 0, W, H);
        const boxes = (how === 'inset' ? insetBoxes(W, H - top) : tiles(items.length, W, H - top, how, Boolean(screen))).map((b) => ({ ...b, y: b.y + top }));
        const fs = Math.max(14, Math.round(Math.min(W, H) * 0.028));
        items.forEach((it, i) => {
            const b = boxes[i];
            ctx.fillStyle = '#161d2b';
            ctx.fillRect(b.x, b.y, b.w, b.h);
            if (!(it.el && drawFit(ctx, it.el, b, it.contain))) {
                ctx.fillStyle = '#93a0b8';
                ctx.font = `600 ${Math.round(Math.min(b.w, b.h) * 0.18)}px system-ui, sans-serif`;
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText((it.label || '?').replace(/^@/, '').slice(0, 2).toUpperCase(), b.x + b.w / 2, b.y + b.h / 2);
            }
            if (it.speaking) { ctx.strokeStyle = '#34d399'; ctx.lineWidth = 4; ctx.strokeRect(b.x + 2, b.y + 2, b.w - 4, b.h - 4); }
            ctx.font = `500 ${b.h < H / 3 ? Math.round(fs * 0.8) : fs}px system-ui, sans-serif`;
            ctx.textAlign = 'left';
            ctx.textBaseline = 'bottom';
            const text = it.label ?? '';
            const tw = ctx.measureText(text).width;
            ctx.fillStyle = 'rgba(0,0,0,.55)';
            ctx.fillRect(b.x, b.y + b.h - fs * 1.6, Math.min(b.w, tw + fs), fs * 1.6);
            ctx.fillStyle = '#fff';
            ctx.fillText(text, b.x + fs / 2, b.y + b.h - fs * 0.35, b.w - fs);
        });
        if (strips.title) {
            const b = strips.title;
            ctx.fillStyle = 'rgba(11,15,23,.88)';
            ctx.fillRect(b.x, b.y, b.w, b.h);
            ctx.font = `600 ${b.font}px system-ui, sans-serif`;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = '#fff';
            ctx.fillText(fitText(sc.title, b.w - b.h, (s) => ctx.measureText(s).width), b.x + b.w / 2, b.y + b.h / 2);
        }
        if (strips.lower) {
            const b = strips.lower;
            const pad = Math.round(b.nameFont * 0.6);
            ctx.textAlign = 'left';
            ctx.textBaseline = 'middle';
            ctx.font = `700 ${b.nameFont}px system-ui, sans-serif`;
            const name = fitText(sc.lower_name, b.w - pad * 2, (s) => ctx.measureText(s).width);
            let wide = ctx.measureText(name).width;
            ctx.font = `500 ${b.noteFont}px system-ui, sans-serif`;
            const note = b.note ? fitText(sc.lower_note, b.w - pad * 2, (s) => ctx.measureText(s).width) : '';
            wide = Math.max(wide, ctx.measureText(note).width) + pad * 2;
            // The strip is as wide as its text needs, with a colored bar at its start.
            ctx.fillStyle = 'rgba(11,15,23,.88)';
            ctx.fillRect(b.x, b.y, wide, b.h);
            ctx.fillStyle = '#34d399';
            ctx.fillRect(b.x, b.y, Math.max(3, Math.round(pad / 4)), b.h);
            ctx.fillStyle = '#cbd5e1';
            if (note) ctx.fillText(note, b.x + pad, b.y + b.h * 0.74);
            ctx.fillStyle = '#fff';
            ctx.font = `700 ${b.nameFont}px system-ui, sans-serif`;
            ctx.fillText(name, b.x + pad, b.y + b.h * (note ? 0.34 : 0.5));
        }
        if (sc?.picture && sceneImg?.complete && sceneImg.naturalWidth) {
            const b = pictureBox(sc, W, H, sceneImg.naturalWidth, sceneImg.naturalHeight, how === 'inset');
            if (b) ctx.drawImage(sceneImg, b.x, b.y, b.w, b.h);
        }
        for (const [id, el] of videos) if (el.srcObject.getTracks()[0]?.readyState === 'ended') { el.srcObject = null; videos.delete(id); }
    };
    draw();
    const rest = ticker(1000 / fps, draw);
    const stream = new MediaStream([...canvas.captureStream(fps).getVideoTracks(), ...dest.stream.getAudioTracks()]);
    const close = () => {
        rest();
        stream.getTracks().forEach((t) => t.stop());
        audio.close().catch(() => {});
        videos.forEach((el) => { el.srcObject = null; });
    };
    return { stream, audio, close };
}

/** A public room is named with its jurisdiction, so the node can check that the person may enter it. */
export async function listBroadcasts(room, jurisdictionId = null) {
    const q = new URLSearchParams({ room: room ?? '' });
    if (jurisdictionId) q.set('jurisdiction_id', jurisdictionId);
    const r = await fetch(`/broadcasts?${q}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error(`HTTP ${r.status}`);
    return r.json();
}

export const endBroadcast = (id) => post(`/broadcasts/${id}/stop`);

/** Work row W-0545: the host lets a person broadcast the room again. */
export const allowBroadcast = (refusalId) => post(`/broadcasts/refusals/${refusalId}`, null, true, 'DELETE');

// Work row W-0545, between two boxes. A person asks the host of a room that another box holds (its room id, or the address of its page), or takes the question back.
export const askCohost = (room) => post('/broadcasts/cohosts', { room });
export const listCohosts = async () => {
    const r = await fetch('/broadcasts/cohosts', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error('list');
    return r.json();
};
export const withdrawCohost = (id) => post(`/broadcasts/cohosts/${id}`, null, true, 'DELETE');
// The host of a room of this box allows or refuses a person of another box, and ends that person's broadcast.
export const decideCohost = (id, allow) => post(`/broadcasts/cohosts/${id}/${allow ? 'allow' : 'refuse'}`);
export const endCohost = (id) => post(`/broadcasts/cohosts/${id}/end`);

/**
 * @param {object} o
 * @param {() => Array} o.participants  the call's people (useVoiceRoom view models, LiveKit tracks)
 * @param {(identity: string, p: object) => string} o.nameOf
 */
export async function startBroadcast({ room, jurisdictionId = null, title, accounts, onNode, framing, participants, nameOf, existingId = null, sceneId = null, screenWord = '' }) {
    if (broadcast.phase !== 'idle') return;
    broadcast.phase = 'starting';
    broadcast.error = null;
    broadcast.errorKey = null;
    broadcast.seconds = 0;
    const release = [];
    try {
        const mime = MIME.find((m) => window.MediaRecorder?.isTypeSupported(m));
        if (!mime) throw fault('br_no_recorder');
        // Lane scheduled-stream (W-0645): a broadcast a schedule started already exists. This browser sends its picture.
        const { broadcast: info } = existingId
            ? await fetch(`/broadcasts/${existingId}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((r) => { if (!r.ok) throw fault('br_no_schedule'); return r.json(); })
            : await post('/broadcasts', { room, jurisdiction_id: jurisdictionId, title, accounts, on_node: onNode, framing });
        broadcast.info = info;
        if (sceneId) {
            // The scene of the schedule goes on air. Without it the scene that is on stays.
            const d = await fetch('/broadcasts/scenes', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((r) => (r.ok ? r.json() : null)).catch(() => null);
            const scene = d?.scenes?.find((x) => x.id === sceneId);
            if (scene) applyScene(scene, d.picture?.url ?? null);
        }

        // The stream server makes the pipe within a few seconds. The first piece carries the header, so wait for it.
        for (let i = 0; i < 20; i++) {
            const s = await fetch(`/broadcasts/${info.id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((r) => r.json());
            if (s.broadcast?.relay_ready) break;
            if (i === 19) throw fault('br_no_server');
            await new Promise((ok) => setTimeout(ok, 1000));
        }

        const W = info.width, H = info.height;
        const { stream, close } = roomPicture({ W, H, participants, nameOf, screenWord });
        const rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: Math.round(W * H * 4.5), audioBitsPerSecond: 160000 });
        let chain = Promise.resolve();
        let failures = 0;
        rec.ondataavailable = (e) => {
            if (!e.data?.size) return;
            // In order, one at a time: the pieces are one continuous file.
            chain = chain.then(async () => {
                for (let attempt = 0; attempt < 3; attempt++) {
                    try { await post(`/broadcasts/${info.id}/chunk`, e.data, false); failures = 0; return; }
                    catch (err) {
                        if (err.status === 410 || err.status === 404) {
                            // After the person's own Stop a piece that was on its way is refused too. That is no fault and no notice.
                            if (refusalIsNews(run, info.id)) { broadcast.errorKey = 'br_ended'; stopBroadcast(true); }
                            return;
                        }
                        await new Promise((ok) => setTimeout(ok, 500));
                    }
                }
                if (++failures >= 5) { broadcast.errorKey = 'br_box_stopped'; stopBroadcast(); }
            });
        };
        rec.start(1000);
        const clock = setInterval(() => { broadcast.seconds += 1; }, 1000);
        release.push(() => clearInterval(clock), () => { try { rec.state !== 'inactive' && rec.stop(); } catch { /* already stopped */ } }, close);
        run = { id: info.id, release };
        broadcast.phase = 'live';
    } catch (e) {
        release.forEach((f) => f());
        // A scheduled broadcast is not ended here: the schedule notes the missing picture and tries again.
        if (broadcast.info?.id && !existingId) endBroadcast(broadcast.info.id).catch(() => {});
        // A sentence of the server is shown as it is. Every other fault has a line of its own.
        broadcast.error = e.status && !/^HTTP /.test(e.message) ? e.message : null;
        broadcast.errorKey = broadcast.error ? null : (e.key ?? 'br_no_start');
        broadcast.info = null;
        broadcast.phase = 'idle';
    }
}

/**
 * The box refused a piece because the broadcast is ended. It is news only while this page still
 * sends that broadcast (another person ended it, or the box closed it). `current` is what this
 * page sends now, or null after its own Stop.
 */
export function refusalIsNews(current, id) {
    return Boolean(current) && current.id === id;
}

export async function stopBroadcast(alreadyEnded = false) {
    if (!run) { broadcast.phase = 'idle'; return; }
    const { id, release } = run;
    run = null;
    broadcast.phase = 'stopping';
    release.forEach((f) => { try { f(); } catch { /* keep releasing */ } });
    if (!alreadyEnded) await endBroadcast(id).catch(() => {});
    broadcast.info = null;
    broadcast.phase = 'idle';
}

export const isBroadcasting = () => broadcast.phase === 'live' || broadcast.phase === 'starting';
