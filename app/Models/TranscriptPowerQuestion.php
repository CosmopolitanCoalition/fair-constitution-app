<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Work row W-1076: one question a committee, a court or a public board decides on the power of
 * its presiding person to stop the transcript. App\Services\Transcripts\TranscriptPower is the
 * one owner of every read and write.
 */
class TranscriptPowerQuestion extends Model
{
    use HasUuids;

    public const STATUS_OPEN = 'open';

    public const STATUS_ADOPTED = 'adopted';

    public const STATUS_FAILED = 'failed';

    protected $fillable = ['id', 'body_kind', 'body_id', 'give', 'vote_id', 'case_id', 'opened_by_user_id', 'status', 'decided_at'];

    protected $casts = ['give' => 'boolean', 'decided_at' => 'datetime'];
}
