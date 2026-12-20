<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ESM-08 motion (C-4): submitted → recognized → debated → voted →
 * adopted | failed, plus withdrawn. Referral kinds name a bill;
 * 'amendment' carries amendment_text which becomes a bill_versions row
 * on adoption. The deciding vote is a procedural_motion chamber vote
 * (majority of all serving — the unstated-threshold owner ruling).
 */
class Motion extends Model
{
    use HasUuids, SoftDeletes;

    public const KIND_PROCEDURAL      = 'procedural';
    public const KIND_REFERRAL        = 'referral';
    public const KIND_DIRECT_TO_FLOOR = 'direct_to_floor';
    public const KIND_AMENDMENT       = 'amendment';
    public const KIND_TABLE           = 'table';
    public const KIND_ADJOURN         = 'adjourn';
    public const KIND_REPLACE_SPEAKER = 'replace_speaker';
    public const KIND_OTHER           = 'other';
    /** Ruling 2026-12-19 (bill-readings): a member moves to waive the next reading of a bill. */
    public const KIND_WAIVE_READING   = 'waive_reading';

    /**
     * Ruling 2026-12-19, night (speaker-early-close): a vote of the legislature ends an open
     * floor vote, or sets a new closing time for it. The motion names the vote (target_vote_id)
     * and, to move it, the new time (target_closes_at).
     */
    public const KIND_END_VOTE        = 'end_vote';
    public const KIND_MOVE_VOTE       = 'move_vote';

    /**
     * Ruling 2026-12-19, night (public-transcript-off, work row W-1019): the legislature gives its
     * presiding person the power to stop the transcript of the chamber, or takes that power back.
     */
    public const KIND_TRANSCRIPT_POWER     = 'transcript_power';
    public const KIND_TRANSCRIPT_POWER_END = 'transcript_power_end';

    /**
     * Ruling 2026-12-19, night (transcript-outside-service, work row W-1020): the community
     * chooses the speech to text service and the translation service of its public bodies. The
     * motion names the accounts volunteers offered (rule_payload); with none named the choice is
     * the built-in means of the box.
     */
    public const KIND_TRANSCRIPT_SERVICE   = 'transcript_service';

    public const KINDS = [
        self::KIND_PROCEDURAL, self::KIND_REFERRAL, self::KIND_DIRECT_TO_FLOOR,
        self::KIND_AMENDMENT, self::KIND_TABLE, self::KIND_ADJOURN,
        self::KIND_REPLACE_SPEAKER, self::KIND_OTHER, self::KIND_WAIVE_READING,
        self::KIND_END_VOTE, self::KIND_MOVE_VOTE,
        self::KIND_TRANSCRIPT_POWER, self::KIND_TRANSCRIPT_POWER_END, self::KIND_TRANSCRIPT_SERVICE,
    ];

    /** Kinds whose adoption is a decision of the body on its transcript. TranscriptPower and ServiceChoices own the effect. */
    public const TRANSCRIPT_KINDS = [self::KIND_TRANSCRIPT_POWER, self::KIND_TRANSCRIPT_POWER_END, self::KIND_TRANSCRIPT_SERVICE];

    /** Kinds whose adoption acts on a named open floor vote. */
    public const VOTE_KINDS = [self::KIND_END_VOTE, self::KIND_MOVE_VOTE];

    /**
     * Kinds the Speaker may join into one question (ruling waiting-question-timer). A kind that
     * carries its own text or target (amendment, referral, end_vote, move_vote) is not joined.
     */
    public const JOINABLE_KINDS = [
        self::KIND_PROCEDURAL, self::KIND_OTHER, self::KIND_TABLE, self::KIND_ADJOURN,
        self::KIND_DIRECT_TO_FLOOR, self::KIND_REPLACE_SPEAKER, self::KIND_WAIVE_READING,
    ];

    /** Kinds whose adoption acts on a named bill. */
    public const BILL_KINDS = [
        self::KIND_REFERRAL, self::KIND_DIRECT_TO_FLOOR,
        self::KIND_AMENDMENT, self::KIND_TABLE, self::KIND_WAIVE_READING,
    ];

    /**
     * An adopted motion to waive a reading takes effect when the motion is saved as adopted, in
     * the transaction of the closing vote (SessionService::resolveMotionVote saves the outcome).
     * BillReadings owns the effect: the next reading that is due is recorded as waived.
     */
    protected static function booted(): void
    {
        static::updated(function (Motion $motion): void {
            if ($motion->kind === self::KIND_WAIVE_READING && $motion->wasChanged('status') && $motion->status === self::STATUS_ADOPTED) {
                app(\App\Services\Legislature\BillReadings::class)->waiveByMotion($motion);
            }
            // An adopted decision of the body on its transcript takes effect in the same save (W-1019, W-1020).
            if (in_array($motion->kind, self::TRANSCRIPT_KINDS, true) && $motion->wasChanged('status') && $motion->status === self::STATUS_ADOPTED) {
                $motion->kind === self::KIND_TRANSCRIPT_SERVICE
                    ? app(\App\Services\Transcripts\ServiceChoices::class)->decideByMotion($motion)
                    : app(\App\Services\Transcripts\TranscriptPower::class)->decideByMotion($motion);
            }
        });
    }

    public const STATUS_SUBMITTED  = 'submitted';
    public const STATUS_RECOGNIZED = 'recognized';
    public const STATUS_DEBATED    = 'debated';
    public const STATUS_VOTED      = 'voted';
    public const STATUS_ADOPTED    = 'adopted';
    public const STATUS_FAILED     = 'failed';
    public const STATUS_WITHDRAWN  = 'withdrawn';
    /** Ruling 2026-12-19, night (waiting-question-timer): a waiting question not put by its day. */
    public const STATUS_EXPIRED    = 'expired';
    /** The Speaker joined this waiting question into another (consolidated_into_id). It stays on the record. */
    public const STATUS_CONSOLIDATED = 'consolidated';

    public const STATUSES = [
        self::STATUS_SUBMITTED, self::STATUS_RECOGNIZED, self::STATUS_DEBATED, self::STATUS_VOTED,
        self::STATUS_ADOPTED, self::STATUS_FAILED, self::STATUS_WITHDRAWN, self::STATUS_EXPIRED,
        self::STATUS_CONSOLIDATED,
    ];

    protected $fillable = [
        'id',
        'session_id',
        'bill_id',
        'moved_by_member_id',
        'seconded_by_member_id',
        'text',
        'kind',
        'status',
        'vote_id',
        'amendment_text',
        'expires_at',
        'put_demands',
        'priority',
        'consolidated_into_id',
        'target_vote_id',
        'target_closes_at',
        'rule_payload',
    ];

    protected $casts = [
        'expires_at'       => 'datetime',
        'put_demands'      => 'array',
        'priority'         => 'integer',
        'target_closes_at' => 'datetime',
    ];

    /** A waiting question: filed without its vote, not yet put, expired, joined or withdrawn. */
    public function isWaiting(): bool
    {
        return $this->status === self::STATUS_SUBMITTED && $this->vote_id === null;
    }

    public function consolidatedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'consolidated_into_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(LegislatureSession::class, 'session_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'bill_id');
    }

    public function movedBy(): BelongsTo
    {
        return $this->belongsTo(LegislatureMember::class, 'moved_by_member_id');
    }

    public function vote(): BelongsTo
    {
        return $this->belongsTo(ChamberVote::class, 'vote_id');
    }
}
