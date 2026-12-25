// node --test tests/js/boxPortsAndRights.test.mjs
//
// Lane sec-box (W-0659, W-0661). The ports and the container rights of the node, read from the
// compose files as text. Docker-free and network-free.
//
// THE ENTRY LIST below is every port any compose file publishes, with its scope:
//   local    only this node needs it: the host side must bind 127.0.0.1 by default
//   network  people or other nodes reach it by design
//   dev      the developer server (profile dev); off on an installed box
// A port that a compose file publishes and this list does not name fails the test, so a later
// change that publishes the database, the cache or a box service cannot pass unseen.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (f) => readFileSync(path.join(root, f), 'utf8');

const COMPOSE_FILES = [
    'docker-compose.yml',
    'docker-compose.public.yml',
    'docker-compose.ha.yml',
    'docker-compose.headscale.yml',
    'docker-compose.voice-assistant.yml',
    'docker-compose.voice-local.yml',
    'docker-compose.livekit-host.yml',
];

// [file, service, container port, scope, what it is]
export const ENTRY_PORTS = [
    ['docker-compose.yml', 'nginx', '80', 'network', 'the web server of the node'],
    ['docker-compose.yml', 'postgres', '5432', 'local', 'the database'],
    ['docker-compose.yml', 'matrix', '8008', 'local', 'raw Synapse; nginx serves /_matrix/ to browsers'],
    ['docker-compose.yml', 'mas', '8080', 'network', 'the chat sign-in pages a browser opens (MAS issuer)'],
    ['docker-compose.yml', 'mediamtx', '1935', 'network', 'the stream server; the app approves each sender and reader'],
    ['docker-compose.yml', 'livekit', '7880', 'network', 'voice and video signalling'],
    ['docker-compose.yml', 'livekit', '7881', 'network', 'voice and video media over TCP'],
    ['docker-compose.yml', 'livekit', '7882/udp', 'network', 'voice and video media over UDP'],
    ['docker-compose.yml', 'tlsproxy', '443', 'network', 'the TLS front of a LAN rig (profile tls)'],
    ['docker-compose.yml', 'tlsproxy', '7443', 'network', 'secure voice signalling of a LAN rig (profile tls)'],
    ['docker-compose.yml', 'relay', '${RELAY_PORT:-51820}/udp', 'network', 'the relay tunnel (profile relay)'],
    ['docker-compose.yml', 'relay', '8443/tcp', 'network', 'public TLS of the boxes this box relays for, passed on unopened (profile relay)'],
    // W-1112: the pages of the program have no port of their own here; they answer behind the TLS front.
    ['docker-compose.yml', 'meeting', '3478/udp', 'network', 'the meeting point of the private network: how two boxes find their direct way (profile meeting)'],
    ['docker-compose.yml', 'entry-pass', '8443/tcp', 'network', 'public TLS of the linked boxes that come in through this box, passed on unopened (profile entry)'],
    // W-0497: the name server of the box. It answers for its own zone only.
    ['docker-compose.yml', 'names', '5353/udp', 'network', 'DNS answers about the zone of this box (profile names)'],
    ['docker-compose.yml', 'names', '5353/tcp', 'network', 'DNS answers about the zone of this box over TCP (profile names)'],
    ['docker-compose.yml', 'vite', '5173', 'dev', 'the developer server (profile dev)'],
    // Lane home-shares (W-0729): bound to the home network address of the box; 127.0.0.1 until the operator sets it.
    ['docker-compose.yml', 'folders', '445', 'network', 'the home file share (profile folders)'],
    ['docker-compose.yml', 'mail', '25', 'network', 'incoming mail from other mail servers (profile mail); port 25 must face the internet'],
    ['docker-compose.yml', 'mail', '2465', 'network', 'the mail path of a linked box (profile mail); it opens only for a certificate this box knows'],
    ['docker-compose.yml', 'mail', '2525', 'network', 'incoming mail that a relay service hands on (profile mail); the same rules as port 25'],
    ['docker-compose.public.yml', 'edge', '80', 'network', 'certificate challenge and redirect to https'],
    ['docker-compose.public.yml', 'edge', '443', 'network', 'the public front of the node'],
    ['docker-compose.public.yml', 'edge', '443/udp', 'network', 'the public front over HTTP/3'],
    ['docker-compose.public.yml', 'edge', '8448', 'network', 'Matrix federation between homeservers'],
    ['docker-compose.ha.yml', 'haproxy', '5432', 'local', 'the cluster database, writes'],
    ['docker-compose.ha.yml', 'haproxy', '5433', 'local', 'the cluster database, reads'],
    ['docker-compose.ha.yml', 'haproxy', '7000', 'local', 'the cluster dashboard'],
    ['docker-compose.headscale.yml', 'headscale', '8080', 'local', 'the mesh coordinator, reached through a tunnel'],
    ['docker-compose.voice-assistant.yml', 'whisper', '10300', 'local', 'speech to text'],
    ['docker-compose.voice-assistant.yml', 'whisper-live', '10300', 'local', 'live speech to text'],
    ['docker-compose.voice-assistant.yml', 'piper', '10200', 'local', 'text to speech'],
    ['docker-compose.voice-local.yml', 'livekit', '7880', 'local', 'voice test on one Windows machine'],
    ['docker-compose.voice-local.yml', 'livekit', '7881', 'local', 'voice test on one Windows machine'],
    ['docker-compose.voice-local.yml', 'livekit', '7882/udp', 'local', 'voice test on one Windows machine'],
    ['docker-compose.livekit-host.yml', 'redis_queue', '6379', 'local', 'the queue, for a call server on the host network (calls by telephone, W-1118, and streams into calls, W-1119)'],
];

// The services that hold data or run the queue. None of them may face the network.
const NEVER_NETWORK = ['postgres', 'redis', 'redis_queue', 'haproxy', 'etcd', 'patroni1', 'patroni2', 'matrix', 'whisper', 'whisper-live', 'piper', 'headscale'];

// The service blocks of one compose file: name -> { lines, ports: [raw spec], comments }.
function services(file) {
    const lines = read(file).split(/\r?\n/);
    const out = new Map();
    let inServices = false;
    let cur = null;
    let inPorts = false;
    for (const line of lines) {
        if (/^[a-z_][a-z0-9_-]*:/.test(line)) {
            inServices = line.startsWith('services:');
            cur = null;
            continue;
        }
        if (!inServices) continue;
        const m = line.match(/^ {2}([a-z0-9_-]+):\s*$/);
        if (m) {
            cur = { name: m[1], lines: [], ports: [] };
            out.set(m[1], cur);
            inPorts = false;
            continue;
        }
        if (!cur) continue;
        cur.lines.push(line);
        if (/^ {4}[a-z_]+:/.test(line)) {
            inPorts = /^ {4}ports:/.test(line) && !/!reset/.test(line);
            continue;
        }
        if (inPorts) {
            const p = line.match(/^ {6}-\s*"?([^"#]+?)"?\s*(#.*)?$/);
            if (p) cur.ports.push(p[1].trim());
        }
    }
    return out;
}

// "host side : container side" of a short port spec. The container side is the last part,
// with its protocol; the host side is everything before it.
function split(spec) {
    const proto = spec.match(/\/(udp|tcp)$/) ? spec.slice(spec.lastIndexOf('/')) : '';
    const body = proto ? spec.slice(0, -proto.length) : spec;
    // The container side can itself be a ${VAR:-n} expression (the relay).
    const m = body.match(/^(.*):(\$\{[^}]+\}|\d+)$/);
    assert.ok(m, `a port spec that cannot be read: ${spec}`);
    return { host: m[1], container: m[2] + proto };
}

const all = [];
for (const file of COMPOSE_FILES) {
    for (const [name, svc] of services(file)) {
        for (const spec of svc.ports) all.push({ file, name, spec, ...split(spec) });
    }
}

test('the parser finds the database and the web server', () => {
    assert.ok(all.some((p) => p.name === 'postgres' && p.container === '5432'));
    assert.ok(all.some((p) => p.name === 'nginx' && p.container === '80'));
});

test('every published port is in the entry list', () => {
    for (const p of all) {
        const row = ENTRY_PORTS.find(([f, s, c]) => f === p.file && s === p.name && c === p.container);
        assert.ok(row, `${p.file} ${p.name} publishes ${p.spec}, which the entry list does not name`);
    }
    for (const [f, s, c] of ENTRY_PORTS) {
        assert.ok(all.some((p) => p.file === f && p.name === s && p.container === c), `the entry list names ${f} ${s} ${c}, which no file publishes`);
    }
});

test('a port for this node only binds the local address by default', () => {
    for (const p of all) {
        const row = ENTRY_PORTS.find(([f, s, c]) => f === p.file && s === p.name && c === p.container);
        if (!row || row[3] !== 'local') continue;
        assert.ok(p.host.includes('127.0.0.1'), `${p.file} ${p.name} ${p.spec} must bind 127.0.0.1`);
        // The address may come from a variable; its default is the local address.
        assert.ok(!/\$\{[A-Z_]+\}/.test(p.host.replace(/\$\{[A-Z_]+:-[^}]*\}/g, '')), `${p.spec}: a variable without a local default`);
    }
});

test('the database, the cache, the queue and the speech services never face the network', () => {
    for (const p of all) {
        if (!NEVER_NETWORK.includes(p.name)) continue;
        assert.ok(p.host.includes('127.0.0.1'), `${p.file} ${p.name} publishes ${p.spec} to the network`);
    }
    // The cache and the queue publish no port at all.
    const base = services('docker-compose.yml');
    assert.deepEqual(base.get('redis').ports, []);
    assert.deepEqual(base.get('redis_queue').ports, []);
});

test('no container is privileged, shares the host, or holds the Docker socket', () => {
    for (const file of COMPOSE_FILES) {
        for (const [name, svc] of services(file)) {
            const text = svc.lines.join('\n');
            assert.ok(!/^\s+privileged:\s*true/m.test(text), `${file} ${name} is privileged`);
            assert.ok(!/docker\.sock|containerd\.sock/.test(text), `${file} ${name} mounts a container socket`);
            assert.ok(!/^\s+(pid|ipc|userns_mode):\s*["']?host/m.test(text), `${file} ${name} shares a host namespace`);
            assert.ok(!/^\s+-\s*["']?\/(etc|proc|sys|dev|boot|root|usr|var\/run|run)(\/[^:]*)?:[^:]+["']?\s*$/m.test(text), `${file} ${name} mounts a host system path writable`);
            if (/^\s+network_mode:\s*host/m.test(text)) {
                assert.equal(file, 'docker-compose.livekit-host.yml', `${file} ${name} uses the host network`);
            }
            const caps = text.match(/^ {4}cap_add:\s*\n((?: {6}-.*\n?)*)/m);
            if (caps) {
                assert.equal(name, 'relay', `${file} ${name} adds a capability`);
                assert.deepEqual(caps[1].trim().split(/\n/).map((l) => l.replace(/^\s*-\s*/, '').trim()), ['NET_ADMIN']);
            }
            const user = text.match(/^ {4}user:\s*"?([^"\n]+)"?/m);
            if (user && /^(0|root)(:|$)/.test(user[1])) {
                assert.equal(name, 'tunnel', `${file} ${name} runs as root by its own setting`);
            }
        }
    }
});

test('every base service but the relay sets no-new-privileges', () => {
    for (const file of ['docker-compose.yml', 'docker-compose.public.yml', 'docker-compose.voice-assistant.yml', 'docker-compose.headscale.yml']) {
        for (const [name, svc] of services(file)) {
            if (name === 'relay') continue;
            assert.ok(svc.lines.join('\n').includes('no-new-privileges:true'), `${file} ${name} has no no-new-privileges`);
        }
    }
});

test('the installers write the database port on the local address', () => {
    for (const f of ['deploy.sh', 'deploy.ps1']) {
        const writes = read(f).split(/\r?\n/).filter((l) => /POSTGRES_HOST_PORT"?\s+"/.test(l));
        assert.ok(writes.length > 0, `${f} writes no database port`);
        for (const w of writes) assert.ok(w.includes('127.0.0.1:'), `${f}: ${w.trim()}`);
    }
    for (const l of read('.env.example').split(/\r?\n/)) {
        const m = l.match(/^\s*(POSTGRES_HOST_PORT|MATRIX_HOST_PORT)=(.*)$/);
        if (m) assert.ok(m[2].startsWith('127.0.0.1:'), `.env.example ${m[1]}=${m[2]}`);
    }
});

test('no installer or image pipes a download into a shell', () => {
    const pipe = /(curl|wget|irm|iwr|Invoke-WebRequest|Invoke-RestMethod)[^|\n]*\|\s*(ba|z)?sh\b|\|\s*iex\b/;
    for (const f of ['get-started.sh', 'get-started.ps1', 'deploy.sh', 'deploy.ps1', 'README.md', 'docker/php/Dockerfile', 'docker/etl/Dockerfile', 'docker/patroni/Dockerfile', 'scripts/install-kiosk-display.sh']) {
        read(f).split(/\r?\n/).forEach((l, i) => assert.ok(!pipe.test(l), `${f}:${i + 1} pipes a download into a shell: ${l.trim()}`));
    }
});

test('the display installer makes an account with no shell and writes the browser rules', () => {
    let s = read('scripts/install-kiosk-display.sh');
    assert.ok(/useradd [^\n]*--shell "\$no_shell"/.test(s), 'the display account gets no login shell');
    assert.ok(!/useradd [^\n]*--shell \/bin\/(ba)?sh/.test(s), 'the display account must not get a shell');
    // The rules are written by kiosk/browser-policy.sh, which the installer and the display service run.
    const p = read('kiosk/browser-policy.sh');
    assert.ok(s.includes('kiosk/browser-policy.sh') && /ExecStartPre=-\+\/bin\/sh \$POLICY_LIB/.test(s), 'the installer and the service run the writer of the rules');
    assert.ok(p.includes('"DeveloperToolsAvailability": $tools') && /\ntools=2\n/.test(p), 'the developer tools are off by default');
    // Operator ruling 2026-12-23: the rule is off only for a valid desk tool port from the settings file under /etc.
    assert.ok(/if drive_port_valid "\$port"; then tools=1; else port=""; fi/.test(p), 'the developer tools are allowed only for a valid port');
    assert.equal((p.match(/tools=1/g) || []).length, 1, 'one place allows the developer tools');
    assert.ok(!/\$HOME|XDG_CONFIG_HOME|\$\{?KIOSK_DRIVE_PORT/.test(p), 'the writer reads no file of the display account and no port from the environment');
    s = p;
    for (const rule of ['"PrintingEnabled": false', '"DownloadRestrictions": 3', '"AllowFileSelectionDialogs": false', '"file://*"', '"view-source:*"']) {
        assert.ok(s.includes(rule), `the browser rules hold ${rule}`);
    }
});

// The box services take fixed argument lists. No caller text reaches a shell, except the
// owner's own `box_admin.py run`, which the website cannot reach.
const BOX_FILES = [
    'device-control/device_control.py', 'device-control/removable.py', 'device-control/pairing.py', 'device-control/drive_files.py',
    'host-admin/box_admin.py',
    ...['apps', 'audio', 'loop', 'sounds', 'screen', 'wyoming', 'rooms', 'notices', 'modes', 'pair', 'speaker', 'voices', 'wakewords', 'config', 'failures', 'listening']
        .map((m) => `voice-assistant/statecraft_voice/${m}.py`),
];

test('the box services never start a shell with caller text', () => {
    for (const f of BOX_FILES) {
        const src = read(f);
        assert.ok(!/shell\s*=\s*True/.test(src), `${f} uses shell=True`);
        assert.ok(!/os\.(system|popen)\s*\(/.test(src), `${f} uses os.system or os.popen`);
        const shells = src.split(/\r?\n/).filter((l) => /\[\s*"(ba)?sh"\s*,\s*"-c"/.test(l));
        if (f === 'host-admin/box_admin.py') {
            assert.equal(shells.length, 1, 'box_admin has exactly one shell: the owner run verb');
        } else {
            assert.deepEqual(shells, [], `${f} starts a shell`);
        }
    }
    // The website reaches box_admin only through the lab verbs.
    const host = read('app/Services/Admin/Lab/HostBoxAdmin.php');
    assert.ok(/\$script,\s*'lab'\]/.test(host), 'HostBoxAdmin always passes the lab verb');
});

test('the device service refuses every call when its token file is empty', () => {
    const src = read('device-control/device_control.py');
    assert.ok(/if not want or not hmac\.compare_digest/.test(src), 'an empty token never matches');
});
