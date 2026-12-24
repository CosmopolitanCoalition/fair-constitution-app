<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Mailboxes\MailFiles;
use App\Services\Outside\OutsideThreads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0568: what a person does to one mail on the mail page: change or delete a draft, and open the
 * files of a mail they got.
 *
 * Only the signed-in person reaches here. A key can draft and ask to send. It cannot change a draft,
 * so nobody changes a mail between the moment the person read it and the moment they said yes.
 */
class MailItemsController extends Controller
{
    /** The states of a draft that the person may still change. A mail that is approved is on its way. */
    private const OPEN = ['draft', 'pending', 'rejected'];

    /** Changes a draft. A mail that waited for a yes waits again as a draft that the person puts forward. */
    public function updateDraft(Request $request, string $id): JsonResponse
    {
        $d = $request->validate([
            'to_addresses' => 'required|array|min:1|max:20', 'to_addresses.*' => 'email|max:255',
            'subject' => 'required|string|max:400', 'body' => 'required|string|max:100000', 'account' => 'nullable|string|max:80',
        ]);
        $uid = (string) $request->user()->id;
        $draft = $this->draft($uid, $id);
        // The mail of a conversation stays the mail of that person, so its address is not changed here.
        $linked = $this->linked($uid, $id);
        if ($linked !== null) {
            abort_if(array_map('mb_strtolower', $d['to_addresses']) !== array_map('mb_strtolower', json_decode((string) $draft->to_addresses, true) ?: []), 422,
                __('This mail belongs to a conversation. Write a new mail to reach another address.'));
        }
        // The state is part of the update: a yes that was given a moment ago wins.
        $n = DB::table('mail_drafts')->where('id', $id)->where('user_id', $uid)->whereIn('status', self::OPEN)->update([
            'to_addresses' => json_encode(array_values($d['to_addresses'])), 'subject' => $d['subject'], 'body' => $d['body'],
            'account' => ($d['account'] ?? null) ?: $draft->account, 'status' => $linked !== null ? 'pending' : 'draft', 'approved_at' => null, 'updated_at' => now(),
        ]);
        abort_unless($n === 1, 409, self::late());
        if ($linked !== null) {
            DB::table('outside_messages')->where('id', $linked)->where('user_id', $uid)->update(['body' => $d['body'], 'subject' => $d['subject'], 'status' => 'pending', 'error' => null, 'updated_at' => now()]);
        }

        return response()->json(['data' => DB::table('mail_drafts')->where('id', $id)->first()]);
    }

    public function deleteDraft(Request $request, string $id): Response
    {
        $uid = (string) $request->user()->id;
        $this->draft($uid, $id);
        if (($linked = $this->linked($uid, $id)) !== null) {
            app(OutsideThreads::class)->discard($uid, $linked);
        }
        abort_unless(DB::table('mail_drafts')->where('id', $id)->where('user_id', $uid)->whereIn('status', self::OPEN)->delete() === 1, 409, self::late());

        return response()->noContent();
    }

    /** The files of one mail. With "ask" the mailbox is asked, when the list is not known here yet. */
    public function files(Request $request, string $id, MailFiles $files): JsonResponse
    {
        $uid = (string) $request->user()->id;
        $mail = $this->mail($uid, $id);
        $r = $files->known($uid, $mail);
        if (! $r['known'] && $request->boolean('ask')) {
            $r = $files->ask($uid, $mail);
            abort_if(is_string($r), 422, is_string($r) ? $r : '');
        }

        return response()->json($r);
    }

    /** One file. It is always a download: a page inside a mail never runs on this address. */
    public function file(Request $request, string $id, int $place, MailFiles $files): Response
    {
        $uid = (string) $request->user()->id;
        $file = $files->open($uid, $this->mail($uid, $id), $place);
        abort_if($file === null, 404);
        abort_if(is_string($file), 422, is_string($file) ? $file : '');

        return response()->streamDownload(function () use ($file) {
            echo $file['content'];
        }, $file['name'], ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function mail(string $uid, string $id): object
    {
        $mail = Str::isUuid($id) ? DB::table('mail_messages')->where('id', $id)->where('user_id', $uid)->whereNull('deleted_at')->first() : null;
        abort_unless($mail !== null, 404);

        return $mail;
    }

    private function draft(string $uid, string $id): object
    {
        $draft = Str::isUuid($id) ? DB::table('mail_drafts')->where('id', $id)->where('user_id', $uid)->first() : null;
        abort_unless($draft !== null, 404);
        abort_unless(in_array($draft->status, self::OPEN, true), 409, self::late());

        return $draft;
    }

    /** The message of a conversation that this draft sends, or null. */
    private function linked(string $uid, string $draftId): ?string
    {
        $id = Schema::hasTable('outside_messages') ? DB::table('outside_messages')->where('mail_draft_id', $draftId)->where('user_id', $uid)->value('id') : null;

        return $id === null ? null : (string) $id;
    }

    private static function late(): string
    {
        return __('This mail is already on its way. It cannot be changed any more.');
    }
}
