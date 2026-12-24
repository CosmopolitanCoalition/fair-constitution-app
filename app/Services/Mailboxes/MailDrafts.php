<?php

namespace App\Services\Mailboxes;

use App\Services\Outside\OutsideThreads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0568: a mail the person wrote and did not approve yet. It is changed and deleted here, by the mail page
 * (MailItemsController) and by the spoken and typed commands (SpokenDrafts).
 */
class MailDrafts
{
    /** The states of a draft that the person may still change. A mail that is approved is on its way. */
    public const OPEN = ['draft', 'pending', 'rejected'];

    public function __construct(private readonly OutsideThreads $threads) {}

    /** The message of a conversation that this draft sends, or null. */
    public function linked(string $uid, string $draftId): ?string
    {
        $id = Schema::hasTable('outside_messages') ? DB::table('outside_messages')->where('mail_draft_id', $draftId)->where('user_id', $uid)->value('id') : null;

        return $id === null ? null : (string) $id;
    }

    /**
     * Changes a draft. It needs a new yes after that. The state is part of the update: a yes that was
     * given a moment ago wins, and then nothing is changed.
     *
     * @param  array<string, mixed>  $set  the new to_addresses (as JSON), subject, body and account
     */
    public function change(string $uid, string $id, array $set): bool
    {
        $linked = $this->linked($uid, $id);

        return DB::transaction(function () use ($uid, $id, $set, $linked): bool {
            $n = DB::table('mail_drafts')->where('id', $id)->where('user_id', $uid)->whereIn('status', self::OPEN)
                ->update($set + ['status' => $linked !== null ? 'pending' : 'draft', 'approved_at' => null, 'updated_at' => now()]);
            if ($n !== 1) {
                return false;
            }
            if ($linked !== null) {
                DB::table('outside_messages')->where('id', $linked)->where('user_id', $uid)
                    ->update(array_intersect_key($set, ['subject' => 1, 'body' => 1]) + ['status' => 'pending', 'error' => null, 'updated_at' => now()]);
            }

            return true;
        });
    }

    /** Deletes a draft. The message of a conversation that waited for it is dropped too. */
    public function delete(string $uid, string $id): bool
    {
        $linked = $this->linked($uid, $id);

        return DB::transaction(function () use ($uid, $id, $linked): bool {
            if (DB::table('mail_drafts')->where('id', $id)->where('user_id', $uid)->whereIn('status', self::OPEN)->delete() !== 1) {
                return false;
            }
            if ($linked !== null) {
                $this->threads->discard($uid, $linked);
            }

            return true;
        });
    }
}
