<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Display\BoxAccess;
use App\Services\Display\BoxCopies;
use App\Services\Display\BoxDriveStream;
use App\Services\Display\BoxHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files of a USB drive and the PIN pairing of the display box (W-0741, lane box-files).
 *
 * The same rights as the other box calls (BoxAccess, DisplayBoxController): the display's own session,
 * and a manager (the display's owner or a household officer) to read files, play them and copy them.
 * A PIN pairing needs the pairing right: a manager, or a guest when the household allowed guests to pair.
 * The box's device service checks the display and the level again on every call.
 */
class BoxFilesController extends Controller
{
    /** Bytes passed to the player in one write. */
    private const BLOCK = 65536;

    public function __construct(
        private readonly BoxAccess $access,
        private readonly BoxHelper $box,
        private readonly BoxDriveStream $stream,
        private readonly BoxCopies $copies,
    ) {}

    /** One page of one folder of a mounted drive. Each entry carries its kind: folder, image, video, audio or other. */
    public function page(Request $r): JsonResponse
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID], 'path' => 'nullable|string|max:1000', 'offset' => 'nullable|integer|min:0|max:1000000']);
        $path = BoxDriveStream::cleanPath((string) ($d['path'] ?? ''));
        abort_if($path === null, 422, __('That is not a folder on the drive.'));

        return $this->send($r, 'manager', 'drives', ['action' => 'files', 'id' => $d['id'], 'path' => $path, 'offset' => (int) ($d['offset'] ?? 0)]);
    }

    /**
     * One file of a mounted drive for the player, in the range the player asks for. The node passes the bytes
     * on in blocks; it never keeps the file. Only the kinds the display opens are served.
     */
    public function stream(Request $r)
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID], 'path' => 'required|string|max:1000']);
        $path = BoxDriveStream::cleanPath($d['path']);
        abort_if($path === null || $path === '', 422, __('That is not a file on the drive.'));
        abort_if(BoxDriveStream::kind($path) === null, 415, __('The display does not open that kind of file.'));
        $c = $this->level($r, 'manager');
        $range = $r->header('Range');
        [$status, $headers, $body] = $this->stream->open([
            'id' => $d['id'], 'path' => $path, 'display' => $c['display'],
            'caller' => ['level' => $c['level'], 'guest_pair' => $c['guest_pair']],
        ], is_string($range) && preg_match('/^bytes=\d*-\d*$/', $range) ? $range : null, max(5, (int) config('display.box_seconds', 20)));
        if (is_array($body)) {
            return $this->refusal($status, $body);
        }

        return new StreamedResponse(function () use ($body) {
            while (! $body->eof()) {
                $block = $body->read(self::BLOCK);
                if ($block === '') {
                    break;
                }
                echo $block;
                flush();
            }
            $body->close();
        }, $status, $headers + ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "sandbox; default-src 'none'"]);
    }

    /** "Copy to my media folder" for a file or a folder. Checks the free space first. */
    public function copyStart(Request $r): JsonResponse
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID], 'path' => 'nullable|string|max:1000']);
        $path = BoxDriveStream::cleanPath((string) ($d['path'] ?? ''));
        abort_if($path === null, 422, __('That is not on the drive.'));
        $c = $this->level($r, 'manager');
        [$status, $out] = $this->copies->start((string) $r->user()->id, $c, $d['id'], $path);

        return response()->json($out, $status);
    }

    /** The person's own latest copies, with their progress. Readable by the person anywhere. */
    public function copies(Request $r): JsonResponse
    {
        return response()->json(['copies' => $this->copies->recent((string) $r->user()->id)]);
    }

    public function copyStop(Request $r, string $id): JsonResponse
    {
        $out = $this->copies->stop((string) $r->user()->id, $id);
        abort_if($out === null, 404, __('That copy is not yours or no longer exists.'));

        return response()->json($out);
    }

    public function copyResume(Request $r, string $id): JsonResponse
    {
        $c = $this->level($r, 'manager');
        [$status, $out] = $this->copies->resume((string) $r->user()->id, $id, $c);

        return response()->json($out, $status);
    }

    /** Starts a pairing that may ask for a PIN or a yes or no answer on this display. */
    public function pinStart(Request $r): JsonResponse
    {
        $d = $r->validate(['address' => ['required', 'string', 'regex:'.BoxAccess::BT_ADDRESS]]);

        return $this->send($r, 'pair', 'bluetooth', ['action' => 'pin_pair', 'address' => strtoupper($d['address'])], true);
    }

    /** The state of the pairing: the PIN to show, the question to answer, or the end. */
    public function pinState(Request $r): JsonResponse
    {
        $d = $r->validate(['session' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/']]);

        return $this->send($r, 'pair', 'bluetooth', ['action' => 'pin_state', 'session' => $d['session']]);
    }

    /** The person's answer: yes, no, or a PIN of digits for a device with a fixed PIN. */
    public function pinAnswer(Request $r): JsonResponse
    {
        $d = $r->validate(['session' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/'], 'answer' => ['required', 'string', 'regex:/^(yes|no|[0-9]{1,16})$/']]);

        return $this->send($r, 'pair', 'bluetooth', ['action' => 'pin_answer', 'session' => $d['session'], 'answer' => $d['answer']]);
    }

    public function pinStop(Request $r): JsonResponse
    {
        $d = $r->validate(['session' => ['required', 'string', 'regex:/^[a-f0-9]{16}$/']]);

        return $this->send($r, 'pair', 'bluetooth', ['action' => 'pin_stop', 'session' => $d['session']]);
    }

    /**
     * The caller's level must reach $need: "pair" (a manager, or a limited person whose household allowed
     * guests to pair) or "manager". The same rule as DisplayBoxController.
     *
     * @return array{level: ?string, display: string, household: ?string, guest_pair: bool, why: ?string}
     */
    private function level(Request $r, string $need): array
    {
        $c = $this->access->caller($r);
        abort_if($c['level'] === null, 403, (string) $c['why']);
        $manager = $c['level'] === 'manager';
        abort_if($need === 'manager' && ! $manager, 403, __('Only the display\'s owner or a household officer can do that.'));
        abort_if($need === 'pair' && ! $manager && ! $c['guest_pair'], 403, __('The household has not allowed guests to pair new devices.'));

        return $c;
    }

    /** Checks the level, then sends one call to the box. */
    private function send(Request $r, string $need, string $part, array $body, bool $long = false): JsonResponse
    {
        $c = $this->level($r, $need);
        $seconds = max(5, (int) config($long ? 'display.box_long_seconds' : 'display.box_seconds', $long ? 75 : 20));
        [$status, $out] = $this->box->call($part, $body + [
            'display' => $c['display'],
            'caller' => ['level' => $c['level'], 'guest_pair' => $c['guest_pair']],
        ], $seconds);
        if ($status < 200 || $status >= 300) {
            return $this->refusal($status, $out);
        }

        return response()->json($out);
    }

    /** A refusal of the box as the node passes it on. The box refusing the node's token is a setup fault: 502. */
    private function refusal(int $status, array $out): JsonResponse
    {
        $lawful = $status >= 400 && $status < 600 && ! in_array($status, [401, 419], true);
        $message = $status === 401 ? __('The device service of this box refused the box\'s token.') : (string) ($out['error'] ?? __('The box could not do that.'));

        return response()->json(['message' => $message], $lawful ? $status : 502);
    }
}
