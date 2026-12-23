#!/usr/bin/env node
/* tour_sound.mjs - the desk keeps the sound of a box while a tour is recorded (guide videos, work row W-1024).
 *
 * The voice of a guide comes out of the display browser of the box. This file does not listen to a
 * room and opens no microphone: it reads the sound the box sends to one sink (the monitor of that
 * sink), over SSH, and writes it to a file on the desk as plain samples (16 bit, one channel).
 * tour_screen.mjs --record takes the part of each guide from that file while the run goes on.
 *
 *   on the box   a sink the display browser plays into (a silent one keeps the room quiet):
 *                pw-cli create-node adapter '{ factory.name=support.null-audio-sink node.name=guidevideo media.class=Audio/Sink object.linger=true audio.position=[FL,FR] monitor.channel-volumes=true }'
 *                and the display started with PULSE_SINK=guidevideo
 *   on the desk  node scripts/ops/fleet/tour_sound.mjs --out run.s16le --sink guidevideo -- ssh -o BatchMode=yes <box>
 *                It prints one JSON line when the first sound came: { "ok": true, "start_ms": ..., "rate": 16000 }.
 *                Give these to the runner: --sound run.s16le --sound-start <start_ms> --sound-rate 16000
 *   at the end   stop this file (Ctrl+C, or end its process). The command on the box ends with the SSH session.
 *
 * Options
 *   --out <file>   the sound file on the desk
 *   --sink <name>  the name of the sink on the box (letters, digits, dot, dash, underscore)
 *   --rate <n>     samples a second (16000)
 *   -- <command>   the SSH command of the box, as one command with its options
 *
 * The start moment is the desk clock at the first samples, less the time those samples hold. So the
 * clock of the box is not used, and a box with a wrong clock still gives videos in step with their sound.
 */
import { spawn } from 'node:child_process';
import { createWriteStream } from 'node:fs';
import { pathToFileURL } from 'node:url';

export function parseSoundArgs(argv) {
    const o = { out: '', sink: '', rate: 16000, ssh: [] };
    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--') { o.ssh = argv.slice(i + 1); break; }
        const name = argv[i].replace(/^--/, '');
        if (!argv[i].startsWith('--') || !['out', 'sink', 'rate'].includes(name)) throw new Error(`unknown option ${argv[i]}`);
        const value = argv[++i];
        if (value === undefined) throw new Error(`--${name} needs a value`);
        o[name] = name === 'rate' ? Number(value) : value;
    }
    if (!o.out) throw new Error('--out names the sound file');
    if (!/^[A-Za-z0-9._-]{1,64}$/.test(o.sink)) throw new Error('--sink is the name of the sink on the box');
    if (!(o.rate >= 8000 && o.rate <= 48000 && Number.isInteger(o.rate))) throw new Error('--rate is from 8000 to 48000');
    if (!o.ssh.length) throw new Error('give the SSH command of the box after --');
    return o;
}

/** The command that runs on the box: the monitor of one sink, as plain samples to the SSH session. */
export const boxCommand = o => `XDG_RUNTIME_DIR=/run/user/$(id -u) exec pw-record -P '{ stream.capture.sink=true }' --target ${o.sink} --raw --format s16 --rate ${o.rate} --channels 1 -`;

/** The moment the sound starts: the clock at the first samples, less the time those samples hold. */
export const startOf = (now, bytes, rate) => Math.round(now - (bytes / 2 / rate) * 1000);

async function main() {
    let o;
    try { o = parseSoundArgs(process.argv.slice(2)); } catch (e) { console.log(JSON.stringify({ ok: false, error: e.message })); return 2; }
    const child = spawn(o.ssh[0], [...o.ssh.slice(1), boxCommand(o)], { stdio: ['ignore', 'pipe', 'inherit'] });
    const file = createWriteStream(o.out);
    let first = true;
    child.stdout.on('data', chunk => {
        if (first) { first = false; console.log(JSON.stringify({ ok: true, start_ms: startOf(Date.now(), chunk.length, o.rate), rate: o.rate, out: o.out })); }
        file.write(chunk);
    });
    const stop = () => { try { child.kill(); } catch { /* it ended already */ } };
    process.on('SIGINT', stop);
    process.on('SIGTERM', stop);
    return new Promise(resolve => child.on('close', code => file.end(() => {
        if (first) console.log(JSON.stringify({ ok: false, error: 'no sound came from the box' }));
        resolve(first ? 1 : code ?? 0);
    })));
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main().then(c => { process.exitCode = c; }, e => { console.log(JSON.stringify({ ok: false, error: e.message })); process.exitCode = 1; });
