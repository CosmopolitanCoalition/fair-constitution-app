#!/usr/bin/env python3
"""A small stand-in for a UniFi Network controller, to test the Machines and network page with no real controller.

It is not a UniFi program. It answers the calls the node makes, with the paths and field names of
the official document of the UniFi Network API, version 10.1.68
(https://apidoc-cdn.ui.com/network/v10.1.68/integration.json):

  GET {prefix}/integration/v1/sites
  GET {prefix}/integration/v1/sites/{site}/devices            no uplink in the list, as in the document
  GET {prefix}/integration/v1/sites/{site}/devices/{device}   the detail, with uplink.deviceId
  GET {prefix}/integration/v1/sites/{site}/clients            uplinkDeviceId, and no network name

and two older site calls that the document does not hold (their fields are as the node expects them):

  GET {prefix}/api/s/default/stat/health
  GET {prefix}/api/s/default/stat/sta                         off with "old off": then it answers 401

The network is made up: 1 gateway, 1 switch, 3 access points, 6 clients. Python standard library only.

  unifi_controller.py serve [--port 8443] [--cert cert.pem --key key.pem] [--self-hosted]
      The key it accepts is read from the file named in STANDIN_KEY_FILE. It is never printed.
      The prefix is /proxy/network, as on a UniFi console. --self-hosted serves without a prefix,
      and answers any other path with a web page, as the self-hosted program does.
  unifi_controller.py ctl <words>      changes the state of the running stand-in (the file STANDIN_STATE)
      down "<device>" | up "<device>" | busy "<device>" | move "<client>" "<access point>"
      wan up|down | old on|off | join "<client>" | leave "<client>" | show
  unifi_controller.py dump <path>      prints the answer for one path, with no key and no server
"""
import hmac
import json
import os
import re
import ssl
import sys
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

PREFIX = '/proxy/network'
STATE = os.environ.get('STANDIN_STATE', '/tmp/unifi-standin-state.json')


def made(name):
    """A fixed made-up id for a name, in the UUID form the document asks for."""
    return str(uuid.uuid5(uuid.NAMESPACE_DNS, name + '.unifi-standin.example'))


SITE = made('site')
# name, model, MAC address, IP address, features, interfaces, the device it is connected to
DEVICES = [
    ('Gateway', 'UXG Lite', '02:00:5e:00:00:01', '192.0.2.1', ['gateway', 'switching'], ['ports'], None),
    ('Main switch', 'USW Lite 8 PoE', '02:00:5e:00:00:02', '192.0.2.2', ['switching'], ['ports'], 'Gateway'),
    ('Hall access point', 'U6 Lite', '02:00:5e:00:00:03', '192.0.2.3', ['accessPoint'], ['radios'], 'Main switch'),
    ('Kitchen access point', 'U6 Lite', '02:00:5e:00:00:04', '192.0.2.4', ['accessPoint'], ['radios'], 'Main switch'),
    ('Garden access point', 'U6 Mesh', '02:00:5e:00:00:05', '192.0.2.5', ['accessPoint'], ['radios'], 'Main switch'),
]
# name, MAC address, IP address, the device it is on, Wi-Fi name (None = wired), signal in dBm
CLIENTS = [
    ('Phone', '02:00:5e:00:01:01', '192.0.2.101', 'Hall access point', 'Home', -58),
    ('Tablet', '02:00:5e:00:01:02', '192.0.2.102', 'Kitchen access point', 'Home', -63),
    ('Laptop', '02:00:5e:00:01:03', '192.0.2.103', 'Hall access point', 'Home', -49),
    ('Garden camera', '02:00:5e:00:01:04', '192.0.2.104', 'Garden access point', 'Things', -71),
    ('Printer', '02:00:5e:00:01:05', '192.0.2.105', 'Main switch', None, None),
    ('Desk computer', '02:00:5e:00:01:06', '192.0.2.106', 'Main switch', None, None),
]


def load():
    try:
        with open(STATE, encoding='utf-8') as f:
            state = json.load(f)
    except (OSError, ValueError):
        state = {}
    return {'state': {}, 'on': {}, 'gone': [], 'extra': [], 'wan': 'up', 'old': True, **state}


def save(state):
    with open(STATE + '.new', 'w', encoding='utf-8') as f:
        json.dump(state, f)
    os.replace(STATE + '.new', STATE)


def devices(state, detail=False):
    out = []
    for name, model, mac, ip, features, interfaces, uplink in DEVICES:
        row = {'id': made(name), 'macAddress': mac, 'ipAddress': ip, 'name': name, 'model': model,
               'state': state['state'].get(name, 'ONLINE'), 'supported': True, 'firmwareVersion': '6.6.55', 'firmwareUpdatable': False}
        if detail:
            row.update({'adoptedAt': '2026-01-01T00:00:00Z', 'provisionedAt': '2026-01-01T00:00:00Z', 'configurationId': '0123456789abcdef',
                        'features': {f: {} for f in features if f != 'gateway'},
                        'interfaces': {'ports': [{'idx': 1, 'state': 'UP', 'connector': 'RJ45', 'maxSpeedMbps': 1000, 'speedMbps': 1000}]} if 'ports' in interfaces
                        else {'radios': [{'wlanStandard': '802.11ax', 'frequencyGHz': 5, 'channelWidthMHz': 80, 'channel': 36}]}})
            # A device that is down has no uplink: the document says the field may be absent.
            if uplink and row['state'] != 'OFFLINE':
                row['uplink'] = {'deviceId': made(uplink)}
        else:
            row.update({'features': features, 'interfaces': interfaces})
        out.append(row)
    return out


def clients(state):
    """The clients that are connected now. A client of an access point that is down is not connected."""
    rows = [c for c in CLIENTS if c[0] not in state['gone']]
    rows += [(n, '02:00:5e:00:02:%02x' % (i + 1), '192.0.2.%d' % (201 + i), 'Hall access point', 'Home', -66) for i, n in enumerate(state['extra'])]
    for name, mac, ip, on, essid, signal in rows:
        on = state['on'].get(name, on)
        if state['state'].get(on, 'ONLINE') == 'ONLINE':
            yield name, mac, ip, on, essid, signal


def page(rows, query):
    offset = max(0, int(query.get('offset', ['0'])[0]))
    limit = min(200, max(0, int(query.get('limit', ['25'])[0])))
    part = rows[offset:offset + limit]
    return {'offset': offset, 'limit': limit, 'count': len(part), 'totalCount': len(rows), 'data': part}


def error(status, text):
    return status, {'statusCode': status, 'statusName': {401: 'UNAUTHORIZED', 404: 'NOT_FOUND'}[status], 'message': text}


def answer(path, query, state):
    """The code and the answer for one path with no prefix, or None for a path that is not there."""
    base = '/integration/v1/sites'
    if path == base:
        return 200, page([{'id': SITE, 'internalReference': 'default', 'name': 'Default'}], query)
    if path == f'{base}/{SITE}/devices':
        return 200, page(devices(state), query)
    if path == f'{base}/{SITE}/clients':
        rows = [{'type': 'WIRED' if essid is None else 'WIRELESS', 'id': made('client ' + name), 'name': name, 'connectedAt': '2026-01-01T08:00:00Z',
                 'ipAddress': ip, 'access': {'type': 'DEFAULT'}, 'macAddress': mac, 'uplinkDeviceId': made(on)} for name, mac, ip, on, essid, signal in clients(state)]
        return 200, page(rows, query)
    m = re.fullmatch(re.escape(f'{base}/{SITE}/devices/') + r'([0-9a-f-]{36})', path)
    if m:
        for row in devices(state, detail=True):
            if row['id'] == m.group(1):
                return 200, row
        return error(404, 'No such device')
    if path.startswith('/api/s/default/') and not state['old']:
        return 401, {'meta': {'rc': 'error', 'msg': 'api.err.LoginRequired'}, 'data': []}
    if path == '/api/s/default/stat/health':
        wan = 'ok' if state['wan'] == 'up' else 'error'
        return 200, {'meta': {'rc': 'ok'}, 'data': [{'subsystem': 'wlan', 'status': 'ok'}, {'subsystem': 'wan', 'status': wan}, {'subsystem': 'lan', 'status': 'ok'}]}
    if path == '/api/s/default/stat/sta':
        macs = {d[0]: d[2] for d in DEVICES}
        rows = []
        for name, mac, ip, on, essid, signal in clients(state):
            row = {'name': name, 'mac': mac, 'ip': ip, 'is_wired': essid is None, 'network': 'Default'}
            row.update({'sw_mac': macs[on]} if essid is None else {'ap_mac': macs[on], 'essid': essid, 'signal': signal})
            rows.append(row)
        return 200, {'meta': {'rc': 'ok'}, 'data': rows}
    if path.startswith('/integration/') or path.startswith('/api/'):
        return error(404, 'No such path')
    return None


class Handler(BaseHTTPRequestHandler):
    prefix = PREFIX
    key = ''

    def do_GET(self):
        url = urlsplit(self.path)
        found = None
        if url.path.startswith(self.prefix + '/'):
            path = url.path[len(self.prefix):]
            if path.startswith(('/integration/', '/api/')) and not hmac.compare_digest(self.headers.get('X-API-KEY', ''), self.key):
                found = error(401, 'The key is not right')
            else:
                found = answer(path, parse_qs(url.query), load())
        if found is None:
            self.send(200, 'text/html', b'<!doctype html><title>UniFi stand-in</title><p>This is a stand-in for tests. It is not a UniFi controller.</p>')
        else:
            self.send(found[0], 'application/json', json.dumps(found[1]).encode())

    def send(self, status, kind, body):
        self.send_response(status)
        self.send_header('Content-Type', kind)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, fmt, *args):
        # The time, the path and the code. No header is written, so no key is.
        print(time.strftime('%H:%M:%S', time.gmtime()), self.path.split('?')[0], args[1] if len(args) > 1 else '', flush=True)


def ctl(words):
    state = load()
    names = [d[0] for d in DEVICES]
    act, rest = (words[0], words[1:]) if words else ('show', [])
    if act in ('down', 'up', 'busy') and len(rest) == 1 and rest[0] in names:
        state['state'][rest[0]] = {'down': 'OFFLINE', 'up': 'ONLINE', 'busy': 'UPDATING'}[act]
    elif act == 'move' and len(rest) == 2 and rest[1] in names:
        state['on'][rest[0]] = rest[1]
    elif act == 'wan' and rest in (['up'], ['down']):
        state['wan'] = rest[0]
    elif act == 'old' and rest in (['on'], ['off']):
        state['old'] = rest[0] == 'on'
    elif act == 'join' and len(rest) == 1:
        state['gone'] = [n for n in state['gone'] if n != rest[0]]
        if rest[0] not in [c[0] for c in CLIENTS] + state['extra']:
            state['extra'].append(rest[0])
    elif act == 'leave' and len(rest) == 1:
        state['extra'] = [n for n in state['extra'] if n != rest[0]]
        state['gone'] = sorted(set(state['gone']) | {rest[0]})
    elif act != 'show':
        sys.exit(__doc__)
    save(state)
    print(time.strftime('%H:%M:%S', time.gmtime()), json.dumps(state))


def serve(args):
    def value(name, default=None):
        return args[args.index(name) + 1] if name in args else default
    with open(os.environ['STANDIN_KEY_FILE'], encoding='utf-8') as f:
        Handler.key = f.read().strip()
    if not Handler.key:
        sys.exit('The key file is empty.')
    if '--self-hosted' in args:
        Handler.prefix = ''
    server = ThreadingHTTPServer(('', int(value('--port', '8443'))), Handler)
    if value('--cert'):
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(value('--cert'), value('--key'))
        server.socket = context.wrap_socket(server.socket, server_side=True)
    print('UniFi stand-in is up', flush=True)
    server.serve_forever()


if __name__ == '__main__':
    command = sys.argv[1] if len(sys.argv) > 1 else ''
    if command == 'serve':
        serve(sys.argv[2:])
    elif command == 'ctl':
        ctl(sys.argv[2:])
    elif command == 'dump' and len(sys.argv) == 3:
        got = answer(sys.argv[2].replace('{site}', SITE), {}, load())
        print(json.dumps(got[1] if got else None, indent=1))
    else:
        sys.exit(__doc__)
