#!/usr/bin/env python3
"""Sets up the stand-in Zabbix of compose.yml and reads it back. Runs on the box, with the Python standard library.

  zabbix_setup.py setup          a new administrator password, one access key, one test machine with a
                                 test disk, its trigger at 90 percent, and a WAN measure
  zabbix_setup.py wan            one day of made-up readings for the WAN measure
  zabbix_setup.py problems       the open problems, and whether each one is acknowledged

The password and the access key are kept in the folder ./secret (mode 600) and are never printed.
"""
import json
import math
import os
import secrets
import subprocess
import sys
import time
import urllib.request

HERE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'secret')


def address():
    out = subprocess.check_output(['docker', 'inspect', '-f', '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}', 'zp_zabbix'], text=True)
    return 'http://%s:8080/api_jsonrpc.php' % out.split()[0]


def keep(name, value=None):
    path = os.path.join(HERE, name)
    if value is None:
        try:
            with open(path, encoding='utf-8') as f:
                return f.read().strip()
        except OSError:
            return None
    with os.fdopen(os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), 'w') as f:
        f.write(value)
    return value


def call(method, params, auth=None, soft=False):
    request = urllib.request.Request(address(), json.dumps({'jsonrpc': '2.0', 'method': method, 'params': params, 'id': 1}).encode(), {'Content-Type': 'application/json-rpc'})
    if auth:
        request.add_header('Authorization', 'Bearer ' + auth)
    body = json.loads(urllib.request.urlopen(request, timeout=120).read())
    if 'error' in body and not soft:
        # The words of the server only. The values that were sent are not shown.
        sys.exit('%s: %s' % (method, body['error'].get('data')))
    return body.get('result')


def access_key():
    token = keep('zabbix_key')
    if token:
        return token
    password = keep('zabbix_admin')
    session = call('user.login', {'username': 'Admin', 'password': password}, soft=True) if password else None
    if not session:
        # The public starting password of a new Zabbix server. It is replaced at once.
        first = call('user.login', {'username': 'Admin', 'password': 'zabbix'})
        password = keep('zabbix_admin', secrets.token_urlsafe(18) + 'aA1!')
        call('user.update', {'userid': '1', 'passwd': password, 'current_passwd': 'zabbix'}, first)
        session = call('user.login', {'username': 'Admin', 'password': password})
    made = call('token.create', {'name': 'standin-' + secrets.token_hex(3), 'userid': '1'}, session)['tokenids'][0]
    return keep('zabbix_key', call('token.generate', [made], session)[0]['token'])


def setup():
    key = access_key()
    print('Zabbix', call('apiinfo.version', {}))
    if call('host.get', {'filter': {'host': ['test-box']}, 'output': ['hostid']}, key):
        print('The test machine is there.')
        return
    group = call('hostgroup.create', {'name': 'Stand-in'}, key)['groupids'][0]
    host = call('host.create', {'host': 'test-box', 'name': 'Test box', 'groups': [{'groupid': group}],
                                'interfaces': [{'type': 1, 'main': 1, 'useip': 0, 'ip': '', 'dns': 'zp-agent', 'port': '10050'}]}, key)['hostids'][0]
    interface = call('hostinterface.get', {'hostids': host, 'output': ['interfaceid']}, key)[0]['interfaceid']
    call('item.create', {'name': 'Used space on /testdisk in %', 'key_': 'vfs.fs.size[/testdisk,pused]', 'hostid': host, 'type': 0, 'value_type': 0,
                         'interfaceid': interface, 'delay': '15s', 'units': '%'}, key)
    call('trigger.create', {'description': 'Disk space is low on /testdisk', 'expression': 'last(/test-box/vfs.fs.size[/testdisk,pused])>90', 'priority': 4}, key)
    call('item.create', {'name': 'Interface WAN: Bits received', 'key_': 'net.wan.in', 'hostid': host, 'type': 2, 'value_type': 3, 'units': 'bps', 'delay': '0'}, key)
    print('The test machine is made.')


def wan():
    key = access_key()
    item = call('item.get', {'filter': {'key_': 'net.wan.in'}, 'output': ['itemid']}, key)[0]['itemid']
    now = int(time.time())
    rows = [{'itemid': item, 'clock': t, 'ns': 0, 'value': int(40e6 + 30e6 * math.sin((t % 86400) / 86400 * 2 * math.pi) + (t * 7919 % 5000000))}
            for t in range((now - 90000) // 300 * 300, now, 300)]
    taken = 0
    for i in range(0, len(rows), 60):
        taken += sum(1 for x in call('history.push', rows[i:i + 60], key).get('data', []) if 'error' not in x)
    print('Readings taken:', taken, 'of', len(rows))


def problems():
    rows = call('problem.get', {'output': ['eventid', 'name', 'severity', 'acknowledged'], 'selectAcknowledges': ['action', 'message']}, access_key())
    print(time.strftime('%H:%M:%S', time.gmtime()), json.dumps(rows))


if __name__ == '__main__':
    acts = {'setup': setup, 'wan': wan, 'problems': problems}
    acts[sys.argv[1]]() if len(sys.argv) == 2 and sys.argv[1] in acts else sys.exit(__doc__)
