<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdFiles;
use App\Services\Matrix\Bridges\BridgeCalls;
use App\Services\Matrix\Bridges\BridgeChats;
use App\Services\Matrix\Bridges\BridgeRoomClient;
use App\Services\Matrix\Bridges\BridgeSender;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-1118 - the chats of WhatsApp, Signal, Telegram and Discord of the signed-in person, as data for the page
 * of messages. Another person's chat, message or file is not found, also for the owner of the box.
 */
class BridgeChatsController extends Controller
{
    /** The kinds of a file that a page may show in place. Every other file is only saved: a page or a drawing can hold a script. */
    private const SHOWN = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/webm', 'audio/wav', 'video/mp4', 'video/webm', 'video/quicktime'];

    public function __construct(private readonly BridgeChats $chats, private readonly BridgeSender $sender, private readonly BridgeCalls $calls) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json(['chats' => $this->chats->list((string) $r->user()->id, 200)]);
    }

    public function show(Request $r, string $id): JsonResponse
    {
        $d = $r->validate(['before' => 'nullable|uuid']);

        return $this->view($r, $id, $d['before'] ?? null);
    }

    public function send(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['body' => 'nullable|string|max:'.BridgeChats::MAX_TEXT, 'reply_to' => 'nullable|uuid', 'key' => 'nullable|uuid', 'file' => 'nullable|file']);

        return $this->after($r, $id, $this->sender->send((string) $r->user()->id, $id, (string) ($d['body'] ?? ''), $d['reply_to'] ?? null, $r->file('file'), $d['key'] ?? null));
    }

    public function again(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->after($r, $id, $this->sender->again((string) $r->user()->id, $message));
    }

    public function edit(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['body' => 'required|string|max:'.BridgeChats::MAX_TEXT]);

        return $this->after($r, $id, $this->sender->edit((string) $r->user()->id, $message, $d['body']));
    }

    public function destroy(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->after($r, $id, $this->sender->remove((string) $r->user()->id, $message));
    }

    public function react(Request $r, string $id, string $message): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['mark' => 'required|string|max:16']);

        return $this->after($r, $id, $this->sender->react((string) $r->user()->id, $message, $d['mark']));
    }

    public function read(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        abort_unless($this->sender->read((string) $r->user()->id, $id), 404);

        return response()->json(['ok' => true]);
    }

    public function mute(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['on' => 'required|boolean']);
        abort_unless($this->chats->mute((string) $r->user()->id, $id, (bool) $d['on']), 404);

        return $this->view($r, $id);
    }

    /** Posts a link to a call in the chat. The page showed the message, and the person pressed Send. */
    public function call(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['text' => 'nullable|string|max:'.BridgeCalls::MAX_TEXT, 'key' => 'nullable|uuid']);

        return $this->after($r, $id, $this->calls->open($r->user(), $id, $d['text'] ?? null, $d['key'] ?? null, $r));
    }

    /** Ends the link of the call. It is never refused to the owner of the chat. */
    public function endCall(Request $r, string $id): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $this->calls->end($r->user(), $id);

        return $this->after($r, $id, null);
    }

    /** The file of a message, for the owner of the chat. It comes from the chat server through this answer, so its address is never shown. */
    public function file(Request $r, string $message): Response
    {
        $f = $this->chats->fileOf((string) $r->user()->id, $message);
        $bytes = $f === null ? null : rescue(fn () => app(BridgeRoomClient::class)->download($f['mxid'], $f['url']));
        abort_if($bytes === null, 404);
        $shown = in_array($f['mime'], self::SHOWN, true);
        $stream = $bytes->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($stream) {
            while (! $stream->eof()) {
                echo $stream->read(65536);
                flush();
            }
        }, HouseholdFiles::safeName($f['name'] !== '' ? $f['name'] : __('File')), [
            'Content-Type' => $shown ? $f['mime'] : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'private, no-store',
        ], $shown ? 'inline' : 'attachment');
    }

    private function after(Request $r, string $id, ?string $no): JsonResponse
    {
        abort_if($this->chats->mine((string) $r->user()->id, $id) === null, 404);
        abort_if($no !== null, 422, (string) $no);

        return $this->view($r, $id);
    }

    private function view(Request $r, string $id, ?string $before = null): JsonResponse
    {
        $view = $this->chats->view((string) $r->user()->id, $id, $before);
        abort_if($view === null, 404);

        return response()->json($view + ['call' => $this->calls->state((string) $r->user()->id, $id, $r)]);
    }
}
