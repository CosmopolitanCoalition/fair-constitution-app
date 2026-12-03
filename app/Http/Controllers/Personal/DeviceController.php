<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Speaker volume, microphone mute and camera on/off for the box that has the local display.
 * Only a TV kiosk session may use it, so a visitor on the public site can never touch the room's devices.
 * The app server calls the room device service with a shared token. Nothing from the request reaches a command.
 */
class DeviceController extends Controller
{
    private function gate(Request $r): void
    {
        abort_unless($r->hasSession() && $r->session()->get('kiosk'), 403, 'Only the local display can use these controls.');
        abort_unless(config('services.device.url') && config('services.device.token'), 409, 'This box has no room device service.');
    }

    private function call(string $method, string $path, array $body = [])
    {
        $req = Http::timeout(8)->acceptJson()->withHeaders(['X-Device-Token' => (string) config('services.device.token')]);
        $res = $method === 'GET' ? $req->get(rtrim((string) config('services.device.url'), '/').$path) : $req->post(rtrim((string) config('services.device.url'), '/').$path, $body);
        abort_unless($res->successful(), 502, 'The room device service did not answer.');

        return $res->json();
    }

    public function state(Request $r)
    {
        $this->gate($r);

        return $this->call('GET', '/state');
    }

    public function act(Request $r)
    {
        $this->gate($r);
        $d = $r->validate(['action' => 'required|in:volume,speaker_mute,mic_mute,camera', 'value' => 'required']);
        $value = $d['action'] === 'volume' ? (int) $d['value'] : filter_var($d['value'], FILTER_VALIDATE_BOOLEAN);

        return $this->call('POST', '/', ['action' => $d['action'], 'value' => $value]);
    }
}
